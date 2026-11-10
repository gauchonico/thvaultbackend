<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Embeddings + chat completion client, provider-switchable via EMBEDDINGS_PROVIDER
 * ('openai', 'gemini' or 'ollama'). Gemini (Google AI Studio) has a free tier that
 * needs no card, which makes it the hosted option for demos. Ollama runs locally (no API key, no per-call cost) — the
 * default for Phase 1 while OpenAI billing isn't set up. Swap back to OpenAI later
 * by changing one env var; nothing else in the app needs to change, since chunk
 * embeddings are ingested fresh per-provider (dimensions differ: 1536 vs 768).
 */
class AiClient
{
    private string $provider;

    // OpenAI
    private string $openAiKey;
    private string $openAiEmbeddingModel;
    private string $openAiChatModel;

    // Gemini
    private string $geminiKey;
    private string $geminiEmbeddingModel;
    private string $geminiChatModel;
    private int $geminiDimensions;
    private string $geminiOcrModel;

    // Ollama
    private string $ollamaBaseUrl;
    private string $ollamaEmbeddingModel;
    private string $ollamaChatModel;

    public function __construct()
    {
        $this->provider = (string) config('services.embeddings.provider', 'openai');

        $this->openAiKey = (string) config('services.openai.key');
        $this->openAiEmbeddingModel = (string) config('services.openai.embedding_model', 'text-embedding-3-small');
        $this->openAiChatModel = (string) config('services.openai.chat_model', 'gpt-4o-mini');

        $this->geminiKey = (string) config('services.gemini.key');
        $this->geminiEmbeddingModel = (string) config('services.gemini.embedding_model', 'gemini-embedding-001');
        $this->geminiChatModel = (string) config('services.gemini.chat_model', 'gemini-flash-lite-latest');
        $this->geminiDimensions = (int) config('services.gemini.dimensions', 768);
        $this->geminiOcrModel = (string) config('services.gemini.ocr_model', $this->geminiChatModel);

        $this->ollamaBaseUrl = rtrim((string) config('services.ollama.base_url', 'http://localhost:11434'), '/');
        $this->ollamaEmbeddingModel = (string) config('services.ollama.embedding_model', 'nomic-embed-text');
        $this->ollamaChatModel = (string) config('services.ollama.chat_model', 'llama3.2:3b');
    }

    /**
     * Whether this client is usable as configured — for OpenAI that means an API
     * key is set; for Ollama it's always "configured" (no key needed), though the
     * server still might not be running (that surfaces as a request failure).
     */
    public function hasApiKey(): bool
    {
        return match ($this->provider) {
            'ollama' => true,
            'gemini' => $this->geminiKey !== '',
            default  => $this->openAiKey !== '',
        };
    }

    public function providerName(): string
    {
        return $this->provider;
    }

    /**
     * Identifies the vectors this client produces. Vectors from different models
     * can't be compared, so the search index stores this (hashed with each
     * passage) and re-embeds anything made by another model.
     */
    public function embeddingSignature(): string
    {
        return match ($this->provider) {
            'ollama' => "ollama:{$this->ollamaEmbeddingModel}",
            'gemini' => "gemini:{$this->geminiEmbeddingModel}:{$this->geminiDimensions}",
            default  => "openai:{$this->openAiEmbeddingModel}",
        };
    }

    /**
     * @param string[] $texts
     * @return array<int, float[]>
     */
    public function embedBatch(array $texts, bool $isQuery = false): array
    {
        if (empty($texts)) {
            return [];
        }

        return match ($this->provider) {
            'ollama' => $this->embedBatchOllama($texts),
            'gemini' => $this->embedBatchGemini($texts, $isQuery),
            default  => $this->embedBatchOpenAi($texts),
        };
    }

    /** Embeds a search query (Gemini tunes query and document vectors differently). */
    public function embed(string $text): array
    {
        return $this->embedBatch([$text], true)[0] ?? [];
    }

