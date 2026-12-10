<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** افزودنی: دپارتمان، مسئولیت‌ها، پیشنهاد تغییر دسترسی و چرخه حساب. هیچ داده موجودی تغییر نمی‌کند. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('departments')) {
            Schema::create('departments', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('parent_id')->nullable()->index();
                $table->string('name', 160);
                $table->string('status', 16)->default('pending'); // pending | approved | rejected
                $table->unsignedBigInteger('proposed_by')->nullable();
                $table->unsignedBigInteger('approved_by')->nullable();
                $table->timestamp('approved_at')->nullable();
                $table->timestamps();
                $table->index('status');
            });
        }

        if (! Schema::hasTable('user_responsibilities')) {
            Schema::create('user_responsibilities', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->unsignedBigInteger('department_id')->nullable()->index();
                $table->string('title', 160);
                $table->string('kind', 12); // primary | secondary
                // NULL یعنی «نیست»؛ ایندکس یکتا با NULL چندبار مجاز و با مقدار ۱ فقط یک‌بار مجاز است.
                $table->unsignedTinyInteger('primary_slot')->nullable();
                $table->unsignedTinyInteger('senior_slot')->nullable();
                $table->unsignedBigInteger('assigned_by')->nullable();
                $table->timestamps();
                $table->unique(['user_id', 'primary_slot'], 'user_resp_one_primary');
                $table->unique(['user_id', 'senior_slot'], 'user_resp_one_senior');
            });
        }

        if (! Schema::hasTable('access_change_proposals')) {
            Schema::create('access_change_proposals', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('proposed_by')->index();
                $table->string('action', 32);
                $table->unsignedBigInteger('subject_user_id')->nullable()->index();
                $table->json('payload');
                $table->string('status', 16)->default('pending'); // pending | approved | rejected
                $table->unsignedBigInteger('decided_by')->nullable();
                $table->timestamp('decided_at')->nullable();
                $table->string('decision_note', 500)->nullable();
                $table->timestamps();
                $table->index('status');
            });
        }

        $columns = [
            'account_status' => fn (Blueprint $t) => $t->string('account_status', 24)->default('active'),
            'suspended_at' => fn (Blueprint $t) => $t->timestamp('suspended_at')->nullable(),
            'deletion_requested_at' => fn (Blueprint $t) => $t->timestamp('deletion_requested_at')->nullable(),
            'deletion_effective_at' => fn (Blueprint $t) => $t->timestamp('deletion_effective_at')->nullable(),
            'status_reason' => fn (Blueprint $t) => $t->string('status_reason', 255)->nullable(),
            'deletion_hold_reason' => fn (Blueprint $t) => $t->string('deletion_hold_reason', 255)->nullable(),
            'blocked_before_lifecycle' => fn (Blueprint $t) => $t->boolean('blocked_before_lifecycle')->nullable(),
        ];
        foreach ($columns as $name => $define) {
            if (! Schema::hasColumn('users', $name)) {
                Schema::table('users', function (Blueprint $table) use ($define): void {
                    $define($table);
                });
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('access_change_proposals');
        Schema::dropIfExists('user_responsibilities');
        Schema::dropIfExists('departments');

        foreach (['account_status', 'suspended_at', 'deletion_requested_at', 'deletion_effective_at', 'status_reason', 'deletion_hold_reason', 'blocked_before_lifecycle'] as $name) {
            if (Schema::hasColumn('users', $name)) {
                Schema::table('users', function (Blueprint $table) use ($name): void {
                    $table->dropColumn($name);
                });
            }
        }
    }
};
