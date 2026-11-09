<?php

namespace App\Console\Commands;

use App\Research\ResearchDigest;
use Illuminate\Console\Command;

class BuildResearchDigest extends Command
{
    protected $signature = 'research:digest {--period= : daily or weekly (default: both)}';

    protected $description = 'Find each Researcher Portal topic\'s top stories for the daily and weekly Top 5';

    public function handle(ResearchDigest $digest, \App\Services\AiClient $ai): int
    {
        if (!$ai->hasApiKey()) {
            $this->warn('No embeddings provider is set up, so there is nothing to search.');
            return self::SUCCESS;
        }

        $periods = $this->option('period') ? [$this->option('period')] : array_keys(ResearchDigest::PERIODS);
        foreach ($periods as $period) {
            $built = $digest->build($period);
            $this->info(sprintf('%s: %d stories from %s', $period, count($built['stories']), $built['from']));
        }

        return self::SUCCESS;
    }
}
