<?php

namespace App\Research;

use App\Models\SearchableChunk;
use App\Models\User;
use App\Search\SearchIndex;
use App\Services\AiClient;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * The Researcher Portal's Top 5. Once an hour every topic is searched by meaning
 * over the latest news (research:digest); each researcher's five are then picked
 * from those lists by the topics and outlets they chose, so a visit costs nothing.
 */
class ResearchDigest
{
    public const PERIODS = ['daily' => 36, 'weekly' => 24 * 7]; // hours of news each covers
    private const PER_TOPIC = 12;
    private const MIN_SIMILARITY = 0.5;
    private const MAX_PER_OUTLET = 2;
    private const LINE_BATCH = 15;

    public function __construct(private readonly AiClient $ai, private readonly SearchIndex $index)
    {
    }

    /**
     * Searches every topic and stores the results.
     *
     * @return array{period: string, from: string, to: string, built_at: string, stories: array}
     */
    public function build(string $period, bool $withLines = true): array
    {
        // A quiet day (or a local archive that stopped ingesting) shows the latest news
        // there is, rather than an empty panel.
        $latest = SearchableChunk::query()->max('published_at');
        $to = $latest ? Carbon::parse($latest)->min(now()) : now();
        $from = $to->copy()->subHours(self::PERIODS[$period]);

        $vectors = $this->topicVectors();
        $stories = [];

        foreach (ResearchTopics::slugs() as $slug) {
            if (empty($vectors[$slug])) continue;

            $matches = $this->index
                ->search(ResearchTopics::description($slug), $vectors[$slug], ['date_from' => $from->toDateTimeString()], self::PER_TOPIC * 2)
                ->filter(fn ($m) => $m['score'] >= self::MIN_SIMILARITY)
                ->take(self::PER_TOPIC);

            foreach ($matches as $m) {
                $chunk = $m['chunk'];
                $stories[$chunk->document_id] ??= $this->story($chunk);
                $stories[$chunk->document_id]['topics'][$slug] = round($m['score'], 4);
            }
        }

        $stories = $this->mergeRepeats($this->addNotes(array_values($stories), $withLines));

        $digest = [
            'period'   => $period,
            'from'     => $from->toIso8601String(),
            'to'       => $to->toIso8601String(),
            'built_at' => now()->toIso8601String(),
            'stories'  => $stories,
        ];
        Cache::put($this->cacheKey($period), $digest, now()->addDays(2));

        return $digest;
    }

    /** This researcher's five, best first. */
    public function forUser(User $user, string $period): array
    {
        $digest = Cache::get($this->cacheKey($period));
        if (!$digest) {
            try {
                // First visit before the hourly run: build it now, without the AI lines.
                $digest = $this->ai->hasApiKey() ? $this->build($period, withLines: false) : null;
            } catch (\Throwable $e) {
                report($e);
                $digest = null;
            }
        }
        if (!$digest) {
            return ['period' => $period, 'from' => null, 'to' => null, 'built_at' => null, 'stories' => []];
        }

        $prefs = $user->research_prefs ?? [];
        $topics = array_values(array_intersect($prefs['topics'] ?? [], ResearchTopics::slugs()));
        $outlets = $prefs['outlets'] ?? [];
        $span = max(1, Carbon::parse($digest['from'])->diffInSeconds(Carbon::parse($digest['to'])));

        $ranked = collect($digest['stories'])
            ->when($outlets, fn ($c) => $c->filter(fn ($s) => array_intersect([$s['outlet'], ...$s['also_in']], $outlets)))
            ->map(function ($s) use ($topics, $digest, $span) {
                // How well it fits their topics (any topic when they chose none), and a
                // nudge for newer stories so a day-old match doesn't beat this morning's.
                $scores = $topics ? array_intersect_key($s['topics'], array_flip($topics)) : $s['topics'];
                if (!$scores) return null;

                $age = Carbon::parse($digest['to'])->diffInSeconds(Carbon::parse($s['published_at'] ?? $digest['from']));
                $best = array_keys($scores, max($scores))[0];

                return $s + [
                    'score' => max($scores) + 0.04 * (1 - min(1, $age / $span)) + 0.02 * min(3, count($s['also_in'])),
                    'topic' => ResearchTopics::label($best),
                ];
            })
            ->filter()
            ->sortByDesc('score');

        // No more than two from one outlet, so a single paper's pages don't fill the list.
        $picked = [];
        $perOutlet = [];
        foreach ($ranked as $s) {
            if (($perOutlet[$s['outlet']] ?? 0) >= self::MAX_PER_OUTLET) continue;
            $perOutlet[$s['outlet']] = ($perOutlet[$s['outlet']] ?? 0) + 1;
            unset($s['topics'], $s['score']);
            $picked[] = $s;
            if (count($picked) === 5) break;
        }

        return [
            'period'   => $period,
            'from'     => $digest['from'],
            'to'       => $digest['to'],
            'built_at' => $digest['built_at'],
            'stories'  => $picked,
        ];
    }

