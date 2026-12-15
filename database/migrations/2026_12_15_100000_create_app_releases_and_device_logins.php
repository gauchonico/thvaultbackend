<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // App builds offered for download (the Android TV APK first), uploaded in the staff console.
        Schema::create('app_releases', function (Blueprint $table) {
            $table->id();
            $table->string('platform', 32);              // 'android_tv' for now
            $table->string('version_name', 32);          // "1.2.0", shown to people
            $table->unsignedInteger('version_code');     // Android versionCode, for update checks
            $table->string('file_path');
            $table->unsignedBigInteger('file_size');
            $table->char('sha256', 64);
            $table->text('notes')->nullable();           // what's new, one line per item
            $table->boolean('is_published')->default(false);
            $table->timestamps();
            $table->unique(['platform', 'version_code']);
            $table->index(['platform', 'is_published']);
        });

        // "Sign in with your phone" for TVs: the TV shows a short code, a signed-in
        // phone approves it, and the TV collects its own token.
        Schema::create('device_logins', function (Blueprint $table) {
            $table->id();
            $table->char('device_code_hash', 64)->unique(); // sha256 of the TV's secret
            $table->string('user_code', 9);                 // "K7QX-M2PD", what people type
            $table->string('device_name', 80)->nullable();
            $table->string('status', 16)->default('pending'); // pending|approved|denied|used
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $table->timestamp('expires_at');
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
            $table->index(['user_code', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('device_logins');
        Schema::dropIfExists('app_releases');
    }
};
