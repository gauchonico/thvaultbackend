<?php

namespace App\Epaper;

use App\Models\EpaperEdition;
use App\Models\EpaperPage;
use App\Search\Sources\EpaperSource;
use App\Services\AiClient;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Reads scanned editions: PDFs whose pages are pictures of print with no text layer.
 * Each page takes several seconds, so the scheduled epaper:index reads a batch per
 * run and saves every page as it goes; a cut-short run loses nothing.
 */
class EpaperOcr
{
    // An edition is "scanned" when most pages have no text layer. A born-digital paper
    // with a few full-page adverts isn't, and isn't worth OCR.
    private const SCANNED_SHARE = 0.5;
    // Gemini reads PDFs up to 50 MB.
    private const MAX_BYTES = 50 * 1024 * 1024;
    private const MAX_ATTEMPTS = 3;

    public function __construct(private readonly AiClient $ai)
    {
    }

    /** @param array<int, string> $pages page number => text from the PDF's text layer */
    public function isScanned(array $pages): bool
    {
        if (!$pages) return false;
        $bare = collect($pages)->filter(fn ($text) => str_word_count($text) < EpaperSource::MIN_WORDS)->count();

        return $bare / count($pages) > self::SCANNED_SHARE;
    }

    public function available(): bool
    {
        return $this->ai->canOcr();
    }

    /** Pages still to read: no usable text layer and not read by OCR yet. */
    public function pendingPages(EpaperEdition $edition): array
    {
        $done = $edition->pages()
            ->where(fn ($q) => $q->where('source', 'ocr')->orWhere('word_count', '>=', EpaperSource::MIN_WORDS))
            ->pluck('page_number')
            ->all();

        return array_values(array_diff(range(1, max(1, $edition->page_count)), $done));
    }

    /**
     * Reads pages until they're all done or the time is up. Returns true once the
     * whole edition has been read (and marks it searchable).
     */
    public function run(EpaperEdition $edition, int $seconds = 420): bool
    {
        @set_time_limit(0);
        $deadline = microtime(true) + $seconds;
        $pending = $this->pendingPages($edition);

        if ($pending) {
            if ($edition->file_size > self::MAX_BYTES) {
                $edition->update(['text_status' => 'failed', 'text_error' => 'Too large for OCR (over 50 MB). Export the scan at a lower resolution and upload it again.']);
                return true;
            }

            try {
                $fileUri = $this->fileUri($edition);
            } catch (Throwable $e) {
                report($e);
                $edition->update(['text_error' => 'The scanned PDF could not be sent for OCR. It will be retried.']);
                return false;
            }

            foreach ($pending as $page) {
                if (microtime(true) > $deadline) {
                    return false;
                }

                try {
                    $text = $this->ai->ocrPage($fileUri, $page, $edition->page_count);
                } catch (Throwable $e) {
                    Log::warning("ePaper OCR: edition {$edition->id} page {$page} failed", ['message' => $e->getMessage()]);
                    $failures = Cache::increment($key = "epaper-ocr-failures:{$edition->id}:{$page}");
                    Cache::put($key, $failures, now()->addDay());
                    if ($failures < self::MAX_ATTEMPTS) {
                        $edition->update(['text_error' => "Page {$page} couldn't be read just now. It will be retried."]);
                        return false;
                    }
                    // Give up on this page so one bad page can't hold up the edition.
                    $text = '';
                }

                $text = trim(mb_scrub($text, 'UTF-8'));
                EpaperPage::updateOrCreate(
                    ['epaper_edition_id' => $edition->id, 'page_number' => $page],
                    ['text' => $text, 'word_count' => str_word_count($text), 'source' => 'ocr'],
                );
                $edition->increment('ocr_pages_done');
                $edition->update(['text_error' => null]);
            }
        }

        $withText = $edition->pages()->where('word_count', '>=', EpaperSource::MIN_WORDS)->count();
        $edition->update([
            'text_status'     => $withText > 0 ? 'done' : 'no_text',
            'text_pages'      => $withText,
            'text_error'      => $withText > 0 ? null : 'OCR found no readable text on these pages.',
            'text_indexed_at' => null,
            'ocr_file_uri'    => null,
            'ocr_file_expires_at' => null,
        ]);

        return true;
    }

    /** The PDF in Gemini's file store, uploaded again if missing or about to expire. */
    private function fileUri(EpaperEdition $edition): string
    {
        if ($edition->ocr_file_uri && $edition->ocr_file_expires_at?->isAfter(now()->addHours(2))) {
            return $edition->ocr_file_uri;
        }

        $file = $this->ai->uploadPdf(
            Storage::disk(EpaperEdition::disk())->get($edition->file_path),
            "epaper-{$edition->id}.pdf",
        );
        $edition->update(['ocr_file_uri' => $file['uri'], 'ocr_file_expires_at' => Carbon::parse($file['expires_at'])]);

        return $file['uri'];
    }
}
