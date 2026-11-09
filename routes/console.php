<?php

use App\Search\SourceRegistry;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Researcher Portal: every morning, re-check each enabled outlet's newest stories
// (config/researcher.php). Unchanged stories cost nothing; new ones are embedded.
foreach (app(SourceRegistry::class)->enabled() as $source) {
    Schedule::command('ingest:source', [$source, '--max-posts=' . config('researcher.daily_max')])
        ->dailyAt('05:00')
        ->timezone('Africa/Kampala')
        ->withoutOverlapping()
        ->name("ingest-source:{$source}");
}

// ePaper: read any edition whose text hasn't been read yet (normally done straight
// after upload; this catches uploads whose run was cut short) and retry failures.
Schedule::command('epaper:index')->everyTenMinutes()->withoutOverlapping()->name('epaper-index');

// Researcher Portal Top 5: refresh each topic's stories as news comes in. AI one-liners
// are remembered per story, so only new stories cost anything.
Schedule::command('research:digest')->hourlyAt(20)->withoutOverlapping()->name('research-digest');
