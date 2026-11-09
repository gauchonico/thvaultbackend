<?php

namespace App\Jobs;

use App\Epaper\EpaperProcessor;
use App\Models\EpaperEdition;
use Illuminate\Foundation\Bus\Dispatchable;

/** Reads a new or replaced PDF. Dispatched after the upload's response, so the admin isn't kept waiting. */
class ProcessEpaperEdition
{
    use Dispatchable;

    public function __construct(private readonly int $editionId, private readonly bool $reextract = true)
    {
    }

    public function handle(EpaperProcessor $processor): void
    {
        $edition = EpaperEdition::find($this->editionId);
        if (!$edition) {
            return;
        }

        $this->reextract ? $processor->process($edition) : $processor->syncIndex($edition);
    }
}
