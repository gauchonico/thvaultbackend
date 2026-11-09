<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('referral_code', 16)->nullable()->unique()->after('is_admin');
        });

        // One row per referred account. status: signed_up → rewarded | capped, or rejected.
        Schema::create('referrals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('referrer_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('referred_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->string('code', 16);
            $table->string('status', 16)->default('signed_up');
            $table->string('reject_reason')->nullable();
            $table->string('device_id', 64)->nullable();
            $table->string('ip', 45)->nullable();
            $table->foreignId('payment_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('converted_at')->nullable();
            $table->unsignedSmallInteger('reward_days')->nullable();
            $table->foreignId('reward_plan_id')->nullable()->constrained('plans')->nullOnDelete();
            $table->timestamps();

            $table->index(['referrer_id', 'status']);
            $table->index('device_id');
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->unsignedInteger('discount_ugx')->default(0)->after('amount_ugx');
            $table->foreignId('referral_id')->nullable()->after('discount_ugx')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('referral_id');
            $table->dropColumn('discount_ugx');
        });
        Schema::dropIfExists('referrals');
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['referral_code']);
            $table->dropColumn('referral_code');
        });
    }
};
