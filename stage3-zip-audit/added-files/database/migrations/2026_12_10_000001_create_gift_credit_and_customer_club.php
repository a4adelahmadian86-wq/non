<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** افزودنی: دفتر اعتبار هدیه (جدا از کیف پول)، باشگاه مشتریان و سهم اعتبار هدیه در سفارش. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('orders', 'gift_credit_rials')) {
            Schema::table('orders', function (Blueprint $table): void {
                $table->unsignedBigInteger('gift_credit_rials')->default(0);
            });
        }

        if (! Schema::hasTable('gift_credit_entries')) {
            Schema::create('gift_credit_entries', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('user_id')->index();
                $table->bigInteger('delta_rials'); // مثبت: دریافت/بازگشت، منفی: مصرف
                $table->string('source', 40);      // referral | own_purchase | club_mission | admin | order_payment | order_release
                $table->string('reference_type', 40)->nullable();
                $table->unsignedBigInteger('reference_id')->nullable();
                $table->string('description', 255)->nullable();
                $table->string('idempotency_key', 120)->unique();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamp('created_at')->nullable();
                $table->index(['reference_type', 'reference_id']);
            });
        }

        if (! Schema::hasTable('club_profiles')) {
            Schema::create('club_profiles', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('user_id')->unique();
                $table->string('referral_code', 12)->unique();
                $table->unsignedBigInteger('referred_by')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('club_referrals')) {
            Schema::create('club_referrals', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('referrer_id')->index();
                $table->unsignedBigInteger('referred_user_id')->unique();
                $table->string('status', 16)->default('pending'); // pending | rewarded
                $table->timestamp('rewarded_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('club_mission_claims')) {
            Schema::create('club_mission_claims', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('user_id');
                $table->string('mission_key', 60);
                $table->string('period_key', 16)->default('once');
                $table->unsignedBigInteger('reward_rials');
                $table->timestamps();
                $table->unique(['user_id', 'mission_key', 'period_key'], 'club_mission_once_per_period');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('club_mission_claims');
        Schema::dropIfExists('club_referrals');
        Schema::dropIfExists('club_profiles');
        Schema::dropIfExists('gift_credit_entries');
        if (Schema::hasColumn('orders', 'gift_credit_rials')) {
            Schema::table('orders', function (Blueprint $table): void {
                $table->dropColumn('gift_credit_rials');
            });
        }
    }
};