    /**
     * Embeddings rank passages by shared words and topic, not by what the question
     * means, so near-misses score almost as high as real answers. This asks the chat
     * model which passages genuinely answer the query and summarises only those, in
     * one call. Returns null (never throws) on failure so search can fall back to
     * similarity alone.
     *
     * @param array<int, array{title: string, brand: string, date: ?string, text: string}> $passages
     * The summary cites passages as [n] (their numbers here); follow_ups are questions
     * a researcher might ask next.
     *
     * @return array{relevant: int[], summary: ?string, follow_ups: string[]}|null
     */
    public function rankAndSummarize(string $query, array $passages): ?array
    {
        if (empty($passages)) {
            return ['relevant' => [], 'summary' => null, 'follow_ups' => []];
        }

        $context = collect($passages)
            ->map(fn ($p, $i) => "[{$i}] {$p['title']} ({$p['brand']}, {$p['date']})\n{$p['text']}")
            ->implode("\n\n");

        $systemPrompt = 'You are a research assistant for a Ugandan news archive. '
            . 'Decide which numbered passages genuinely help answer the user\'s question. Judge by meaning: '
            . 'a passage that only shares some words or a broad topic with the question is NOT relevant. '
            . 'Then answer the question in two to four neutral, factual sentences, using only the relevant passages '
            . 'and never adding details they do not contain. End every sentence with the numbers of the passages it '
            . 'relies on in square brackets, e.g. [3] or [0][4]. If the passages only partly answer the question, '
            . 'say plainly what they do not cover. '
            . 'Finally suggest up to three short follow-up questions (under 12 words each) a researcher might ask next. '
            . 'Respond with JSON only, in the form {"relevant": [passage numbers, most useful first], "summary": "...", '
            . '"follow_ups": ["..."]}. If no passage is relevant, respond {"relevant": [], "summary": null, "follow_ups": []}.';
        $userPrompt = "Question: \"{$query}\"\n\nPassages:\n{$context}";

        $raw = $this->chatJson($systemPrompt, $userPrompt);
        if ($raw === null) {
            return null;
        }

        $data = $this->decodeJson($raw);
        if (!is_array($data) || !is_array($data['relevant'] ?? null)) {
            report(new RuntimeException('Research ranking returned unusable output: ' . Str::limit((string) $raw, 300)));
            return null;
        }

        $relevant = collect($data['relevant'])
            ->filter(fn ($i) => is_numeric($i) && isset($passages[(int) $i]))
            ->map(fn ($i) => (int) $i)
            ->unique()
            ->values()
            ->all();
        $summary = is_string($data['summary'] ?? null) ? trim($data['summary']) : '';

        $followUps = collect(is_array($data['follow_ups'] ?? null) ? $data['follow_ups'] : [])
            ->filter(fn ($q) => is_string($q) && trim($q) !== '')
            ->map(fn ($q) => Str::limit(trim($q), 120))
            ->take(3)
            ->values()
            ->all();

        return [
            'relevant'   => $relevant,
            'summary'    => $relevant && $summary !== '' ? $summary : null,
            'follow_ups' => $relevant ? $followUps : [],
        ];
    }

    // ─── OCR (scanned ePaper pages) ──────────────────────────────────────────

    /** Only Gemini reads PDFs page by page; other providers leave scanned editions unsearchable. */
    public function canOcr(): bool
    {
        return $this->provider === 'gemini' && $this->geminiKey !== '';
    }

    /**
     * Uploads a PDF to Gemini's file store once, so each page can be read without
     * sending the whole paper again. Gemini deletes it after 48 hours.
     *
     * @return array{uri: string, expires_at: string}
     */
    public function uploadPdf(string $contents, string $name): array
    {
        $start = Http::withHeaders([
            'x-goog-api-key' => $this->geminiKey,
            'X-Goog-Upload-Protocol' => 'resumable',
            'X-Goog-Upload-Command' => 'start',
            'X-Goog-Upload-Header-Content-Length' => (string) strlen($contents),
            'X-Goog-Upload-Header-Content-Type' => 'application/pdf',
        ])->connectTimeout(10)->timeout(30)
            ->post('https://generativelanguage.googleapis.com/upload/v1beta/files', ['file' => ['display_name' => $name]]);

        $uploadUrl = $start->header('X-Goog-Upload-URL');
        if ($start->failed() || !$uploadUrl) {
            throw new RuntimeException('Gemini file upload could not start: ' . Str::limit($start->body(), 300));
        }

        $done = Http::withHeaders([
            'X-Goog-Upload-Offset' => '0',
            'X-Goog-Upload-Command' => 'upload, finalize',
        ])->connectTimeout(10)->timeout(300)
            ->withBody($contents, 'application/pdf')
            ->post($uploadUrl);

        $file = $done->json('file');
        if ($done->failed() || empty($file['uri'])) {
            throw new RuntimeException('Gemini file upload failed: ' . Str::limit($done->body(), 300));
        }

        // Large PDFs are processed for a few seconds before they can be used.
        for ($i = 0; ($file['state'] ?? 'ACTIVE') === 'PROCESSING' && $i < 30; $i++) {
            sleep(2);
            $file = Http::withHeaders(['x-goog-api-key' => $this->geminiKey])->timeout(15)
                ->get("https://generativelanguage.googleapis.com/v1beta/{$file['name']}")->json() ?? $file;
        }
        if (($file['state'] ?? 'ACTIVE') !== 'ACTIVE') {
            throw new RuntimeException('Gemini could not process the PDF: ' . ($file['error']['message'] ?? $file['state']));
        }

        return ['uri' => $file['uri'], 'expires_at' => $file['expirationTime'] ?? now()->addHours(47)->toIso8601String()];
    }

