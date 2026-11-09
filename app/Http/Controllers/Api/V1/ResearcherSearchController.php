<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\SearchableChunk;
use App\Search\SearchIndex;
use App\Services\AiClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class ResearcherSearchController extends Controller
{
    // Closest articles (one best-matching chunk each) handed to the AI to judge.
    private const CANDIDATE_ARTICLES = 20;
    // Below this cosine score a Gemini match is noise for any query (measured: unrelated
    // articles land at 0.54–0.65, real answers 0.60–0.75), so don't even send it.
    // Keyword matches are kept regardless: an exact name is a real lead.
    private const MIN_SIMILARITY = 0.5;
    // Without the AI judge, keep only results this close to the best match.
    private const FALLBACK_MARGIN = 0.06;
    private const FALLBACK_MAX_RESULTS = 10;
    private const PASSAGE_WORDS = 80;
    // Paywalled outlets show researchers a teaser, not the full passage.
    private const SUBSCRIBER_EXCERPT_WORDS = 50;

    public function __construct(private readonly AiClient $ai, private readonly SearchIndex $index)
    {
    }

    // POST /api/v1/researcher/search
    public function search(Request $request): JsonResponse
    {
        $data = $request->validate([
            'query'     => 'required|string|min:2|max:500',
            'brand'     => 'nullable|string|max:255',
            'type'      => 'nullable|in:article,epaper',
            'date_from' => 'nullable|date',
            'date_to'   => 'nullable|date|after_or_equal:date_from',
            // The question before this one, so follow-ups ("and in Kenya?") make sense.
            'previous_query' => 'nullable|string|max:500',
            // false: search exactly as given (after the researcher removed a filter we read).
            'interpret' => 'nullable|boolean',
        ]);

        if (!$this->ai->hasApiKey()) {
            return response()->json([
                'message' => 'Researcher search is not configured yet — set an embeddings provider on the server.',
            ], 503);
        }

        // Filters read from the question, unless the researcher set that filter themselves.
        $understood = $this->interpret($data);
        $searchText = $understood['query'] ?? $data['query'];
        $filters = [
            'outlet'      => $data['brand'] ?? $understood['outlet'] ?? null,
            'source_type' => $data['type'] ?? $understood['source_type'] ?? null,
            'date_from'   => $data['date_from'] ?? $understood['date_from'] ?? null,
            'date_to'     => $data['date_to'] ?? $understood['date_to'] ?? null,
        ];
        if ($filters['date_from'] && $filters['date_to'] && $filters['date_from'] > $filters['date_to']) {
            $filters['date_from'] = $filters['date_to'] = null;
        }

        try {
            $queryVector = $this->ai->embed($searchText);
        } catch (ConnectionException $e) {
            // The embeddings backend (e.g. a tunnelled Ollama host) couldn't be reached at
            // all — most likely it's simply offline right now, not a real application error.
            report($e);
            return response()->json([
                'message' => 'Researcher search is temporarily unavailable — our search backend is offline right now. Please check back soon.',
            ], 503);
        } catch (\Throwable $e) {
            report($e);
            return response()->json(['message' => 'Failed to process the search query. Please try again.'], 502);
        }

        if (empty($queryVector)) {
            return response()->json(['message' => 'Failed to process the search query. Please try again.'], 502);
        }

        $scored = $this->index
            ->search($searchText, $queryVector, [
                ...$filters,
                // An end date covers that whole day.
                'date_to' => $filters['date_to'] && strlen($filters['date_to']) === 10 ? $filters['date_to'] . ' 23:59:59' : $filters['date_to'],
            ], self::CANDIDATE_ARTICLES * 2)
            ->filter(fn ($item) => $item['keyword'] || $item['score'] >= self::MIN_SIMILARITY)
            ->take(self::CANDIDATE_ARTICLES)
            ->values();

        $judged = null;
        if (config('services.researcher.synthesis_enabled') && $scored->isNotEmpty()) {
            $judged = $this->ai->rankAndSummarize(
                $data['query'],
                $scored->map(fn ($item) => [
                    'title' => $item['chunk']->source_title,
                    'brand' => $item['chunk']->outlet,
                    'date'  => optional($item['chunk']->published_at)->toDateString(),
                    'text'  => Str::words($item['chunk']->chunk_content, self::PASSAGE_WORDS),
                ])->all()
            );
        }

        $citations = [];
        $followUps = [];
        if ($judged !== null) {
            // Only what the AI judged relevant, most useful first.
            $keptIdx = $judged['relevant'];
            [$summary, $citations] = $this->numberCitations($judged['summary'], $scored, $keptIdx);
            $kept = collect($keptIdx)->map(fn ($i) => $scored[$i]);
            $followUps = $judged['follow_ups'];
        } else {
            // AI off or failed: keep keyword matches and results close to the best match.
            $best = $scored->max('score') ?? 0;
            $kept = $scored
                ->filter(fn ($item) => $item['keyword'] || $item['score'] >= $best - self::FALLBACK_MARGIN)
                ->take(self::FALLBACK_MAX_RESULTS);
            $summary = null;
        }

        // ePaper pages are ours: a subscriber reads them in full. Other paywalled outlets stay teasers.
        $readsEpaper = $request->user()->seesAllContent() || $request->user()->isPaidSubscriber();
        $results = $kept->map(fn ($item) => $this->formatResult($item['chunk'], $item['score'], $readsEpaper))->values();

        return response()->json([
            'query'         => $data['query'],
            'brand'         => $filters['outlet'],
            'type'          => $filters['source_type'],
            'date_from'     => $filters['date_from'],
            'date_to'       => $filters['date_to'],
            // What we read from the question, shown as removable chips.
            'understood'    => $understood ? [
                'query'       => $understood['query'] !== $data['query'] ? $understood['query'] : null,
                'brand'       => empty($data['brand']) ? $understood['outlet'] : null,
                'type'        => empty($data['type']) ? $understood['source_type'] : null,
                'date_from'   => empty($data['date_from']) ? $understood['date_from'] : null,
                'date_to'     => empty($data['date_to']) ? $understood['date_to'] : null,
            ] : null,
            'summary'       => $summary,
            // [n] in the summary => the result it cites.
            'citations'     => $citations,
            'follow_ups'    => $followUps,
            'total_results' => $results->count(),
            'timeline'      => $this->groupByMonth($results),
        ]);
    }

    /** What the question asks for, when there's a chat model to ask and something to read. */
    private function interpret(array $data): ?array
    {
        $plain = str_word_count($data['query']) <= 3 && empty($data['previous_query']);
        if (!config('services.researcher.synthesis_enabled') || ($data['interpret'] ?? true) === false || $plain) {
            return null;
        }

        $outlets = Cache::remember('researcher-outlet-names', 600, fn () => SearchableChunk::query()->distinct()->orderBy('outlet')->pluck('outlet')->all());

        return $this->ai->interpretQuery($data['query'], $data['previous_query'] ?? null, $outlets, now('Africa/Kampala')->toDateString());
    }

    /**
     * The AI cites passages by their candidate numbers ([7][2]); researchers see them
     * numbered 1, 2, 3… in reading order, each tied to its result. A cited passage the
     * AI forgot to list as relevant is kept, since the answer rests on it.
     *
     * @return array{0: ?string, 1: array<int, array{n: int, id: int}>}
     */
    private function numberCitations(?string $summary, $scored, array &$keptIdx): array
    {
        if ($summary === null) {
            return [null, []];
        }

        $numbers = [];
        $summary = preg_replace_callback('/\[(\d+(?:\s*,\s*\d+)*)\]/', function ($m) use (&$numbers, $scored, &$keptIdx) {
            $out = '';
            foreach (preg_split('/\s*,\s*/', $m[1]) as $i) {
                $i = (int) $i;
                if (!isset($scored[$i])) continue;
                if (!in_array($i, $keptIdx, true)) $keptIdx[] = $i;
                $numbers[$i] ??= count($numbers) + 1;
                $out .= "[{$numbers[$i]}]";
            }
            return $out;
        }, $summary);

        // Tidy spaces left before full stops by dropped markers.
        $summary = trim(preg_replace('/\s+([.,;])/', '$1', $summary));
        $citations = collect($numbers)->map(fn ($n, $i) => ['n' => $n, 'id' => $scored[$i]['chunk']->id])->values()->all();

        return [$summary, $citations];
    }

    // GET /api/v1/researcher/outlets — what's in the archive, for the filters.
    public function outlets(): JsonResponse
    {
        $rows = SearchableChunk::query()
            ->selectRaw('outlet, source_type, COUNT(DISTINCT document_id) AS documents')
            ->groupBy('outlet', 'source_type')->orderBy('outlet')->get();

        return response()->json($rows->groupBy('outlet')->map(fn ($types, $outlet) => [
            'name'  => $outlet,
            'types' => $types->mapWithKeys(fn ($t) => [$t->source_type => (int) $t->documents]),
        ])->values());
    }

    private function formatResult(SearchableChunk $chunk, float $score, bool $readsEpaper = false): array
    {
        $full = $chunk->access_level === 'public' || ($chunk->source_type === 'epaper' && $readsEpaper);

        return [
            'id'            => $chunk->id,
            'brand_name'    => $chunk->outlet,
            'source_type'   => $chunk->source_type,
            'source_title'  => $chunk->source_title,
            'source_url'    => $chunk->source_url,
            'source_ref'    => $chunk->source_ref,
            'access_level'  => $chunk->access_level,
            'excerpt'       => $full
                ? $chunk->chunk_content
                : Str::words($chunk->chunk_content, self::SUBSCRIBER_EXCERPT_WORDS),
            'published_at'  => optional($chunk->published_at)->toIso8601String(),
            'metadata'      => $chunk->metadata,
            'relevance'     => round($score, 4),
        ];
    }

    /**
     * Groups already-ranked results into a chronological timeline, most recent
     * month first, preserving each group's internal relevance ordering.
     */
    private function groupByMonth($results): array
    {
        $groups = $results->groupBy(function ($r) {
            return $r['published_at'] ? substr($r['published_at'], 0, 7) : 'undated';
        });

        return $groups->keys()
            ->sortByDesc(fn ($period) => $period) // "undated" naturally sorts last against YYYY-MM
            ->map(function ($period) use ($groups) {
                $label = $period === 'undated'
                    ? 'Undated'
                    : \Carbon\Carbon::createFromFormat('Y-m', $period)->format('F Y');

                return [
                    'period'  => $period,
                    'label'   => $label,
                    'results' => $groups[$period]->values(),
                ];
            })
            ->values()
            ->all();
    }
}
