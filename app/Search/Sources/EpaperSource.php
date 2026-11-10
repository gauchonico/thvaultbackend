<?php

namespace App\Search\Sources;

use App\Models\EpaperEdition;
use App\Search\SourceDocument;

/**
 * ePaper pages for the Researcher Portal: one document per printed page, so a
 * result can open the reader on the right page.
 */
class EpaperSource implements ContentSource
{
    // Mastheads, ad pages and section fronts carry a few words at most.
    public const MIN_WORDS = 40;

    /** @param EpaperEdition[] $editions */
    public function __construct(private readonly iterable $editions)
    {
    }

    public static function documentId(int $editionId, int $page): string
    {
        return "epaper:{$editionId}:{$page}";
    }

    public function documents(?int $max = null, ?string $since = null): iterable
    {
        $count = 0;
        foreach ($this->editions as $edition) {
            $edition->loadMissing('publication', 'pages');
            if ($since && $edition->issue_date->format('Y-m-d') < $since) {
                continue;
            }

            foreach ($edition->pages as $page) {
                if ($page->word_count < self::MIN_WORDS) {
                    continue;
                }
                if ($max !== null && $count++ >= $max) {
                    return;
                }

                yield new SourceDocument(
                    id: self::documentId($edition->id, $page->page_number),
                    outlet: $edition->publication->name,
                    title: $this->title($edition, $page->page_number, $page->text),
                    text: str_replace("\n", ' ', $page->text),
                    url: null, // the reader is in the app: the frontend links it from source_ref
                    publishedAt: $edition->issue_date->format('Y-m-d'),
                    sourceType: 'epaper',
                    accessLevel: $edition->access_level === 'free' ? 'public' : 'subscribers',
                    ref: [
                        'edition_id' => $edition->id,
                        'page'       => $page->page_number,
                        'issue_date' => $edition->issue_date->format('Y-m-d'),
                        'publication_slug' => $edition->publication->slug,
                    ],
                    // ocr: read off a scanned page, so a word may be misread.
                    metadata: ['cover' => $edition->cover, 'edition_title' => $edition->title, 'ocr' => $page->source === 'ocr'],
                );
            }
        }
    }

    /** "Daily Monitor, 2 Nov 2026, page 5: <the page's headline>" */
    private function title(EpaperEdition $edition, int $page, string $text): string
    {
        $base = "{$edition->publication->name}, {$edition->issue_date->format('j M Y')}, page {$page}";
        // Skip the running header ("13 DAILY MONITOR | MONDAY, NOVEMBER 2, 2026"), web
        // addresses, bylines and section labels; the first real line is the lead headline.
        $paper = mb_strtolower($edition->publication->name);
        $headline = collect(explode("\n", $text))
            ->map(fn ($line) => trim($line))
            ->first(fn ($line) => str_word_count($line) >= 4 && mb_strlen($line) <= 120
                && !str_contains(mb_strtolower($line), $paper)
                && !preg_match('/www\.|\bBY [A-Z]|\b(19|20)\d\d\b|\|/u', $line)
                && $line !== mb_strtoupper($line));

        return $headline ? "{$base}: " . \Illuminate\Support\Str::limit($headline, 90) : $base;
    }
}