    public function forget(): void
    {
        foreach (array_keys(self::PERIODS) as $period) {
            Cache::forget($this->cacheKey($period));
        }
    }

    private function cacheKey(string $period): string
    {
        return "research-digest:{$period}";
    }

    /** Topic descriptions never change, so each is embedded once per embedding model. */
    private function topicVectors(): array
    {
        $key = 'research-topic-vectors:' . md5($this->ai->embeddingSignature() . json_encode(ResearchTopics::ALL));

        return Cache::rememberForever($key, function () {
            $slugs = ResearchTopics::slugs();
            $vectors = $this->ai->embedBatch(array_map(fn ($s) => ResearchTopics::description($s), $slugs), true);

            return array_combine($slugs, array_pad($vectors, count($slugs), []));
        });
    }

    private function story(SearchableChunk $chunk): array
    {
        $title = $chunk->source_title;
        // ePaper titles read "Daily Monitor, 2 Nov 2026, page 13: headline"; the card shows the outlet and page itself.
        if ($chunk->source_type === 'epaper' && str_contains($title, ': ')) {
            $title = Str::after($title, ': ');
        }

        return [
            'id'           => $chunk->document_id,
            'title'        => $title,
            'outlet'       => $chunk->outlet,
            'source_type'  => $chunk->source_type,
            'source_url'   => $chunk->source_url,
            'source_ref'   => $chunk->source_ref,
            'access_level' => $chunk->access_level,
            'published_at' => optional($chunk->published_at)->toIso8601String(),
            'line'         => $this->firstSentence($chunk->chunk_content),
            'text'         => Str::words($chunk->chunk_content, 90),
            'topics'       => [],
        ];
    }

    /**
     * Swaps each story's opening sentence for an AI one-liner and its topics for the
     * ones the AI says it is about (similarity alone is too blunt: a health story sits
     * almost as close to "oil and mining" as to "health"). Remembered per story.
     */
    private function addNotes(array $stories, bool $withLines): array
    {
        $missing = [];
        foreach ($stories as $i => $s) {
            $note = Cache::get($this->noteKey($s));
            if ($note) {
                $stories[$i] = $this->applyNote($s, $note);
            } elseif ($withLines) {
                $missing[] = $i;
            }
        }

        if ($missing && $this->ai->hasApiKey()) {
            foreach (array_chunk($missing, self::LINE_BATCH) as $batch) {
                $notes = $this->ai->storyNotes(array_map(fn ($i) => [
                    'title' => $stories[$i]['title'],
                    'text'  => $stories[$i]['text'],
                ], $batch), ResearchTopics::descriptions());

                foreach ($notes as $n => $note) {
                    $i = $batch[$n];
                    Cache::put($this->noteKey($stories[$i]), $note, now()->addDays(30));
                    $stories[$i] = $this->applyNote($stories[$i], $note);
                }
            }
        }

        return array_map(function ($s) {
            if (empty($s['noted']) && $s['topics']) {
                // No AI verdict: keep only the topic it sits closest to.
                $best = max($s['topics']);
                $s['topics'] = array_filter($s['topics'], fn ($score) => $score >= $best - 0.005);
            }
            unset($s['text'], $s['noted']);
            return $s;
        }, $stories);
    }

    private function applyNote(array $story, array $note): array
    {
        $best = $story['topics'] ? max($story['topics']) : self::MIN_SIMILARITY;
        $story['line'] = $note['line'];
        // Keep the similarity as the strength of the match; a topic the search didn't
        // reach still counts at the story's best score.
        $story['topics'] = collect($note['topics'])
            ->mapWithKeys(fn ($slug) => [$slug => $story['topics'][$slug] ?? $best])
            ->all();
        $story['noted'] = true;

        return $story;
    }

    /**
     * The same story in several places (NTV and the Monitor, or one paper's two
     * editions) shows once, and being widely carried counts in its favour.
     */
    private function mergeRepeats(array $stories): array
    {
        return collect($stories)
            ->groupBy(fn ($s) => Str::of($s['title'])->lower()->replaceMatches('/[^a-z0-9]+/', ' ')->trim()->value())
            ->map(function ($same) {
                $first = $same->sortByDesc(fn ($s) => $s['access_level'] === 'public')->first();
                $first['also_in'] = $same->pluck('outlet')->unique()->reject(fn ($o) => $o === $first['outlet'])->values()->all();
                return $first;
            })
            ->values()
            ->all();
    }

    private function noteKey(array $story): string
    {
        return 'research-note:' . md5($story['id'] . $story['text']);
    }

    private function firstSentence(string $text): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text));
        $sentence = preg_match('/^.{20,}?[.!?](?=\s+\p{Lu}|$)/u', $text, $m) ? $m[0] : $text;

        return Str::words($sentence, 28);
    }
}