    /**
     * The printed words on one page of an uploaded PDF, article by article. Returns ''
     * for a page with no text (a photo or advert). Throws when the request fails, so
     * the page is tried again later rather than saved empty.
     */
    public function ocrPage(string $fileUri, int $page, int $pageCount): string
    {
        $prompt = "Transcribe the printed text on page {$page} of this {$pageCount}-page newspaper PDF, and only that page. "
            . 'Go article by article in reading order: each headline on its own line, then the story text as plain paragraphs. '
            . 'Join words hyphenated across column lines. Include everything printed: captions, front-page teasers, '
            . 'and adverts, tenders, public and legal notices in full (researchers search those too). '
            . 'Skip only page numbers and the running header. '
            . 'Copy the text exactly; never summarise, translate or guess. Write [illegible] where print cannot be read. '
            . 'Plain text only, no markdown. If the page has no readable text, reply exactly NO_TEXT.';

        $response = Http::retry(2, 1500, fn ($e) => $e instanceof \Illuminate\Http\Client\RequestException && in_array($e->response->status(), [429, 500, 503], true), throw: false)
            ->withHeaders(['x-goog-api-key' => $this->geminiKey])
            ->connectTimeout(10)
            ->timeout(180)
            ->post("https://generativelanguage.googleapis.com/v1beta/models/{$this->geminiOcrModel}:generateContent", [
                'contents' => [['role' => 'user', 'parts' => [
                    ['file_data' => ['mime_type' => 'application/pdf', 'file_uri' => $fileUri]],
                    ['text' => $prompt],
                ]]],
                'generationConfig' => ['temperature' => 0, 'maxOutputTokens' => 16000],
            ]);

        if ($response->failed()) {
            throw new RuntimeException("OCR of page {$page} failed: " . Str::limit($response->body(), 300));
        }

        $text = collect($response->json('candidates.0.content.parts', []))->pluck('text')->filter()->implode('');
        $finish = $response->json('candidates.0.finishReason');
        // Usage per page, to check OCR spend against the budget.
        Log::info('ePaper OCR page', ['page' => $page, 'finish' => $finish, 'usage' => $response->json('usageMetadata')]);

        if (trim($text) === '' && $finish !== 'STOP') {
            // Blocked (e.g. RECITATION) or cut off before any text: try again later, don't save it blank.
            throw new RuntimeException("OCR of page {$page} returned no text ({$finish}).");
        }

        // Models sometimes format anyway: drop code fences, # headings and **bold** markers.
        $text = preg_replace(['/^```\w*\n?|```$/m', '/^#{1,6}\s+/m', '/\*\*(.+?)\*\*/s', '/^\s*[-*]\s+(?=\S)/m'], ['', '', '$1', ''], trim($text));
        $text = trim($text);

        return $text === 'NO_TEXT' ? '' : $text;
    }

