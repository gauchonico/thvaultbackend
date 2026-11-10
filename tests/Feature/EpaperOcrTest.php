<?php

namespace Tests\Feature;

use App\Epaper\EpaperProcessor;
use App\Models\EpaperEdition;
use App\Models\Publication;
use App\Models\SearchableChunk;
use App\Services\AiClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\MakesPdfs;
use Tests\TestCase;

class EpaperOcrTest extends TestCase
{
    use RefreshDatabase, MakesPdfs;

    public array $uploads = [];
    public array $read = [];
    public array $failPages = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        config(['services.embeddings.dimensions' => 3, 'services.researcher.synthesis_enabled' => false]);

        $test = $this;
        $this->app->instance(AiClient::class, new class($test) extends AiClient {
            public function __construct(private readonly EpaperOcrTest $test) { parent::__construct(); }
            public function hasApiKey(): bool { return true; }
            public function canOcr(): bool { return true; }
            public function embeddingSignature(): string { return 'fake:3'; }
            public function embedBatch(array $texts, bool $isQuery = false): array
            {
                return array_map(fn ($t) => str_contains(strtolower($t), 'coffee') ? [1.0, 0, 0] : [0, 1.0, 0], $texts);
            }
            public function uploadPdf(string $contents, string $name): array
            {
                $this->test->uploads[] = $name;
                return ['uri' => 'https://files.test/' . count($this->test->uploads), 'expires_at' => now()->addHours(48)->toIso8601String()];
            }
            public function ocrPage(string $fileUri, int $page, int $pageCount): string
            {
                if (in_array($page, $this->test->failPages, true)) {
                    throw new \RuntimeException('busy');
                }
                $this->test->read[] = $page;
                return $page === 3 ? '' : str_repeat("Coffee farmers in Masaka report better prices on page {$page}. ", 8);
            }
        });
    }

    private function edition(array $pages): EpaperEdition
    {
        $publication = Publication::create(['name' => 'Daily Monitor', 'slug' => 'daily-monitor', 'country' => 'Uganda']);
        Storage::disk('public')->put('epaper/scan.pdf', $this->pdf($pages));

        return EpaperEdition::create([
            'publication_id' => $publication->id, 'issue_date' => '1998-03-12', 'file_path' => 'epaper/scan.pdf',
            'file_size' => 1000, 'page_count' => count($pages), 'access_level' => 'subscribers', 'is_published' => true,
        ]);
    }

    public function test_a_scanned_edition_is_read_by_ocr_in_batches_then_indexed(): void
    {
        // Four pages with no text layer, like a library scan.
        $edition = $this->edition(['', '', '', '']);
        app(EpaperProcessor::class)->process($edition, indexNow: false);

        $edition->refresh();
        $this->assertSame('ocr', $edition->text_status);
        $this->assertSame(4, $edition->ocr_pages_total);
        $this->assertSame([], $this->read, 'OCR waits for the scheduled run, not the upload request');

        // A page that fails stops the run; what was read is kept and the rest resumes later.
        $this->failPages = [2];
        $this->artisan('epaper:index')->assertSuccessful();
        $edition->refresh();
        $this->assertSame([1], $this->read);
        $this->assertSame(1, $edition->ocr_pages_done);
        $this->assertSame('ocr', $edition->text_status);
        $this->assertStringContainsString('Page 2', $edition->text_error);

        $this->failPages = [];
        $this->artisan('epaper:index')->assertSuccessful();
        $edition->refresh();
        $this->assertSame([1, 2, 3, 4], $this->read, 'Page 1 is not read twice');
        $this->assertCount(1, $this->uploads, 'The PDF is uploaded once and reused');
        $this->assertSame('done', $edition->text_status);
        $this->assertSame(3, $edition->text_pages, 'Page 3 had no text');
        $this->assertSame('ocr', $edition->pages()->where('page_number', 1)->value('source'));

        // Indexed for the Researcher Portal, flagged as OCR text.
        $this->assertNotNull($edition->text_indexed_at);
        $chunk = SearchableChunk::where('document_id', "epaper:{$edition->id}:1")->first();
        $this->assertTrue($chunk->metadata['ocr']);

        // And searchable in the reader.
        $this->actingAs(\App\Models\User::factory()->create(['is_admin' => true]), 'sanctum')
            ->getJson("/api/epaper/editions/{$edition->id}/search?q=coffee")
            ->assertOk()
            ->assertJsonCount(3, 'matches');
    }

    public function test_a_born_digital_paper_with_a_few_picture_pages_is_not_sent_to_ocr(): void
    {
        $text = str_repeat('The budget allocates more money to roads this year. ', 8);
        $edition = $this->edition([$text, $text, '', $text]);
        app(EpaperProcessor::class)->process($edition, indexNow: false);

        $this->assertSame('done', $edition->fresh()->text_status);
        $this->assertSame([], $this->uploads);
    }
}
