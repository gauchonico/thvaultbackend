<?php

namespace Tests\Feature;

use App\Models\EpaperEdition;
use App\Models\Publication;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StaffRolesTest extends TestCase
{
    use RefreshDatabase;

    private function staff(?string $role, bool $admin = false): User
    {
        $user = User::factory()->create();
        $user->forceFill(['is_admin' => $admin, 'staff_role' => $role])->save();

        return $user;
    }

    /** Status codes for each console endpoint, as one map, so a failure shows the whole picture. */
    private function access(User $user): array
    {
        $calls = [
            'analytics'      => ['getJson', '/api/admin/analytics'],
            'hero-slides'    => ['getJson', '/api/admin/hero-slides'],
            'epaper'         => ['getJson', '/api/admin/epaper/editions'],
            'partners-list'  => ['getJson', '/api/admin/partners'],
            'partner-create' => ['postJson', '/api/admin/partners'],
            'subscriptions'  => ['getJson', '/api/admin/subscriptions?filter=all'],
            'revenue-share'  => ['getJson', '/api/admin/revenue-share'],
            'referrals'      => ['getJson', '/api/admin/referrals'],
            'plans'          => ['getJson', '/api/admin/plans'],
            'users'          => ['getJson', '/api/admin/users'],
        ];

        // 422 (a validation error) means the role got in; only 403 means it was kept out.
        return array_map(fn ($c) => $this->actingAs($user)->{$c[0]}($c[1])->status() === 403 ? 'no' : 'yes', $calls);
    }

    public function test_each_role_reaches_only_its_part_of_the_console(): void
    {
        $this->assertSame([
            'analytics' => 'yes', 'hero-slides' => 'yes', 'epaper' => 'yes', 'partners-list' => 'yes', 'partner-create' => 'no',
            'subscriptions' => 'no', 'revenue-share' => 'no', 'referrals' => 'no', 'plans' => 'no', 'users' => 'no',
        ], $this->access($this->staff('editor')));

        $this->assertSame([
            'analytics' => 'yes', 'hero-slides' => 'no', 'epaper' => 'no', 'partners-list' => 'yes', 'partner-create' => 'yes',
            'subscriptions' => 'yes', 'revenue-share' => 'yes', 'referrals' => 'yes', 'plans' => 'yes', 'users' => 'no',
        ], $this->access($this->staff('finance')));

        $this->assertNotContains('yes', $this->access($this->staff(null)));
        $this->assertNotContains('no', $this->access($this->staff(null, admin: true)));
    }

    public function test_the_console_knows_which_tabs_to_show(): void
    {
        $this->actingAs($this->staff('editor'))->getJson('/api/me')
            ->assertJsonPath('staff_role', 'editor')
            ->assertJsonPath('staff_areas', ['analytics', 'content', 'epaper', 'home', 'ads', 'apps']);
        $this->actingAs($this->staff(null))->getJson('/api/me')->assertJsonPath('staff_areas', []);
        $this->assertContains('users', $this->staff(null, admin: true)->staff_areas);
    }

    public function test_editors_can_check_unpublished_editions(): void
    {
        $publication = Publication::create(['name' => 'Daily Monitor', 'slug' => 'daily-monitor']);
        $draft = EpaperEdition::create(['publication_id' => $publication->id, 'issue_date' => '2026-11-03', 'file_path' => 'x.pdf', 'is_published' => false]);

        \Laravel\Sanctum\Sanctum::actingAs($this->staff('finance'));
        $this->getJson("/api/epaper/editions/{$draft->id}")->assertNotFound();
        $this->app['auth']->forgetGuards();
        \Laravel\Sanctum\Sanctum::actingAs($this->staff('editor'));
        $this->getJson("/api/epaper/editions/{$draft->id}")->assertOk();
    }

    public function test_admins_give_and_take_roles(): void
    {
        $admin = $this->staff(null, admin: true);
        $user = $this->staff(null);
        $user->createToken('phone');

        $this->actingAs($admin)->putJson("/api/admin/users/{$user->id}/role", ['role' => 'finance'])
            ->assertOk()->assertJsonPath('staff_role', 'finance')->assertJsonPath('is_admin', false);
        $this->assertSame(0, $user->tokens()->count()); // signed out so the new access applies

        $this->actingAs($admin)->putJson("/api/admin/users/{$user->id}/role", ['role' => 'admin'])
            ->assertOk()->assertJsonPath('is_admin', true)->assertJsonPath('staff_role', null);
        $this->actingAs($admin)->putJson("/api/admin/users/{$user->id}/role", ['role' => null])
            ->assertOk()->assertJsonPath('is_admin', false);

        $this->actingAs($admin)->putJson("/api/admin/users/{$admin->id}/role", ['role' => 'editor'])->assertUnprocessable();
        $this->actingAs($admin)->putJson("/api/admin/users/{$user->id}/role", ['role' => 'owner'])->assertUnprocessable();
        $this->actingAs($this->staff('finance'))->putJson("/api/admin/users/{$user->id}/role", ['role' => 'admin'])->assertForbidden();
    }

    public function test_the_last_admin_cannot_be_removed(): void
    {
        $admin = $this->staff(null, admin: true);
        $other = $this->staff(null, admin: true);

        $this->actingAs($admin)->putJson("/api/admin/users/{$other->id}/role", ['role' => 'editor'])->assertOk();
        // $admin is now the only admin, and can't demote themselves either.
        $this->actingAs($admin)->putJson("/api/admin/users/{$admin->id}/role", ['role' => null])->assertUnprocessable();
        $this->assertSame(1, User::where('is_admin', true)->count());
    }
}
