<?php

namespace Tests\Feature;

use App\Epaper\EpaperProcessor;
use App\Models\EpaperEdition;
use App\Models\Plan;
use App\Models\Publication;
use App\Models\SearchableChunk;
use App\Models\Subscription;
use App\Models\User;
use App\Services\AiClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class EpaperTextTest extends TestCase
{
    use RefreshDatabase;

    private EpaperEdition $edition;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        config(['services.embeddings.dimensions' => 3, 'services.researcher.synthesis_enabled' => false]);

        // Fake "embeddings" that point towards whichever of three topics a passage names.
        $this->app->instance(AiClient::class, new class extends AiClient {
            public function hasApiKey(): bool { return true; }
            public function embeddingSignature(): string { return 'fake:3'; }
            public function embedBatch(array $texts, bool $isQuery = false): array
            {
                return array_map(function ($text) {
                    $v = array_map(fn ($w) => (float) substr_count(strtolower($text), $w), ['coffee', 'budget', 'football']);
                    $n = sqrt(array_sum(array_map(fn ($x) => $x * $x, $v))) ?: 1;
                    return array_map(fn ($x) => $x / $n, $v);
                }, $texts);
            }
        });

        $publication = Publication::create(['name' => 'Daily Monitor', 'slug' => 'daily-monitor', 'country' => 'Uganda']);
        Storage::disk('public')->put('epaper/test.pdf', $this->pdf([
            'DAILY MONITOR Tuesday November 3 2026',
            str_repeat('Coffee farmers in Masaka say export prices rose sharply this season as buyers compete for beans. ', 6),
            str_repeat('The national budget allocates more money to roads and the government plans new taxes on mobile money. ', 6),
        ]));
        $this->edition = EpaperEdition::create([
            'publication_id' => $publication->id, 'issue_date' => '2026-11-03', 'file_path' => 'epaper/test.pdf',
            'page_count' => 3, 'access_level' => 'subscribers', 'is_published' => true,
        ]);
    }

    /** A real PDF with one line of Helvetica text per page. */
    private function pdf(array $pages): string
    {
        $objects = ['<< /Type /Catalog /Pages 2 0 R >>', null, '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>'];
        $kids = [];
        foreach ($pages as $text) {
            $lines = array_map(fn ($l) => '(' . addcslashes($l, '()\\') . ') Tj T*', str_split($text, 90));
            $stream = "BT /F1 9 Tf 12 TL 30 800 Td " . implode(' ', $lines) . ' ET';
            $objects[] = '<< /Length ' . strlen($stream) . " >>\nstream\n{$stream}\nendstream";
            $contentId = count($objects);
            $objects[] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R >> >> /Contents {$contentId} 0 R >>";
            $kids[] = count($objects) . ' 0 R';
        }
        $objects[1] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($kids) . ' >>';

        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $i => $body) {
            $offsets[] = strlen($pdf);
            $pdf .= ($i + 1) . " 0 obj\n{$body}\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $o) {
            $pdf .= sprintf("%010d 00000 n \n", $o);
        }

        return $pdf . "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF";
    }

    private function subscriber(): User
    {
        $plan = Plan::forceCreate(['name' => 'Standard', 'slug' => 'standard', 'price_ugx' => 24900, 'is_free' => false, 'resolution' => 'HD', 'max_screens' => 1]);
        $user = User::factory()->create();
        Subscription::create(['user_id' => $user->id, 'plan_id' => $plan->id, 'status' => 'active', 'starts_at' => now()]);

        return $user;
    }

    public function test_pages_are_read_and_added_to_the_researcher_portal(): void
    {
        app(EpaperProcessor::class)->process($this->edition);
        $edition = $this->edition->fresh();

        $this->assertSame('done', $edition->text_status);
        $this->assertSame(2, $edition->text_pages); // the masthead page is too short to count
        $this->assertNotNull($edition->text_indexed_at);
        $this->assertStringContainsString('Coffee farmers in Masaka', $edition->pages()->where('page_number', 2)->value('text'));

        $chunk = SearchableChunk::where('document_id', "epaper:{$edition->id}:2")->first();
        $this->assertSame('epaper', $chunk->source_type);
        $this->assertSame('Daily Monitor', $chunk->outlet);
        $this->assertSame('subscribers', $chunk->access_level);
        $this->assertSame(['edition_id' => $edition->id, 'page' => 2, 'issue_date' => '2026-11-03', 'publication_slug' => 'daily-monitor'], $chunk->source_ref);
        $this->assertStringStartsWith('Daily Monitor, 3 Nov 2026, page 2', $chunk->source_title);
    }

    public function test_researchers_find_epaper_pages_and_subscribers_read_them_in_full(): void
    {
        app(EpaperProcessor::class)->process($this->edition);
        $search = fn (User $u) => $this->actingAs($u)->postJson('/api/v1/researcher/search', ['query' => 'coffee prices', 'type' => 'epaper'])
            ->assertOk()->json('timeline.0.results.0');

        $free = $search(User::factory()->create());
        $this->assertSame('epaper', $free['source_type']);
        $this->assertSame(2, $free['source_ref']['page']);
        $this->assertLessThanOrEqual(52, str_word_count($free['excerpt'])); // a teaser for non-subscribers

        $paid = $search($this->subscriber());
        $this->assertGreaterThan(80, str_word_count($paid['excerpt']));

        $this->actingAs(User::factory()->create())->getJson('/api/v1/researcher/outlets')
            ->assertOk()->assertJsonPath('0.name', 'Daily Monitor')->assertJsonPath('0.types.epaper', 2);
    }

    public function test_readers_search_inside_an_edition(): void
    {
        app(EpaperProcessor::class)->process($this->edition);
        $url = "/api/epaper/editions/{$this->edition->id}/search?q=";

        $this->actingAs(User::factory()->create())->getJson($url . 'coffee')->assertForbidden();

        $reader = $this->subscriber();
        $this->actingAs($reader)->getJson("/api/epaper/editions/{$this->edition->id}")->assertJsonPath('edition.searchable', true);
        $this->actingAs($reader)->getJson($url . 'mobile+money')->assertOk()
            ->assertJsonCount(1, 'matches')
            ->assertJsonPath('matches.0.page', 3);
        $this->assertStringContainsString('mobile money', $this->actingAs($reader)->getJson($url . 'mobile+money')->json('matches.0.snippet'));
        $this->actingAs($reader)->getJson($url . urlencode('"money roads"'))->assertJsonCount(0, 'matches');
        $this->actingAs($reader)->getJson($url . 'masaka+taxes')->assertJsonCount(0, 'matches');
    }

    public function test_unpublishing_or_deleting_takes_pages_out_of_the_portal(): void
    {
        $processor = app(EpaperProcessor::class);
        $processor->process($this->edition);
        $this->assertSame(2, SearchableChunk::where('source_type', 'epaper')->count());

        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->save();
        $this->actingAs($admin)->putJson("/api/admin/epaper/editions/{$this->edition->id}", ['is_published' => false])->assertOk();
        $this->assertSame(0, SearchableChunk::where('source_type', 'epaper')->count());

        // Re-publishing queues it for the scheduled indexer rather than embedding in the request.
        $this->actingAs($admin)->putJson("/api/admin/epaper/editions/{$this->edition->id}", ['is_published' => true])->assertOk();
        $this->assertSame(0, SearchableChunk::where('source_type', 'epaper')->count());
        $this->artisan('epaper:index')->assertSuccessful();
        $this->assertSame(2, SearchableChunk::where('source_type', 'epaper')->count());

        $this->actingAs($admin)->deleteJson("/api/admin/epaper/editions/{$this->edition->id}")->assertOk();
        $this->assertSame(0, SearchableChunk::where('source_type', 'epaper')->count());
    }

    public function test_text_is_cleaned_of_bad_bytes_and_split_drop_caps(): void
    {
        $clean = app(\App\Epaper\EpaperTextExtractor::class)->clean("BY SIMON EMWAMU\nT\nhe thick tree cover\nA\nt least 523 \xC3 people. Plan B is ready. Vitamin C and govern-\nment");

        $this->assertSame("BY SIMON EMWAMU\nThe thick tree cover\nAt least 523 ? people. Plan B is ready. Vitamin C and government", $clean);
    }

    public function test_a_scanned_paper_is_marked_as_having_no_text(): void
    {
        Storage::disk('public')->put('epaper/test.pdf', $this->pdf(['', '']));
        app(EpaperProcessor::class)->process($this->edition);

        $this->assertSame('no_text', $this->edition->fresh()->text_status);
        $this->assertSame(0, SearchableChunk::count());

        Storage::disk('public')->put('epaper/test.pdf', 'not a pdf');
        $this->artisan('epaper:index', ['edition' => $this->edition->id])->assertSuccessful();
        $this->assertSame('failed', $this->edition->fresh()->text_status);
    }
}
