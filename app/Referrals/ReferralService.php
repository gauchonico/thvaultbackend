<?php

namespace App\Referrals;

use App\Models\Payment;
use App\Models\Plan;
use App\Models\Play;
use App\Models\Referral;
use App\Models\User;
use Illuminate\Support\Str;

class ReferralService
{
    /** The user's share code, made on first use from their name, e.g. "NICK4F7". */
    public function codeFor(User $user): string
    {
        if ($user->referral_code) {
            return $user->referral_code;
        }

        $prefix = Str::of(Str::ascii($user->name))->upper()->replaceMatches('/[^A-Z]/', '')->substr(0, 5)->value() ?: 'VAULT';
        do {
            $code = $prefix . Str::upper(Str::random(3));
        } while (User::where('referral_code', $code)->exists());

        $user->forceFill(['referral_code' => $code])->save();

        return $code;
    }

    public function referrerFor(?string $code): ?User
    {
        return $code ? User::where('referral_code', Str::upper(trim($code)))->first() : null;
    }

    /**
     * Link a new account to whoever referred it. Sign-ups from the referrer's own
     * browser, or from a browser that already brought them a referral, are kept for
     * the record but rejected, so they earn nothing and get no discount.
     */
    public function attach(User $newUser, ?string $code, ?string $deviceId, ?string $ip): ?Referral
    {
        $referrer = $this->referrerFor($code);
        if (!ReferralSettings::enabled() || !$referrer || $referrer->is($newUser)) {
            return null;
        }

        $reason = null;
        if ($deviceId && Play::where('user_id', $referrer->id)->where('device_id', $deviceId)->exists()) {
            $reason = "Signed up on the referrer's own device.";
        } elseif ($deviceId && Referral::where('referrer_id', $referrer->id)->where('device_id', $deviceId)->exists()) {
            $reason = 'This device already brought this referrer a sign-up.';
        }

        return Referral::create([
            'referrer_id'   => $referrer->id,
            'referred_id'   => $newUser->id,
            'code'          => $referrer->referral_code,
            'status'        => $reason ? 'rejected' : 'signed_up',
            'reject_reason' => $reason,
            'device_id'     => $deviceId,
            'ip'            => $ip,
        ]);
    }

    /** The friend's welcome offer, while they haven't paid for a plan yet. */
    public function offerFor(User $user): ?array
    {
        $referral = Referral::with('referrer:id,name')->where('referred_id', $user->id)->where('status', 'signed_up')->first();
        if (!$referral || !ReferralSettings::enabled() || $this->hasPaidForPlan($user)) {
            return null;
        }

        $plans = ReferralSettings::friendPlans();
        if ($plans->isEmpty()) {
            return null;
        }

        return [
            'percent'       => (int) ReferralSettings::all()['friend_discount_percent'],
            'plans'         => $plans->pluck('slug')->all(),
            'plan_names'    => $plans->pluck('name')->all(),
            'referrer_name' => Str::before($referral->referrer->name, ' '),
            'referral_id'   => $referral->id,
        ];
    }

    /** UGX off this plan for this user, and the referral it comes from. */
    public function discountFor(User $user, Plan $plan): array
    {
        $offer = $this->offerFor($user);
        if (!$offer || !in_array($plan->slug, $offer['plans'], true)) {
            return [0, null];
        }

        return [(int) round($plan->price_ugx * $offer['percent'] / 100), $offer['referral_id']];
    }

    /**
     * Called inside the payment transaction once a plan payment succeeds. The friend's
     * first paid plan earns the referrer their free days on the reward plan, up to the
     * monthly cap.
     */
    public function onPlanPaid(Payment $payment): void
    {
        $referral = Referral::where('referred_id', $payment->user_id)->where('status', 'signed_up')->lockForUpdate()->first();
        if (!$referral || !$payment->plan_id || $this->hasPaidForPlan($payment->user, except: $payment)) {
            return;
        }

        $settings = ReferralSettings::all();
        $plan = ReferralSettings::rewardPlan();
        $monthStart = now('Africa/Kampala')->startOfMonth()->utc();
        $earnedThisMonth = Referral::where('referrer_id', $referral->referrer_id)
            ->where('status', 'rewarded')->where('converted_at', '>=', $monthStart)->count();

        $referral->fill(['payment_id' => $payment->id, 'converted_at' => now()]);

        if (!$plan || $earnedThisMonth >= (int) $settings['monthly_reward_cap']) {
            $referral->fill(['status' => 'capped'])->save();
            return;
        }

        $days = (int) $settings['reward_days'];
        $this->grantDays($referral->referrer, $plan, $days);
        $referral->fill(['status' => 'rewarded', 'reward_days' => $days, 'reward_plan_id' => $plan->id])->save();
    }

    /**
     * Free days on the reward plan. Already on it → added to the end. On another paid
     * plan → moved up to the reward plan, keeping the days left. Otherwise from today.
     */
    private function grantDays(User $user, Plan $plan, int $days): void
    {
        $current = $user->activeSubscription()->with('plan')->first();
        $daysLeft = $current?->ends_at?->isFuture() && !$current->plan?->is_free
            ? (int) ceil(now()->diffInDays($current->ends_at)) : 0;

        if ($current && $current->plan_id === $plan->id && $current->ends_at?->isFuture()) {
            $current->update(['ends_at' => $current->ends_at->copy()->addDays($days)]);
            return;
        }

        $user->subscriptions()->where('status', 'active')->update(['status' => 'canceled']);
        $user->subscriptions()->create([
            'plan_id'   => $plan->id,
            'status'    => 'active',
            'starts_at' => now(),
            'ends_at'   => now()->addDays($days + $daysLeft),
        ]);
    }

    private function hasPaidForPlan(User $user, ?Payment $except = null): bool
    {
        return Payment::where('user_id', $user->id)->whereNotNull('plan_id')->where('status', 'successful')
            ->when($except, fn ($q) => $q->whereKeyNot($except->id))->exists();
    }
}
