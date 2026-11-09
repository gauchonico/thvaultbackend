<?php

namespace App\Research;

use App\Models\EpaperEdition;
use App\Models\Publication;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * When each paper's next edition is likely to land. Release times aren't fixed,
 * so this learns them from when recent editions were uploaded: how often the paper
 * comes out, and the time window most uploads fall in. With too little history, or
 * uploads all over the day, it gives the expected day without a time.
 */
class EditionSchedule
{
    private const HISTORY = 14;
    private const MIN_SAMPLES = 3;
    // Wider than this and a "usually between" window means nothing.
    private const MAX_WINDOW_MINUTES = 6 * 60;

    public function all(): Collection
    {
        $tz = config('app.display_timezone', 'Africa/Kampala');
        $today = Carbon::now($tz)->startOfDay();

        return Publication::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->with('latestEdition')
            ->get()
            ->filter(fn (Publication $p) => $p->latestEdition)
            ->map(function (Publication $p) use ($tz, $today) {
                $recent = EpaperEdition::query()
                    ->where('publication_id', $p->id)
                    ->where('is_published', true)
                    ->orderByDesc('issue_date')
                    ->limit(self::HISTORY)
                    ->get(['id', 'issue_date', 'created_at']);

                $latest = $p->latestEdition;
                $latestDate = Carbon::parse($latest->issue_date->toDateString(), $tz);
                $outToday = $latestDate->greaterThanOrEqualTo($today);

                $every = $this->cadenceDays($recent);
                $next = $latestDate->copy()->addDays($every);
                if ($next->lessThan($today)) {
                    // Overdue: it's expected today (or, if today's window has passed, it's late).
                    $next = $today->copy();
                }

                return [
                    'publication' => [
                        'name'   => $p->name,
                        'slug'   => $p->slug,
                        'accent' => $p->accent_color,
                        'logo'   => $p->logo,
                    ],
                    'latest' => [
                        'id'         => $latest->id,
                        'issue_date' => $latest->issue_date->toDateString(),
                        'title'      => $latest->title,
                        'cover'      => $latest->cover,
                        'page_count' => $latest->page_count,
                    ],
                    'out_today'     => $outToday,
                    'every_days'    => $every,
                    'next_date'     => $next->toDateString(),
                    'window'        => $this->window($recent, $tz),
                ];
            })
            ->values();
    }

    /** Usual gap between issues: 1 for a daily, 7 for a weekly. */
    private function cadenceDays(Collection $recent): int
    {
        $dates = $recent->pluck('issue_date')->map(fn ($d) => $d->toDateString())->unique()->values();
        if ($dates->count() < 2) {
            return 1;
        }

        $gaps = $dates->sliding(2)
            ->map(fn ($pair) => Carbon::parse($pair->last())->diffInDays(Carbon::parse($pair->first())))
            ->filter(fn ($gap) => $gap > 0)
            ->sort()
            ->values();

        return $gaps->isEmpty() ? 1 : (int) max(1, round($gaps[intdiv($gaps->count(), 2)]));
    }

    /** {"from": "05:00", "to": "07:30"} covering the middle of past upload times, or null. */
    private function window(Collection $recent, string $tz): ?array
    {
        // Only uploads made on (or the evening before) the issue date say when a paper "comes out";
        // back-filled archives say nothing.
        $minutes = $recent
            ->filter(function ($e) use ($tz) {
                $uploaded = $e->created_at->copy()->setTimezone($tz);
                $hoursBefore = Carbon::parse($e->issue_date->toDateString(), $tz)->diffInHours($uploaded, false);
                return $hoursBefore > -8 && $hoursBefore < 24;
            })
            ->map(function ($e) use ($tz) {
                $t = $e->created_at->copy()->setTimezone($tz);
                $m = $t->hour * 60 + $t->minute;
                // Late-evening uploads for tomorrow's paper sort before the morning ones.
                return $m >= 18 * 60 ? $m - 24 * 60 : $m;
            })
            ->sort()
            ->values();

        if ($minutes->count() < self::MIN_SAMPLES) {
            return null;
        }

        $last = $minutes->count() - 1;
        $from = (int) (floor($minutes[(int) floor(0.2 * $last)] / 15) * 15);
        $to = (int) (ceil($minutes[(int) ceil(0.8 * $last)] / 15) * 15);
        if ($to - $from > self::MAX_WINDOW_MINUTES) {
            return null;
        }
        if ($to === $from) {
            $to += 30;
        }

        $clock = fn (int $m) => sprintf('%02d:%02d', intdiv(($m + 1440) % 1440, 60), ($m + 1440) % 60);

        return ['from' => $clock($from), 'to' => $clock($to)];
    }
}
