<?php

namespace Tests\Feature;

use App\Models\AppRelease;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AppReleaseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
    }

    private function editor(): User
    {
        $user = User::factory()->create();
        $user->forceFill(['staff_role' => 'editor'])->save();

        return $user;
    }

    // Uploads $bytes in two parts and creates a release from them.
    private function upload(string $bytes, array $fields = [])
    {
        $uploadId = $this->postJson('/api/admin/app-releases/uploads')->assertOk()->json('upload_id');
        foreach (str_split($bytes, (int) ceil(strlen($bytes) / 2)) as $i => $part) {
            $this->post("/api/admin/app-releases/uploads/$uploadId/chunks", [
                'index' => $i,
                'chunk' => UploadedFile::fake()->createWithContent("part$i", $part),
            ], ['Accept' => 'application/json'])->assertOk();
        }

        return $this->postJson('/api/admin/app-releases', [
            'platform' => 'android_tv', 'version_name' => '1.2.0', 'version_code' => 12,
            'notes' => "Sign in with your phone\nSports", 'is_published' => true,
            'upload_id' => $uploadId, 'total_chunks' => 2, ...$fields,
        ]);
    }

    public function test_an_editor_uploads_an_apk_and_the_website_offers_it(): void
    {
        Sanctum::actingAs($this->editor());
        $apk = "PK\x03\x04" . str_repeat('x', 5000);

        $release = $this->upload($apk)->assertCreated()->json();

        $this->assertSame(strlen($apk), $release['file_size']);
        $this->assertSame(hash('sha256', $apk), $release['sha256']);
        $this->assertArrayNotHasKey('file_path', $release);
        Storage::disk('public')->assertExists('apps/android_tv/nmg-superapp-tv-1.2.0-12.apk');
        $this->assertSame([], Storage::disk('public')->allFiles('apps/uploads')); // parts cleaned up

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/app-releases/latest?platform=android_tv')
            ->assertOk()
            ->assertJsonPath('version_name', '1.2.0')
            ->assertJsonPath('version_code', 12)
            ->assertJsonPath('file_name', 'nmg-superapp-tv-1.2.0-12.apk');
    }

    public function test_only_an_apk_is_accepted(): void
    {
        Sanctum::actingAs($this->editor());
        $this->upload('%PDF-1.7 not an app')->assertUnprocessable()->assertJsonPath('message', 'That file is not an APK.');
    }

    public function test_each_build_needs_a_new_version_code(): void
    {
        Sanctum::actingAs($this->editor());
        $this->upload("PK\x03\x04abc")->assertCreated();
        $this->upload("PK\x03\x04def")->assertUnprocessable()->assertJsonValidationErrors('version_code');
    }

    public function test_latest_is_the_highest_published_version_code(): void
    {
        foreach ([[10, '1.0.0', true], [12, '1.2.0', true], [13, '1.3.0-beta', false]] as [$code, $name, $published]) {
            AppRelease::create([
                'platform' => 'android_tv', 'version_name' => $name, 'version_code' => $code,
                'file_path' => "apps/android_tv/$code.apk", 'file_size' => 1, 'sha256' => str_repeat('0', 64), 'is_published' => $published,
            ]);
        }

        $this->getJson('/api/app-releases/latest')->assertOk()->assertJsonPath('version_code', 12);
    }

    public function test_no_release_returns_json_null(): void
    {
        $this->get('/api/app-releases/latest')->assertOk()->assertSeeText('null');
    }

    public function test_customers_and_finance_staff_cannot_upload(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/admin/app-releases/uploads')->assertForbidden();

        $finance = User::factory()->create();
        $finance->forceFill(['staff_role' => 'finance'])->save();
        Sanctum::actingAs($finance);
        $this->postJson('/api/admin/app-releases/uploads')->assertForbidden();
    }
}
