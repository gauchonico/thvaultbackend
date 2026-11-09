<?php

namespace Tests\Feature;

use App\Models\Payment;
use App\Models\Plan;
use App\Models\Play;
use App\Models\Referral;
use App\Models\Subscription;
use App\Models\User;
use App\Referrals\ReferralSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ReferralTest extends TestCase
{
    use RefreshDatabase;

    private Plan $student;
    private Plan $researcher;
    private Plan $standard;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'payments.driver' => 'fake',
            'payments.fake.confirm_after_seconds' => 0,
            'referrals.friend_plan_slugs' => ['student', 'researcher'],
        ]);

        $plan = fn ($name, $price, $order) => Plan::forceCreate([
            'name' => $name, 'slug' => Str::slug($name), 'price_ugx' => $price, 'is_free' => false,
            'resolution' => 'HD', 'max_screens' => 1, 'sort_order' => $order, 'is_active' => true,
        ]);
        Plan::forceCreate(['name' => 'Freemium', 'slug' => 'freemium', 'price_ugx' => 0, 'is_free' => true, 'resolution' => 'SD', 'max_screens' => 1, 'is_active' => true]);
        $this->student = $plan('Student', 9900, 1);
        $this->researcher = $plan('Researcher', 14900, 2);
        $this->standard = $plan('Standard', 24900, 3);
    }

    private function signUp(string $code, string $device = 'friend-device', string $email = 'friend@example.com'): User
    {
        $this->postJson('/api/register', [
            'name' => 'Friend Person', 'email' => $email, 'password' => 'password123',
            'password_confirmation' => 'password123', 'referral_code' => strtolower($code), 'device_id' => $device,
        ])->assertCreated();

        return User::where('email', $email)->first();
    }

    private function pay(User $user, Plan $plan): Payment
    {
        $reference = $this->actingAs($user)->postJson('/api/payments', [
            'plan_slug' => $plan->slug, 'method' => 'mobile_money', 'phone' => '0772123456',
        ])->assertCreated()->json('reference');
        $this->actingAs($user)->getJson("/api/payments/{$reference}")->assertOk()->assertJsonPath('status', 'successful');

        return Payment::where('reference', $reference)->first();
    }

    private function referrer(): array
    {
        $referrer = User::factory()->create(['name' => 'Nicholas Lukyamuzi']);
        $code = $this->actingAs($referrer)->getJson('/api/me/referrals')->assertOk()->json('code');

        return [$referrer, $code];
    }

    public function test_friend_gets_half_price_and_referrer_gets_30_days_on_the_best_plan(): void
    {
        [$referrer, $code] = $this->referrer();
        $this->assertStringStartsWith('NICHO', $code);

        $this->getJson("/api/referrals/{$code}")->assertOk()
            ->assertJsonPath('referrer_name', 'Nicholas')
            ->assertJsonPath('friend_discount_percent', 50)
            ->assertJsonPath('reward_plan.slug', 'standard');

        $friend = $this->signUp($code);
        $this->actingAs($friend)->getJson('/api/me/referrals')
            ->assertJsonPath('offer.percent', 50)
            ->assertJsonPath('offer.plans', ['student', 'researcher'])
            ->assertJsonMissingPath('offer.referral_id');

        $payment = $this->pay($friend, $this->researcher);
        $this->assertSame(7450, $payment->amount_ugx);
        $this->assertSame(7450, $payment->discount_ugx);

        $reward = $referrer->activeSubscription()->first();
        $this->assertSame($this->standard->id, $reward->plan_id);
        $this->assertEqualsWithDelta(30, now()->diffInDays($reward->ends_at), 0.01);

        $this->actingAs($referrer)->getJson('/api/me/referrals')
            ->assertJsonPath('stats.paid', 1)->assertJsonPath('stats.days_earned', 30)
            ->assertJsonPath('referrals.0.name', 'Friend P.')
            ->assertJsonPath('referrals.0.status', 'rewarded');

        // The offer is spent: the next month is full price and earns nothing more.
        $this->actingAs($friend)->getJson('/api/me/referrals')->assertJsonPath('offer', null);
        $this->assertSame(14900, $this->pay($friend, $this->researcher)->amount_ugx);
        $this->assertSame(1, Referral::where('status', 'rewarded')->count());
    }

    public function test_the_discount_only_applies_to_the_chosen_plans(): void
    {
        [, $code] = $this->referrer();
        $friend = $this->signUp($code);

        $this->assertSame(24900, $this->pay($friend, $this->standard)->amount_ugx);
    }

    public function test_a_paying_referrer_is_moved_up_and_keeps_their_days(): void
    {
        [$referrer, $code] = $this->referrer();
        Subscription::create(['user_id' => $referrer->id, 'plan_id' => $this->student->id, 'status' => 'active', 'starts_at' => now(), 'ends_at' => now()->addDays(10)]);

        $this->pay($this->signUp($code), $this->student);

        $current = $referrer->activeSubscription()->first();
        $this->assertSame($this->standard->id, $current->plan_id);
        $this->assertEqualsWithDelta(40, now()->diffInDays($current->ends_at), 0.01);
    }

    public function test_a_referrer_already_on_the_best_plan_gets_days_added(): void
    {
        [$referrer, $code] = $this->referrer();
        $sub = Subscription::create(['user_id' => $referrer->id, 'plan_id' => $this->standard->id, 'status' => 'active', 'starts_at' => now(), 'ends_at' => now()->addDays(5)]);

        $this->pay($this->signUp($code), $this->student);

        $this->assertEqualsWithDelta(35, now()->diffInDays($sub->fresh()->ends_at), 0.01);
    }

    public function test_sign_ups_from_the_referrers_device_or_a_reused_device_earn_nothing(): void
    {
        [$referrer, $code] = $this->referrer();
        Play::forceCreate(['session_id' => Str::uuid(), 'user_id' => $referrer->id, 'device_id' => 'my-phone', 'content_type' => 'channel', 'content_id' => 1, 'seconds' => 60, 'started_at' => now(), 'last_seen_at' => now()]);

        $self = $this->signUp($code, 'my-phone', 'alt@example.com');
        $this->signUp($code, 'shared', 'one@example.com');
        $this->signUp($code, 'shared', 'two@example.com');

        $this->assertSame('rejected', Referral::where('referred_id', $self->id)->value('status'));
        $this->assertSame(1, Referral::where('status', 'signed_up')->count());
        $this->assertSame(9900, $this->pay($self, $this->student)->amount_ugx);
        $this->assertNull($referrer->activeSubscription()->first());
    }

    public function test_rewards_stop_at_the_monthly_cap(): void
    {
        ReferralSettings::put(['monthly_reward_cap' => 1]);
        [$referrer, $code] = $this->referrer();

        $this->pay($this->signUp($code, 'a', 'a@example.com'), $this->student);
        $this->pay($this->signUp($code, 'b', 'b@example.com'), $this->student);

        $this->assertSame(['capped', 'rewarded'], Referral::orderBy('status')->pluck('status')->all());
        $this->assertEqualsWithDelta(30, now()->diffInDays($referrer->activeSubscription()->first()->ends_at), 0.01);
    }

    public function test_admins_change_the_rewards_and_see_the_programme(): void
    {
        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->save();

        $this->actingAs($admin)->putJson('/api/admin/settings/referrals', [
            'enabled' => true, 'friend_discount_percent' => 30, 'friend_plan_slugs' => ['student'],
            'reward_days' => 14, 'reward_plan_slug' => 'researcher', 'monthly_reward_cap' => 5,
        ])->assertOk()->assertJsonPath('friend_discount_percent', 30);

        [$referrer, $code] = $this->referrer();
        $payment = $this->pay($this->signUp($code), $this->student);
        $this->assertSame(6930, $payment->amount_ugx);
        $this->assertSame($this->researcher->id, $referrer->activeSubscription()->first()->plan_id);

        $this->actingAs($admin)->getJson('/api/admin/referrals')->assertOk()
            ->assertJsonPath('totals.signed_up', 1)
            ->assertJsonPath('totals.paid', 1)
            ->assertJsonPath('totals.discount_ugx', 2970)
            ->assertJsonPath('top_referrers.0.days_earned', 14)
            ->assertJsonPath('recent.0.reward', '14 days of Researcher');

        $this->actingAs($admin)->putJson('/api/admin/settings/referrals', [
            'enabled' => false, 'friend_discount_percent' => 30, 'friend_plan_slugs' => [],
            'reward_days' => 14, 'reward_plan_slug' => null, 'monthly_reward_cap' => 5,
        ])->assertOk();
        $this->getJson("/api/referrals/{$code}")->assertNotFound();

        $this->actingAs($referrer)->putJson('/api/admin/settings/referrals', [])->assertForbidden();
    }
}
