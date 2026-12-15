<?php

namespace Tests\Feature;

use App\Models\DeviceLogin;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DeviceLoginTest extends TestCase
{
    use RefreshDatabase;

    private function startOnTv(): array
    {
        config(['app.frontend_url' => 'https://superapp.example']);

        return $this->postJson('/api/device-login', ['device_name' => 'Living room TV'])
            ->assertCreated()
            ->json();
    }

    public function test_the_tv_gets_a_short_code_and_a_link_for_the_qr_code(): void
    {
        $start = $this->startOnTv();

        $this->assertMatchesRegularExpression('/^[A-Z0-9]{4}-[A-Z0-9]{4}$/', $start['user_code']);
        $this->assertSame('https://superapp.example/tv', $start['verification_url']);
        $this->assertSame("https://superapp.example/tv?code={$start['user_code']}", $start['verification_url_complete']);
        $this->assertSame(5, $start['interval']);
        // Only a hash of the TV's secret is stored.
        $this->assertDatabaseMissing('device_logins', ['device_code_hash' => $start['device_code']]);
    }

    public function test_the_tv_waits_until_a_phone_approves_then_gets_a_token_once(): void
    {
        $start = $this->startOnTv();
        $poll = fn () => $this->postJson('/api/device-login/poll', ['device_code' => $start['device_code']]);

        $poll()->assertStatus(202)->assertJsonPath('status', 'pending');

        $user = User::factory()->create();
        Sanctum::actingAs($user);
        // People type the code without the dash and in lower case.
        $typed = strtolower(str_replace('-', '', $start['user_code']));
        $this->getJson("/api/device-login/$typed")->assertOk()->assertJsonPath('device_name', 'Living room TV');
        $this->postJson("/api/device-login/$typed/approve")->assertOk();

        $this->app['auth']->forgetGuards();
        $token = $poll()->assertOk()->assertJsonPath('status', 'approved')->assertJsonPath('user.id', $user->id)->json('token');
        $this->withToken($token)->getJson('/api/me')->assertOk()->assertJsonPath('id', $user->id);

        // A second collection is refused, so a leaked code is useless.
        $this->app['auth']->forgetGuards();
        $this->withToken('')->postJson('/api/device-login/poll', ['device_code' => $start['device_code']])
            ->assertStatus(410)->assertJsonPath('status', 'used');
    }

    public function test_signing_in_a_tv_keeps_the_phone_signed_in_and_replaces_the_old_tv(): void
    {
        $user = User::factory()->create();
        $phone = $user->createToken('vod-app');
        $oldTv = $user->createToken('tv');

        $start = $this->startOnTv();
        Sanctum::actingAs($user);
        $this->postJson("/api/device-login/{$start['user_code']}/approve")->assertOk();
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/device-login/poll', ['device_code' => $start['device_code']])->assertOk();

        $this->assertDatabaseHas('personal_access_tokens', ['id' => $phone->accessToken->id]);
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $oldTv->accessToken->id]);
    }

    public function test_expired_and_denied_codes(): void
    {
        $start = $this->startOnTv();
        Sanctum::actingAs(User::factory()->create());
        $this->postJson("/api/device-login/{$start['user_code']}/deny")->assertOk();
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/device-login/poll', ['device_code' => $start['device_code']])->assertStatus(403)->assertJsonPath('status', 'denied');

        $late = $this->startOnTv();
        DeviceLogin::query()->update(['expires_at' => now()->subMinute()]);
        $this->postJson('/api/device-login/poll', ['device_code' => $late['device_code']])->assertStatus(410)->assertJsonPath('status', 'expired');
        Sanctum::actingAs(User::factory()->create());
        $this->postJson("/api/device-login/{$late['user_code']}/approve")->assertNotFound();
    }

    public function test_approving_needs_an_account(): void
    {
        $start = $this->startOnTv();
        $this->postJson("/api/device-login/{$start['user_code']}/approve")->assertUnauthorized();
    }
}
