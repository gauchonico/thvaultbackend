<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Researcher Portal onboarding: {"topics": [...], "outlets": [...], "onboarded_at": "..."}
        Schema::table('users', function (Blueprint $table) {
            $table->json('research_prefs')->nullable()->after('staff_role');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('research_prefs');
        });
    }
};
