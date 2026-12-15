<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Ads can now be pre-roll (before the episode) or mid-roll (breaks during it).
// One ad per placement can be active at a time.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ads', function (Blueprint $table) {
            $table->string('placement', 16)->default('preroll')->after('video');
            // Mid-roll only: first break after this many seconds of the episode,
            // then (optionally) another break every N seconds.
            $table->unsignedInteger('midroll_after_seconds')->nullable()->after('placement');
            $table->unsignedInteger('midroll_every_seconds')->nullable()->after('midroll_after_seconds');
            $table->index(['placement', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::table('ads', function (Blueprint $table) {
            $table->dropIndex(['placement', 'is_active']);
            $table->dropColumn(['placement', 'midroll_after_seconds', 'midroll_every_seconds']);
        });
    }
};
