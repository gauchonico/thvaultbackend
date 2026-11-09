<?php

namespace App\Console\Commands;

use App\Epaper\EpaperProcessor;
use App\Models\EpaperEdition;
use Illuminate\Console\Command;

class IndexEpaper extends Command
{
    /**
     * php artisan epaper:index            editions not read or not indexed yet (and stuck runs); failed PDFs wait for a manual re-read
     * php artisan epaper:index 12         one edition
     * php artisan epaper:index --all      every edition, e.g. after the first deploy
     */
    protected $signature = 'epaper:index {edition? : An edition id}
        {--all : Read every edition again}';

    protected $description = 'Read ePaper PDFs\' text for reader search and the Researcher Portal';

    public function handle(EpaperProcessor $processor, \App\Services\AiClient $ai): int
    {
        $editions = match (true) {
            (bool) $this->argument('edition') => EpaperEdition::whereKey($this->argument('edition'))->get(),
            (bool) $this->option('all') => EpaperEdition::orderByDesc('issue_date')->get(),
            default => EpaperEdition::where(fn ($q) => $q
                ->where('text_status', 'pending')
                // A run that died mid-way (deploy, timeout) is picked up again.
                ->orWhere(fn ($q) => $q->where('text_status', 'processing')->where('updated_at', '<', now()->subMinutes(30)))
                // Read, published, and waiting for (or retrying) the Researcher Portal.
                ->orWhere(fn ($q) => $q->where('text_status', 'done')->where('is_published', true)->whereNull('text_indexed_at'))
            )->orderByDesc('issue_date')->limit(20)->get(),
        };

        if (!$ai->hasApiKey()) {
            // Without embeddings only reading helps; don't retry indexing every ten minutes.
            $editions = $editions->reject(fn ($e) => $e->text_status === 'done' && !$this->argument('edition') && !$this->option('all'));
        }

        foreach ($editions as $edition) {
            $edition->loadMissing('publication');
            $this->line("{$edition->publication->name} {$edition->issue_date->format('Y-m-d')} (#{$edition->id})…");
            $edition->text_status === 'done' && !$this->option('all') && !$this->argument('edition')
                ? $processor->syncIndex($edition)
                : $processor->process($edition);
            $edition->refresh();
            $this->info("  {$edition->text_status}: {$edition->text_pages} pages with text" . ($edition->text_error ? " — {$edition->text_error}" : ''));
        }

        if ($editions->isEmpty()) {
            $this->info('Nothing to read.');
        }

        return self::SUCCESS;
    }
}
