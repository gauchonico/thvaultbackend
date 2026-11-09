<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\Referral;
use App\Referrals\ReferralSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

class AdminReferralController extends Controller
{
    // GET /api/admin/referrals?days=30 — programme performance, top referrers and the latest sign-ups.
    public function index(Request $request): JsonResponse
    {
        $days = (int) ($request->validate(['days' => 'nullable|in:7,30,90,365'])['days'] ?? 30);
        $from = now()->subDays($days);

        $inPeriod = Referral::where('created_at', '>=', $from);
        $signedUp = (clone $inPeriod)->where('status', '!=', 'rejected')->count();
        $paid = (clone $inPeriod)->whereIn('status', ['rewarded', 'capped'])->count();
        $discounts = Payment::whereNotNull('referral_id')->where('status', 'successful')->where('paid_at', '>=', $from);

        $top = Referral::select('referrer_id',
                DB::raw("SUM(CASE WHEN status <> 'rejected' THEN 1 ELSE 0 END) AS signed_up"),
                DB::raw("SUM(CASE WHEN status IN ('rewarded','capped') THEN 1 ELSE 0 END) AS paid"),
                DB::raw("SUM(CASE WHEN status = 'rejected' THEN 1 ELSE 0 END) AS rejected"),
                DB::raw('COALESCE(SUM(reward_days), 0) AS days_earned'))
            ->where('created_at', '>=', $from)
            ->groupBy('referrer_id')->orderByDesc('paid')->orderByDesc('signed_up')->limit(20)
            ->with('referrer:id,name,email,referral_code')->get()
            ->map(fn ($r) => [
                'name' => $r->referrer?->name, 'email' => $r->referrer?->email, 'code' => $r->referrer?->referral_code,
                'signed_up' => (int) $r->signed_up, 'paid' => (int) $r->paid, 'rejected' => (int) $r->rejected,
                'days_earned' => (int) $r->days_earned,
            ]);

        $recent = Referral::with(['referrer:id,name', 'referred:id,name,email', 'rewardPlan:id,name'])
            ->latest()->limit(50)->get()
            ->map(fn ($r) => [
                'id' => $r->id, 'referrer' => $r->referrer?->name, 'friend' => $r->referred?->name,
                'friend_email' => $r->referred?->email, 'status' => $r->status, 'reject_reason' => $r->reject_reason,
                'joined_at' => $r->created_at->toIso8601String(), 'paid_at' => $r->converted_at?->toIso8601String(),
                'reward' => $r->reward_days ? "{$r->reward_days} days of {$r->rewardPlan?->name}" : null,
            ]);

        return response()->json([
            'days'     => $days,
            'settings' => $this->settings(),
            'totals'   => [
                'signed_up'        => $signedUp,
                'paid'             => $paid,
                'conversion_rate'  => $signedUp ? round($paid / $signedUp * 100, 1) : 0,
                'rejected'         => (clone $inPeriod)->where('status', 'rejected')->count(),
                'capped'           => (clone $inPeriod)->where('status', 'capped')->count(),
                'reward_days'      => (int) (clone $inPeriod)->where('status', 'rewarded')->sum('reward_days'),
                'revenue_ugx'      => (int) (clone $discounts)->sum('amount_ugx'),
                'discount_ugx'     => (int) (clone $discounts)->sum('discount_ugx'),
            ],
            'top_referrers' => $top,
            'recent'        => $recent,
        ]);
    }

    // PUT /api/admin/settings/referrals
    public function updateSettings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'enabled'                 => 'required|boolean',
            'friend_discount_percent' => 'required|integer|min:0|max:100',
            'friend_plan_slugs'       => 'present|array',
            'friend_plan_slugs.*'     => ['string', Rule::exists('plans', 'slug')->where('is_free', 0)],
            'reward_days'             => 'required|integer|min:0|max:365',
            'reward_plan_slug'        => ['nullable', 'string', Rule::exists('plans', 'slug')->where('is_free', 0)],
            'monthly_reward_cap'      => 'required|integer|min:0|max:1000',
        ]);

        ReferralSettings::put($data);
        Log::info('Admin referrals: settings', ['admin_id' => $request->user()->id, 'data' => $data]);

        return response()->json($this->settings());
    }

    private function settings(): array
    {
        return ReferralSettings::all() + ['best_plan_slug' => ReferralSettings::rewardPlan()?->slug];
    }
}
