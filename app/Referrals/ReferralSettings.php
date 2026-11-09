<?php

namespace App\Referrals;

use App\Models\Plan;
use App\Models\Setting;

/** The programme's rules: config/referrals.php defaults, overridden by Admin → Referrals. */
class ReferralSettings
{
    public static function all(): array
    {
        return array_merge(config('referrals'), (array) Setting::get('referrals', []));
    }

    public static function put(array $values): void
    {
        Setting::put('referrals', array_merge(static::all(), $values));
    }

    public static function enabled(): bool
    {
        return (bool) static::all()['enabled'];
    }

    /** Plans the friend's discount applies to, in the order customers see them. */
    public static function friendPlans()
    {
        return Plan::whereIn('slug', static::all()['friend_plan_slugs'])
            ->where('is_active', true)->where('is_free', false)->orderBy('sort_order')->get();
    }

    /** The plan the referrer's free days are on; the most expensive one unless an admin picked another. */
    public static function rewardPlan(): ?Plan
    {
        $slug = static::all()['reward_plan_slug'];
        $paid = Plan::where('is_active', true)->where('is_free', false);

        return ($slug ? (clone $paid)->where('slug', $slug)->first() : null)
            ?? $paid->orderByDesc('price_ugx')->first();
    }
}
