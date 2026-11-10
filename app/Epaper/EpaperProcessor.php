<?php

namespace App\Epaper;

use App\Models\EpaperEdition;
use App\Models\EpaperPage;
use App\Models\SearchableChunk;
use App\Search\SearchIndexer;
use App\Search\Sources\EpaperSource;
use App\Services\AiClient;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/** Reads an edition's words and keeps the Researcher Portal index in step with it. */
class EpaperProcessor
{
    public function __construct(
        private readonly EpaperTextExtractor $extractor,
        private readonly SearchIndexer $indexer,
        private readonly AiClient $ai,
        private readonly EpaperOcr $ocr,
    ) {
    }

    /**
     * Read the PDF's words (again), then index them. Reading takes seconds; indexing a
     * full paper takes minutes of embedding calls, so a web request passes
     * $indexNow = false and leaves that part to the scheduled `epaper:index`.
     */
    public function process(EpaperEdition $edition, bool $indexNow = true): void
    {
        @set_time_limit(0);
        @ini_set('memory_limit', '1024M');
        $edition->update(['text_status' => 'processing', 'text_error' => null]);

        try {
            $pages = $this->extractor->extract(Storage::disk(EpaperEdition::disk())->get($edition->file_path));
        } catch (Throwable $e) {
            report($e);
            $edition->update(['text_status' => 'failed', 'text_error' => 'The PDF could not be read: ' . \Illuminate\Support\Str::limit($e->getMessage(), 180)]);
            return;
        }

        $edition->pages()->delete();
        foreach ($pages as $number => $text) {
            if ($text !== '') {
                EpaperPage::create([
                    'epaper_edition_id' => $edition->id,
                    'page_number'       => $number,
                    'text'              => $text,
                    'word_count'        => str_word_count($text),
                ]);
            }
        }
        if ($pages && $edition->page_count !== count($pages)) {
            $edition->update(['page_count' => count($pages)]);
        }

        // A scanned paper: its pages are read by OCR in the background (epaper:index).
        if ($this->ocr->isScanned($pages)) {
            if (!$this->ocr->available()) {
                $edition->update(['text_status' => 'no_text', 'text_pages' => 0,
                    'text_error' => 'These pages are scanned images. Reading them (OCR) needs the Gemini AI provider.']);
                $this->syncIndex($edition->fresh(), $indexNow);
                return;
            }

            $edition->update([
                'text_status' => 'ocr', 'text_pages' => 0, 'text_error' => null, 'text_indexed_at' => null,
                'ocr_pages_total' => count($this->ocr->pendingPages($edition->fresh())), 'ocr_pages_done' => 0,
            ]);
            $this->removeFromIndex($edition->id);
            return;
        }

        $withText = $edition->pages()->where('word_count', '>=', EpaperSource::MIN_WORDS)->count();
        $edition->update([
            'text_status' => $withText > 0 ? 'done' : 'no_text',
            'text_pages'  => $withText,
            'text_error'  => $withText > 0 ? null : 'No readable text: the pages look like scanned images.',
        ]);

        $this->syncIndex($edition->fresh(), $indexNow);
    }

    /**
     * Published editions with text are in the Researcher Portal; anything else is
     * taken out. Re-running is cheap: unchanged pages keep their embeddings.
     */
    public function syncIndex(EpaperEdition $edition, bool $indexNow = true): void
    {
        if (!$edition->is_published || !$edition->isSearchable()) {
            $this->removeFromIndex($edition->id);
            $edition->update(['text_indexed_at' => null]);
            return;
        }
        if (!$indexNow) {
            $edition->update(['text_indexed_at' => null]); // the scheduled epaper:index picks it up
            return;
        }
        if (!$this->ai->hasApiKey()) {
            return; // the reader's search still works; the portal catches up once embeddings are set up
        }

        try {
            $kept = [];
            foreach ((new EpaperSource([$edition]))->documents() as $document) {
                $this->indexer->index($document);
                $kept[] = $document->id;
            }
            $this->chunks($edition->id)->whereNotIn('document_id', $kept ?: [''])->delete();
            $edition->update(['text_indexed_at' => now()]);
        } catch (Throwable $e) {
            Log::warning("ePaper index: edition {$edition->id} failed", ['message' => $e->getMessage()]);
            $edition->update(['text_error' => 'Saved for reader search, but adding it to the Researcher Portal failed. It will be retried.']);
        }
    }

    public function removeFromIndex(int $editionId): void
    {
        $this->chunks($editionId)->delete();
    }

    private function chunks(int $editionId)
    {
        return SearchableChunk::where('source_type', 'epaper')->where('document_id', 'like', "epaper:{$editionId}:%");
    }
}
