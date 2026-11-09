<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;  // ← must be here


class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;  // ← must be here

    protected $fillable = [
        'name',
        'email',
        'password',
        'email_verified_at',
        'is_admin',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'referral_code',
    ];
    protected $casts = ['email_verified_at' => 'datetime', 'password' => 'hashed', 'is_admin' => 'boolean'];

    public function referrals()
    {
        return $this->hasMany(Referral::class, 'referrer_id');
    }

    public function followedPartners()
    {
        return $this->belongsToMany(Partner::class, 'partner_follows')->withTimestamps();
    }

    public function subscriptions()
    {
        return $this->hasMany(Subscription::class);
    }

    // Most recent subscription still marked active — null if the user has never picked a plan.
    // With payments on, each payment buys a fixed period, so a lapsed ends_at no longer
    // counts. Without payments, plans never lapse (unchanged behaviour).
    public function activeSubscription()
    {
        return $this->hasOne(Subscription::class)
            ->where('status', 'active')
            ->when(\App\Payments\PaymentService::enabled(), fn ($q) => $q->where(
                fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now())
            ))
            ->latestOfMany();
    }

    public function hasActivePlan(): bool
    {
        return $this->activeSubscription()->exists();
    }

    /** On a paid plan (Freemium doesn't count) that hasn't lapsed. */
    public function isPaidSubscriber(): bool
    {
        $subscription = $this->activeSubscription()->with('plan')->first();

        return (bool) ($subscription && $subscription->plan && !$subscription->plan->is_free);
    }

}