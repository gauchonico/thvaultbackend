<?php

namespace Tests\Feature;

use App\Models\EpaperEdition;
use App\Models\Publication;
use App\Models\User;
use App\Search\SearchIndexer;
use App\Search\SourceDocument;
use App\Services\AiClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ResearcherHomeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.embeddings.dimensions' => 3]);

        // Three-topic "embeddings" that match the economy, health and sports topic descriptions.
        $this->app->instance(AiClient::class, new class extends AiClient {
            public function hasApiKey(): bool { return true; }
            public function embeddingSignature(): string { return 'fake:3'; }
            public function embedBatch(array $texts, bool $isQuery = false): array
            {
                return array_map(function ($text) {
                    $v = array_map(fn ($w) => (float) substr_count(strtolower($text), $w), ['econom', 'health', 'football']);
                    $n = sqrt(array_sum(array_map(fn ($x) => $x * $x, $v))) ?: 1;
                    return array_map(fn ($x) => $x / $n, $v);
                }, $texts);
            }
            // The AI is "down": the digest falls back to similarity and opening sentences.
            public function storyNotes(array $stories, array $topics): array { return []; }
        });
    }

    private function story(string $id, string $outlet, string $title, string $text, string $at = '2026-11-09T06:00:00'): void
    {
        app(SearchIndexer::class)->index(new SourceDocument(
            id: $id, outlet: $outlet, title: $title, text: $text, url: "https://example.com/{$id}", publishedAt: $at,
        ));
    }

    public function test_onboarding_saves_topics_and_sources_once(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')->getJson('/api/v1/researcher/prefs')
            ->assertOk()
            ->assertJsonPath('onboarded_at', null)
            ->assertJsonPath('topic_options.0.slug', 'parliament');

        $this->putJson('/api/v1/researcher/prefs', ['topics' => ['oil', 'nonsense'], 'outlets' => []])
            ->assertUnprocessable();

        $first = $this->putJson('/api/v1/researcher/prefs', ['topics' => ['economy', 'courts'], 'outlets' => ['Daily Monitor']])
            ->assertOk()
            ->assertJsonPath('topics', ['economy', 'courts'])
            ->json('onboarded_at');
        $this->assertNotNull($first);

        // Skipping (nothing chosen) still counts as onboarded; editing later keeps the first date.
        $this->putJson('/api/v1/researcher/prefs', ['topics' => [], 'outlets' => []])
            ->assertOk()
            ->assertJsonPath('onboarded_at', $first);
    }

    public function test_top_five_follows_the_researchers_topics_and_sources(): void
    {
        Carbon::setTestNow('2026-11-09 12:00:00');
        $this->story('a1', 'NTV Uganda', 'Shilling gains', 'The economy grew and the economy is steady. Traders welcomed it.');
        $this->story('a2', 'Daily Monitor', 'Inflation eases', 'The economy cooled as inflation eased. Economists expect more.');
        $this->story('a3', 'KFM', 'Clinics strike', 'Health workers at clinics went on strike over pay. Health services stalled.');
        $this->story('a4', 'NTV Uganda', 'Cranes win', 'Football fans cheered as the Cranes won the football match.');
        $this->story('a5', 'Daily Monitor', 'Shilling gains', 'The economy grew and the economy is steady, the Monitor reports.');
        $this->story('old', 'NTV Uganda', 'Old economy story', 'The economy earlier this week.', '2026-11-05T06:00:00');

        $user = User::factory()->create(['research_prefs' => ['topics' => ['economy'], 'outlets' => []]]);
        $daily = $this->actingAs($user, 'sanctum')->getJson('/api/v1/researcher/digest')->assertOk();

        $titles = collect($daily->json('stories'))->pluck('title');
        $this->assertEqualsCanonicalizing(['Shilling gains', 'Inflation eases'], $titles->all(), 'Only economy news from the last day, each story once');
        $shilling = collect($daily->json('stories'))->firstWhere('title', 'Shilling gains');
        $this->assertSame('Economy & Markets', $shilling['topic']);
        $this->assertCount(1, $shilling['also_in']);
        $this->assertStringStartsWith('The economy grew and the economy is steady', $shilling['line']);

        // The weekly list reaches back further.
        $weekly = $this->getJson('/api/v1/researcher/digest?period=weekly')->assertOk();
        $this->assertContains('Old economy story', collect($weekly->json('stories'))->pluck('title'));

        // Chosen sources only.
        $user->forceFill(['research_prefs' => ['topics' => ['economy', 'health'], 'outlets' => ['KFM']]])->save();
        $this->assertSame(['Clinics strike'], collect($this->getJson('/api/v1/researcher/digest')->json('stories'))->pluck('title')->all());
    }

    public function test_next_edition_window_is_learnt_from_past_uploads(): void
    {
        // 04:00 in Kampala. (A test clock set in another timezone would change how stored times read back.)
        Carbon::setTestNow('2026-11-09 01:00:00');
        $paper = Publication::create(['name' => 'Daily Monitor', 'slug' => 'daily-monitor', 'country' => 'Uganda']);

        // Uploaded at 05:40, 06:10 and 06:50 Kampala time on the three days before today.
        foreach (['2026-11-06 05:40', '2026-11-07 06:10', '2026-11-08 06:50'] as $at) {
            $edition = EpaperEdition::create([
                'publication_id' => $paper->id, 'issue_date' => substr($at, 0, 10), 'file_path' => 'x.pdf',
                'access_level' => 'subscribers', 'is_published' => true,
            ]);
            $edition->forceFill(['created_at' => Carbon::parse($at, 'Africa/Kampala')->utc()])->save();
        }

        $this->actingAs(User::factory()->create(), 'sanctum')->getJson('/api/v1/researcher/editions')
            ->assertOk()
            ->assertJsonPath('0.publication.name', 'Daily Monitor')
            ->assertJsonPath('0.latest.issue_date', '2026-11-08')
            ->assertJsonPath('0.out_today', false)
            ->assertJsonPath('0.every_days', 1)
            ->assertJsonPath('0.next_date', '2026-11-09')
            ->assertJsonPath('0.window', ['from' => '05:30', 'to' => '07:00']);
    }
}