    /**
     * Reads a plain-language question for what to search and which filters it implies:
     * "What did the Monitor say about coffee exports in the first half of 2025?" becomes
     * the search "coffee exports" in Daily Monitor, 2025-01-01 to 2025-06-30. With the
     * previous question it also turns a follow-up ("now compare with Kenya") into a
     * question that stands alone. Returns null (never throws) when it can't.
     *
     * @param string[] $outlets The archive's outlet names; only these are accepted.
     * @return array{query: string, outlet: ?string, source_type: ?string, date_from: ?string, date_to: ?string}|null
     */
    public function interpretQuery(string $query, ?string $previous, array $outlets, string $today): ?array
    {
        $systemPrompt = 'You turn a researcher\'s question about a Ugandan news archive into a search. '
            . "Today is {$today}. The archive's sources are: " . implode(', ', $outlets) . '. '
            . 'Return JSON only: {"query": "...", "outlet": null, "source_type": null, "date_from": null, "date_to": null}. '
            . '"query": the subject to search for, keeping names, places and key terms but dropping the source and dates; '
            . 'if a previous question is given and this one depends on it, make the query stand alone. '
            . '"outlet": one source name from the list, exactly as written, only if the question names that source '
            . '(e.g. "the Monitor" means "Daily Monitor"); otherwise null. '
            . '"source_type": "epaper" if they ask about the printed paper or ePaper pages, "article" if web stories, else null. '
            . '"date_from"/"date_to": YYYY-MM-DD only if the question states or clearly implies a period '
            . '("last month", "in 2024", "the first half of 2025"); otherwise null.';
        $userPrompt = ($previous ? "Previous question: \"{$previous}\"\n" : '') . "Question: \"{$query}\"";

        $raw = $this->chatJson($systemPrompt, $userPrompt);
        $data = $raw === null ? null : $this->decodeJson($raw);
        if (!is_array($data) || !is_string($data['query'] ?? null) || trim($data['query']) === '') {
            return null;
        }

        $date = fn ($v) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v) ? $v : null;
        $from = $date($data['date_from'] ?? null);
        $to = $date($data['date_to'] ?? null);
        if ($from && $to && $from > $to) {
            [$from, $to] = [null, null];
        }

