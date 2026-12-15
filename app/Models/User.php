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
    protected $casts = ['email_verified_at' => 'datetime', 'password' => 'hashed', 'is_admin' => 'boolean', 'research_prefs' => 'array'];

    protected $appends = ['staff_areas'];

    public const STAFF_ROLES = ['editor', 'finance'];

    /**
     * Parts of the staff console each role can open. The API enforces the same split
     * (routes/api.php); this tells the console which tabs to show.
     */
    public const STAFF_AREAS = [
        'editor'  => ['analytics', 'content', 'epaper', 'home', 'ads', 'apps'],
        'finance' => ['analytics', 'revenue', 'partners', 'subscriptions', 'plans', 'referrals'],
    ];

    /** Admins pass every check; other staff only their own role's. */
    public function hasStaffRole(string ...$roles): bool
    {
        return $this->is_admin || ($this->staff_role !== null && in_array($this->staff_role, $roles, true));
    }

    public function isStaff(): bool
    {
        return $this->is_admin || $this->staff_role !== null;
    }

    /** Editors check unpublished and paid content before it goes out; admins see everything. */
    public function seesAllContent(): bool
    {
        return $this->hasStaffRole('editor');
    }

    public function getStaffAreasAttribute(): array
    {
        if ($this->is_admin) {
            return array_values(array_unique(array_merge(['users'], ...array_values(self::STAFF_AREAS))));
        }

        return self::STAFF_AREAS[$this->staff_role] ?? [];
    }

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