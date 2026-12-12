<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ai_provider_accounts')) {
            Schema::create('ai_provider_accounts', function (Blueprint $table) {
                $table->id();
                $table->string('provider', 40);
                $table->string('account_label', 120);
                $table->string('account_identifier', 180)->nullable();
                $table->string('quota_group', 120);
                $table->longText('credentials');
                $table->json('models');
                $table->json('capabilities');
                $table->boolean('enabled')->default(false);
                $table->boolean('free_tier_confirmed')->default(false);
                $table->boolean('privacy_confirmed')->default(false);
                $table->boolean('content_training_confirmed')->default(false);
                $table->boolean('vision_privacy_confirmed')->default(false);
                $table->boolean('audio_privacy_confirmed')->default(false);
                $table->boolean('provider_terms_confirmed')->default(false);
                $table->boolean('zdr_confirmed')->default(false);
                $table->unsignedInteger('requests_per_minute')->nullable();
                $table->unsignedInteger('requests_per_day')->nullable();
                $table->unsignedInteger('requests_per_month')->nullable();
                $table->unsignedBigInteger('tokens_per_day')->nullable();
                $table->unsignedBigInteger('tokens_per_month')->nullable();
                $table->unsignedBigInteger('daily_provider_units_limit')->nullable();
                $table->unsignedSmallInteger('max_concurrency')->default(1);
                $table->unsignedInteger('priority')->default(100);
                $table->unsignedInteger('consecutive_failures')->default(0);
                $table->timestamp('cooldown_until')->nullable();
                $table->timestamp('last_used_at')->nullable();
                $table->timestamp('last_success_at')->nullable();
                $table->timestamp('last_failure_at')->nullable();
                $table->unsignedInteger('last_latency_ms')->nullable();
                $table->string('last_failure_code', 80)->nullable();
                $table->json('metadata')->nullable();
                $table->timestamps();
                $table->softDeletes();
                $table->index(['provider', 'enabled', 'priority'], 'ai_provider_accounts_route_idx');
                $table->index(['provider', 'quota_group'], 'ai_provider_accounts_quota_group_idx');
            });
        }

        if (! Schema::hasTable('ai_provider_usage_events')) {
            Schema::create('ai_provider_usage_events', function (Blueprint $table) {
                $table->id();
                $table->foreignId('ai_provider_account_id')->constrained('ai_provider_accounts')->cascadeOnDelete();
                $table->uuid('request_id')->unique();
                $table->string('quota_group', 120);
                $table->string('capability', 40);
                $table->string('purpose', 64)->default('file_analysis');
                $table->date('quota_day');
                $table->string('status', 20)->default('reserved');
                $table->unsignedBigInteger('reserved_tokens')->default(0);
                $table->unsignedBigInteger('reserved_provider_units')->default(0);
                $table->unsignedBigInteger('provider_units')->default(0);
                $table->unsignedBigInteger('input_tokens')->default(0);
                $table->unsignedBigInteger('output_tokens')->default(0);
                $table->unsignedSmallInteger('http_status')->nullable();
                $table->unsignedInteger('latency_ms')->nullable();
                $table->string('error_code', 80)->nullable();
                $table->timestamp('lease_expires_at')->nullable();
                $table->timestamp('completed_at')->nullable();
                $table->timestamps();
                $table->index(['quota_group', 'quota_day'], 'ai_provider_usage_group_day_idx');
                $table->index(['quota_group', 'created_at'], 'ai_provider_usage_group_time_idx');
                $table->index(['ai_provider_account_id', 'status', 'created_at'], 'ai_provider_usage_account_status_idx');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('ai_provider_usage_events') && DB::table('ai_provider_usage_events')->exists()) {
            throw new \\RuntimeException('Refusing to roll back Product AI provider tables while usage history exists. Export or migrate the data first.');
        }

        if (Schema::hasTable('ai_provider_accounts') && DB::table('ai_provider_accounts')->exists()) {
            throw new \\RuntimeException('Refusing to roll back Product AI provider tables while provider accounts exist. Export or migrate the data first.');
        }

        Schema::dropIfExists('ai_provider_usage_events');
        Schema::dropIfExists('ai_provider_accounts');
    }
};