        return [
            'query'       => Str::limit(trim($data['query']), 300, ''),
            'outlet'      => in_array($data['outlet'] ?? null, $outlets, true) ? $data['outlet'] : null,
            'source_type' => in_array($data['source_type'] ?? null, ['article', 'epaper'], true) ? $data['source_type'] : null,
            'date_from'   => $from,
            'date_to'     => $to,
        ];
    }

    /**
     * For the portal's Top 5: one plain sentence per story saying what it reports,
     * and which of the given topics it is really about. Returns
     * [index => ['line' => ..., 'topics' => [...]]] for the stories it managed; never throws.
     *
     * @param array<int, array{title: string, text: string}> $stories
     * @param array<string, string> $topics slug => description
     * @return array<int, array{line: string, topics: string[]}>
     */
    public function storyNotes(array $stories, array $topics): array
    {
        if (empty($stories)) {
            return [];
        }

        $context = collect($stories)
            ->map(fn ($s, $i) => "[{$i}] {$s['title']}\n{$s['text']}")
            ->implode("\n\n");
        $topicList = collect($topics)->map(fn ($d, $slug) => "{$slug}: {$d}")->implode("\n");

        $systemPrompt = 'You prepare a news digest read by researchers, lawyers and traders. For each numbered story: '
            . 'write one neutral, factual sentence of at most 22 words saying what it reports, using only facts in the text (when the text covers several stories, describe the one the title names); '
            . 'and list the topic slugs (from the list given) that the story is mainly about, at most two, or none if no topic fits. '
            . 'Respond with JSON only, in the form {"stories": {"0": {"line": "...", "topics": ["slug"]}}}.';

        $raw = $this->chatJson($systemPrompt, "Topics:\n{$topicList}\n\nStories:\n{$context}");
        $notes = $raw === null ? null : ($this->decodeJson($raw)['stories'] ?? null);
        if (!is_array($notes)) {
            return [];
        }

        $out = [];
        foreach ($notes as $i => $note) {
            $line = is_array($note) && is_string($note['line'] ?? null) ? trim($note['line']) : '';
            if (!is_numeric($i) || !isset($stories[(int) $i]) || $line === '') continue;

            $out[(int) $i] = [
                'line'   => $line,
                'topics' => array_values(array_intersect((array) ($note['topics'] ?? []), array_keys($topics))),
            ];
        }

        return $out;
    }

    private function chatJson(string $systemPrompt, string $userPrompt): ?string
    {
        try {
            return match ($this->provider) {
                'ollama' => $this->chatOllama($systemPrompt, $userPrompt, true),
                'gemini' => $this->chatGemini($systemPrompt, $userPrompt, true),
                default  => $this->chatOpenAi($systemPrompt, $userPrompt, true),
            };
        } catch (\Throwable $e) {
            report($e);
            return null;
        }
    }

    private function decodeJson(string $raw): mixed
    {
        // Some models wrap JSON in a ```json fence despite being asked not to.
        return json_decode(preg_replace('/^\s*```(?:json)?|```\s*$/', '', $raw), true);
    }

    // ─── OpenAI ─────────────────────────────────────────────────────────────

    private function embedBatchOpenAi(array $texts): array
    {
        if ($this->openAiKey === '') {
            throw new RuntimeException('OPENAI_API_KEY is not configured.');
        }

        $response = Http::withToken($this->openAiKey)
            ->timeout(60)
            ->post('https://api.openai.com/v1/embeddings', [
                'model' => $this->openAiEmbeddingModel,
                'input' => $texts,
            ]);

        if ($response->failed()) {
            throw new RuntimeException('OpenAI embeddings request failed: ' . $response->body());
        }

        $data = $response->json('data', []);
        usort($data, fn ($a, $b) => $a['index'] <=> $b['index']);

        return array_map(fn ($item) => $item['embedding'], $data);
    }

    private function chatOpenAi(string $systemPrompt, string $userPrompt, bool $json = false): ?string
    {
        $response = Http::withToken($this->openAiKey)
            ->timeout(30)
            ->post('https://api.openai.com/v1/chat/completions', [
                'model' => $this->openAiChatModel,
                'temperature' => 0.2,
                ...($json ? ['response_format' => ['type' => 'json_object']] : []),
                'messages' => [
                    ['role' => 'system', 'content' => $systemPrompt],
                    ['role' => 'user', 'content' => $userPrompt],
                ],
            ]);

        if ($response->failed()) {
            report(new RuntimeException('OpenAI chat completion failed: ' . $response->body()));
            return null;
        }

        return $response->json('choices.0.message.content');
    }

    // ─── Gemini ─────────────────────────────────────────────────────────────

    private function embedBatchGemini(array $texts, bool $isQuery): array
    {
        if ($this->geminiKey === '') {
            throw new RuntimeException('GOOGLE_API_KEY is not configured.');
        }

        $model = "models/{$this->geminiEmbeddingModel}";
        $vectors = [];

        // batchEmbedContents accepts at most 100 texts per call.
        foreach (array_chunk($texts, 100) as $batch) {
            // The free tier allows 100 texts a minute. On a 429, wait the delay Google
            // asks for and retry, so a long ingest crawls through instead of failing.
            // Searches are single texts and rarely hit this; a few retries cap the wait.
            for ($attempt = 1; ; $attempt++) {
                $response = Http::withHeaders(['x-goog-api-key' => $this->geminiKey])
                    ->connectTimeout(5)
                    ->timeout(60)
                    ->post("https://generativelanguage.googleapis.com/v1beta/{$model}:batchEmbedContents", [
                        'requests' => array_map(fn ($text) => [
                            'model' => $model,
                            'content' => ['parts' => [['text' => $text]]],
                            'taskType' => $isQuery ? 'RETRIEVAL_QUERY' : 'RETRIEVAL_DOCUMENT',
                            'outputDimensionality' => $this->geminiDimensions,
                        ], $batch),
                    ]);

                if ($response->status() !== 429 || $attempt >= ($isQuery ? 1 : 5)) {
                    break;
                }

                sleep($this->geminiRetryDelay($response));
            }

            if ($response->failed()) {
                throw new RuntimeException('Gemini embeddings request failed: ' . $response->body());
            }

            foreach ($response->json('embeddings', []) as $embedding) {
                $vectors[] = $this->normalize($embedding['values'] ?? []);
            }
        }

        return $vectors;
    }

    private function chatGemini(string $systemPrompt, string $userPrompt, bool $json = false): ?string
    {
        // Same fail-fast reasoning as Ollama below: a missing summary is fine, a
        // proxy-dropped search is not. Free-tier Flash answers in ~10s.
        // "High demand" 503s usually clear within a second; one quick retry saves the answer.
        $response = Http::retry(2, 800, fn ($e) => $e instanceof \Illuminate\Http\Client\RequestException && $e->response->status() === 503, throw: false)
            ->withHeaders(['x-goog-api-key' => $this->geminiKey])
            ->connectTimeout(5)
            ->timeout(25)
            ->post("https://generativelanguage.googleapis.com/v1beta/models/{$this->geminiChatModel}:generateContent", [
                'systemInstruction' => ['parts' => [['text' => $systemPrompt]]],
                'contents' => [['role' => 'user', 'parts' => [['text' => $userPrompt]]]],
                'generationConfig' => [
                    'temperature' => 0.2,
                    'maxOutputTokens' => $json ? 2000 : 400,
                    ...($json ? ['responseMimeType' => 'application/json'] : []),
                ],
            ]);

        if ($response->failed()) {
            report(new RuntimeException('Gemini chat request failed: ' . $response->body()));
            return null;
        }

        return $response->json('candidates.0.content.parts.0.text');
    }

    /** Seconds to wait before retrying a 429, from Google's RetryInfo ("21.8s"), plus a margin. */
    private function geminiRetryDelay(\Illuminate\Http\Client\Response $response): int
    {
        $delay = collect($response->json('error.details', []))
            ->firstWhere('@type', 'type.googleapis.com/google.rpc.RetryInfo')['retryDelay'] ?? '30s';

        return min(65, (int) ceil((float) $delay) + 2);
    }

    /**
     * Gemini only unit-normalizes full-size vectors; reduced ones (768) must be
     * normalized here so SearchableChunk::similarityTo's dot product stays cosine.
     */
    private function normalize(array $vector): array
    {
        $norm = sqrt(array_sum(array_map(fn ($v) => $v * $v, $vector)));

        return $norm > 0 ? array_map(fn ($v) => $v / $norm, $vector) : $vector;
    }

    // ─── Ollama ─────────────────────────────────────────────────────────────

    private function embedBatchOllama(array $texts): array
    {
        // keep_alive keeps the model resident in memory between requests — without it,
        // Ollama unloads an idle model after ~5 min and the next call pays a slow reload.
        // Short connectTimeout so an offline Ollama host fails fast instead of hanging
        // for the full request timeout — matters when that host is a laptop that may
        // simply not be turned on / tunnelled right now.
        $response = Http::connectTimeout(5)->timeout(30)->post("{$this->ollamaBaseUrl}/api/embed", [
            'model' => $this->ollamaEmbeddingModel,
            'input' => $texts,
            'keep_alive' => '30m',
        ]);

        if ($response->failed()) {
            throw new RuntimeException(
                "Ollama embeddings request failed (is `ollama serve` running, and have you pulled "
                . "\"{$this->ollamaEmbeddingModel}\"?): " . $response->body()
            );
        }

        $embeddings = $response->json('embeddings');
        if (!is_array($embeddings)) {
            throw new RuntimeException('Ollama embeddings response was missing the "embeddings" field.');
        }

        return $embeddings;
    }

    private function chatOllama(string $systemPrompt, string $userPrompt, bool $json = false): ?string
    {
        // Fail fast rather than risk an upstream proxy (nginx/Herd) timing out the
        // connection first — a missing AI summary degrades gracefully; a dropped
        // connection makes the whole search look broken even though it would have
        // succeeded a few seconds later.
        $response = Http::connectTimeout(5)->timeout(25)->post("{$this->ollamaBaseUrl}/api/chat", [
            'model' => $this->ollamaChatModel,
            'stream' => false,
            'keep_alive' => '30m',
            'options' => ['temperature' => 0.2, 'num_predict' => $json ? 500 : 120],
            ...($json ? ['format' => 'json'] : []),
            'messages' => [
                ['role' => 'system', 'content' => $systemPrompt],
                ['role' => 'user', 'content' => $userPrompt],
            ],
        ]);

        if ($response->failed()) {
            report(new RuntimeException('Ollama chat request failed: ' . $response->body()));
            return null;
        }

        return $response->json('message.content');
    }
}
