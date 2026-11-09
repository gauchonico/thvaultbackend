<?php

// Defaults for the referral programme. Admins change these in Admin → Referrals,
// which stores them in the settings table; these apply until then.
return [
    'enabled' => true,

    // The friend: this much off their first month of one of these plans.
    'friend_discount_percent' => 50,
    // Student and Researcher (their slugs predate the plans being renamed).
    'friend_plan_slugs' => ['mobile', 'basic'],

    // The referrer: free days on this plan once the friend's first payment succeeds.
    // null = the best plan, i.e. the most expensive active paid plan.
    'reward_days' => 30,
    'reward_plan_slug' => null,

    // Most rewards one referrer can earn per calendar month (Kampala time).
    'monthly_reward_cap' => 10,
];
