<?php

namespace Tests\Feature;

use App\Models\Ad;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AdPlacementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
    }

    private function admin(): User
    {
        return User::factory()->create(['is_admin' => true]);
    }

    private function video(): UploadedFile
    {
        return UploadedFile::fake()->create('ad.mp4', 100, 'video/mp4');
    }

    public function test_active_defaults_to_the_preroll_so_older_apps_keep_working(): void
    {
        Ad::create(['title' => 'Pre', 'video' => 'ads/a.mp4', 'is_active' => true, 'placement' => 'preroll']);
        Ad::create(['title' => 'Mid', 'video' => 'ads/b.mp4', 'is_active' => true, 'placement' => 'midroll', 'midroll_after_seconds' => 600]);

        $this->getJson('/api/ads/active')->assertOk()->assertJsonPath('title', 'Pre');
        $this->getJson('/api/ads/active?placement=midroll')
            ->assertOk()
            ->assertJsonPath('title', 'Mid')
            ->assertJsonPath('midroll_after_seconds', 600);
    }

    public function test_no_active_midroll_returns_json_null(): void
    {
        $this->get('/api/ads/active?placement=midroll')->assertOk()->assertSeeText('null');
    }

    public function test_activating_a_midroll_leaves_the_active_preroll_alone(): void
    {
        $pre = Ad::create(['title' => 'Pre', 'video' => 'ads/a.mp4', 'is_active' => true, 'placement' => 'preroll']);
        $oldMid = Ad::create(['title' => 'Old mid', 'video' => 'ads/b.mp4', 'is_active' => true, 'placement' => 'midroll', 'midroll_after_seconds' => 300]);

        $this->actingAs($this->admin())->post('/api/admin/ads', [
            'title' => 'New mid', 'video' => $this->video(), 'is_active' => '1',
            'placement' => 'midroll', 'midroll_after_seconds' => 600, 'midroll_every_seconds' => 900,
        ], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('midroll_every_seconds', 900);

        $this->assertTrue($pre->fresh()->is_active);
        $this->assertFalse($oldMid->fresh()->is_active);
    }

    public function test_a_midroll_needs_a_first_break_time(): void
    {
        $this->actingAs($this->admin())->post('/api/admin/ads', [
            'title' => 'Mid', 'video' => $this->video(), 'placement' => 'midroll',
        ], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonValidationErrors('midroll_after_seconds');
    }

    public function test_switching_back_to_preroll_clears_the_break_times(): void
    {
        $ad = Ad::create(['title' => 'Mid', 'video' => 'ads/b.mp4', 'placement' => 'midroll', 'midroll_after_seconds' => 600, 'midroll_every_seconds' => 900]);

        $this->actingAs($this->admin())->put("/api/admin/ads/{$ad->id}", ['placement' => 'preroll'], ['Accept' => 'application/json'])->assertOk();

        $ad->refresh();
        $this->assertSame('preroll', $ad->placement);
        $this->assertNull($ad->midroll_after_seconds);
        $this->assertNull($ad->midroll_every_seconds);
    }
}
