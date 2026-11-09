<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Referrals\ReferralService;
use App\Referrals\ReferralSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class ReferralController extends Controller
{
    public function __construct(private readonly ReferralService $referrals)
    {
    }

    // GET /api/referrals/{code} — the invite landing: who invited you and what you get.
    public function lookup(string $code): JsonResponse
    {
        $referrer = $this->referrals->referrerFor($code);
        abort_unless($referrer && ReferralSettings::enabled(), 404, "That invite link isn't valid.");

        return response()->json(['code' => $referrer->referral_code, 'referrer_name' => Str::before($referrer->name, ' ')] + $this->terms());
    }

    // GET /api/referrals/me — Refer & earn: your link, what you've earned, and your own welcome offer.
    public function me(Request $request): JsonResponse
    {
        $user = $request->user();
        $list = $user->referrals()->with('referred:id,name')->latest()->limit(50)->get();

        return response()->json([
            'enabled' => ReferralSettings::enabled(),
            'code'    => $this->referrals->codeFor($user),
            'stats'   => [
                'signed_up'   => $user->referrals()->where('status', '!=', 'rejected')->count(),
                'paid'        => $user->referrals()->whereIn('status', ['rewarded', 'capped'])->count(),
                'rewarded'    => $user->referrals()->where('status', 'rewarded')->count(),
                'days_earned' => (int) $user->referrals()->where('status', 'rewarded')->sum('reward_days'),
            ],
            // First name and initial only: friends shouldn't see each other's full details.
            'referrals' => $list->map(fn ($r) => [
                'name'       => $this->shortName($r->referred?->name),
                'status'     => $r->status,
                'joined_at'  => $r->created_at->toIso8601String(),
                'paid_at'    => $r->converted_at?->toIso8601String(),
                'reward_days'=> $r->reward_days,
            ]),
            'offer' => $this->publicOffer($this->referrals->offerFor($user)),
        ] + $this->terms());
    }

    private function terms(): array
    {
        $settings = ReferralSettings::all();
        $plans = ReferralSettings::friendPlans();
        $reward = ReferralSettings::rewardPlan();

        return [
            'friend_discount_percent' => (int) $settings['friend_discount_percent'],
            'friend_plans'            => $plans->map(fn ($p) => ['slug' => $p->slug, 'name' => $p->name, 'price_ugx' => $p->price_ugx])->values(),
            'reward_days'             => (int) $settings['reward_days'],
            'reward_plan'             => $reward ? ['slug' => $reward->slug, 'name' => $reward->name] : null,
        ];
    }

    private function publicOffer(?array $offer): ?array
    {
        return $offer ? collect($offer)->except('referral_id')->all() : null;
    }

    private function shortName(?string $name): string
    {
        if (!$name) {
            return 'Someone';
        }
        $parts = preg_split('/\s+/', trim($name));

        return count($parts) > 1 ? $parts[0] . ' ' . Str::upper(mb_substr(end($parts), 0, 1)) . '.' : $parts[0];
    }
}
