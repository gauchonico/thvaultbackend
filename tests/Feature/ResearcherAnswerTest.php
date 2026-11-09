<?php

namespace Tests\Feature;

use App\Models\User;
use App\Search\SearchIndexer;
use App\Search\SourceDocument;
use App\Services\AiClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ResearcherAnswerTest extends TestCase
{
    use RefreshDatabase;

    /** What the fake AI was asked to interpret, and the filters it "reads". */
    public array $interpreted = [];
    public ?array $reads = null;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.embeddings.dimensions' => 3, 'services.researcher.synthesis_enabled' => true]);

        $test = $this;
        $this->app->instance(AiClient::class, new class($test) extends AiClient {
            public function __construct(private readonly ResearcherAnswerTest $test) { parent::__construct(); }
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
            public function interpretQuery(string $query, ?string $previous, array $outlets, string $today): ?array
            {
                $this->test->interpreted[] = compact('query', 'previous', 'outlets');
                return $this->test->reads;
            }
            // Cites the candidates by their own numbers, out of order, the way models do.
            public function rankAndSummarize(string $query, array $passages): ?array
            {
                $last = count($passages) - 1;
                return [
                    'relevant'   => [0],
                    'summary'    => "Prices rose [{$last}]. Farmers gained [0, {$last}] .",
                    'follow_ups' => ['Which districts?'],
                ];
            }
        });

        foreach ([
            ['m1', 'Daily Monitor', 'Coffee prices climb', 'Coffee coffee prices rose in Masaka.', '2025-03-10T08:00:00'],
            ['m2', 'Daily Monitor', 'Coffee farmers gain', 'Coffee farmers earned more from coffee.', '2025-09-01T08:00:00'],
            ['n1', 'NTV Uganda', 'Coffee exports', 'Coffee exports grew.', '2025-04-01T08:00:00'],
        ] as [$id, $outlet, $title, $text, $at]) {
            app(SearchIndexer::class)->index(new SourceDocument(id: $id, outlet: $outlet, title: $title, text: $text, url: "https://x.test/{$id}", publishedAt: $at));
        }
    }

    private function search(array $params)
    {
        return $this->actingAs(User::factory()->create(), 'sanctum')->postJson('/api/v1/researcher/search', $params)->assertOk();
    }

    public function test_filters_read_from_the_question_narrow_the_search_and_come_back_as_chips(): void
    {
        $this->reads = ['query' => 'coffee prices', 'outlet' => 'Daily Monitor', 'source_type' => null, 'date_from' => '2025-01-01', 'date_to' => '2025-06-30'];

        $res = $this->search(['query' => 'What did the Monitor say about coffee prices in the first half of 2025?']);

        $this->assertSame(['Daily Monitor', 'NTV Uganda'], $this->interpreted[0]['outlets']);
        $res->assertJsonPath('understood.brand', 'Daily Monitor')
            ->assertJsonPath('understood.date_to', '2025-06-30')
            ->assertJsonPath('understood.query', 'coffee prices');
        $titles = collect($res->json('timeline'))->flatMap(fn ($g) => collect($g['results'])->pluck('source_title'));
        $this->assertSame(['Coffee prices climb'], $titles->all(), 'Only the Monitor, only January to June');
    }

    public function test_a_filter_the_researcher_set_wins_and_removing_chips_searches_as_typed(): void
    {
        $this->reads = ['query' => 'coffee', 'outlet' => 'Daily Monitor', 'source_type' => null, 'date_from' => null, 'date_to' => null];

        $this->search(['query' => 'coffee in the Monitor please', 'brand' => 'NTV Uganda'])
            ->assertJsonPath('brand', 'NTV Uganda')
            ->assertJsonPath('understood.brand', null);

        $this->search(['query' => 'coffee in the Monitor please', 'interpret' => false])
            ->assertJsonPath('understood', null)
            ->assertJsonPath('brand', null);
        $this->assertCount(1, $this->interpreted);
    }

    public function test_answers_number_their_sources_in_reading_order_and_link_each_to_a_result(): void
    {
        $res = $this->search(['query' => 'how did coffee prices change for farmers']);

        $res->assertJsonPath('summary', 'Prices rose [1]. Farmers gained [2][1].')
            ->assertJsonPath('follow_ups', ['Which districts?']);

        $resultIds = collect($res->json('timeline'))->flatMap(fn ($g) => collect($g['results'])->pluck('id'));
        $cited = collect($res->json('citations'));
        $this->assertSame([1, 2], $cited->pluck('n')->all());
        // A passage cited but not listed as relevant is still shown, so every [n] has a card.
        $this->assertEmpty($cited->pluck('id')->diff($resultIds));
    }

    public function test_follow_ups_send_the_previous_question_along(): void
    {
        $this->search(['query' => 'and in Kenya?', 'previous_query' => 'coffee prices in Uganda']);
        $this->assertSame('coffee prices in Uganda', $this->interpreted[0]['previous']);
    }
}
