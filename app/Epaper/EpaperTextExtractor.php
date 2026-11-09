<?php

namespace App\Epaper;

use Smalot\PdfParser\Config;
use Smalot\PdfParser\Parser;

/**
 * Reads the words on each page from a PDF's text layer. Pages that are only a
 * picture (a scanned page, a full-page advert) come back empty: there's no
 * OCR here.
 */
class EpaperTextExtractor
{
    /** @return array<int, string> Page number (from 1) => plain text. */
    public function extract(string $pdfContents): array
    {
        $config = new Config();
        $config->setRetainImageContent(false); // images are most of a newspaper's bytes
        $config->setDecodeMemoryLimit(64 * 1024 * 1024);

        $pages = (new Parser([], $config))->parseContent($pdfContents)->getPages();

        $text = [];
        foreach ($pages as $i => $page) {
            try {
                $text[$i + 1] = $this->clean($page->getText());
            } catch (\Throwable) {
                $text[$i + 1] = ''; // one unreadable page shouldn't lose the rest
            }
        }

        return $text;
    }

    public function clean(string $text): string
    {
        $text = str_replace(["\u{00AD}", "\u{FB01}", "\u{FB02}", "\u{FB00}", "\u{FB03}", "\u{FB04}"], ['', 'fi', 'fl', 'ff', 'ffi', 'ffl'], $text);
        // Words split at the end of a printed column line: "govern-\nment" → "government".
        $text = preg_replace('/(\p{Ll})-\s*\n\s*(\p{Ll})/u', '$1$2', $text) ?? $text;
        $text = preg_replace('/[^\S\n]+/u', ' ', $text) ?? $text;

        return trim(preg_replace('/\s*\n\s*/u', "\n", $text) ?? $text);
    }
}
