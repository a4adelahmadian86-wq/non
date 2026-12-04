<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('departments')) {
            Schema::create('departments', function (Blueprint $table): void {
                $table->id();
                $table->string('name', 160);
                $table->string('key', 100)->unique();
                $table->foreignId('organization_id')->nullable()->constrained()->restrictOnDelete();
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('department_user')) {
            Schema::create('department_user', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('department_id')->constrained()->restrictOnDelete();
                $table->foreignId('user_id')->constrained()->restrictOnDelete();
                $table->foreignId('added_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('joined_at')->useCurrent();
                $table->timestamp('left_at')->nullable();
                $table->timestamps();
                $table->index(['department_id', 'user_id', 'left_at']);
                $table->index(['user_id', 'left_at']);
            });
        }

        if (Schema::hasTable('role_assignments') && Schema::hasColumn('role_assignments', 'user_id')) {
            Schema::table('role_assignments', function (Blueprint $table): void {
                $table->dropForeign(['user_id']);
                $table->foreign('user_id')->references('id')->on('users')->restrictOnDelete();
            });
        }

        if (Schema::hasTable('user_permission_grants') && Schema::hasColumn('user_permission_grants', 'user_id')) {
            Schema::table('user_permission_grants', function (Blueprint $table): void {
                $table->dropForeign(['user_id']);
                $table->foreign('user_id')->references('id')->on('users')->restrictOnDelete();
            });
        }

        if (Schema::hasTable('roles')) {
            DB::table('roles')->insertOrIgnore([
                [
                    'key' => 'unassigned',
                    'name' => 'نیازمند تعیین مسئولیت',
                    'is_system' => true,
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
            ]);
        }

        if (Schema::hasTable('role_assignments')) {
            Schema::table('role_assignments', function (Blueprint $table): void {
                if (! Schema::hasColumn('role_assignments', 'is_primary')) {
                    $table->boolean('is_primary')->default(false)->index();
                }
                if (! Schema::hasColumn('role_assignments', 'title')) {
                    $table->string('title', 160)->nullable();
                }
                if (! Schema::hasColumn('role_assignments', 'ended_at')) {
                    $table->timestamp('ended_at')->nullable()->index();
                }
                if (! Schema::hasColumn('role_assignments', 'active_primary_user_id')) {
                    $table->unsignedBigInteger('active_primary_user_id')->nullable()->unique();
                }
                if (! Schema::hasColumn('role_assignments', 'department_id')) {
                    $table->foreignId('department_id')->nullable()->constrained('departments')->restrictOnDelete();
                }
            });
        }
    }

    public function down(): void
    {
        // This migration owns durable personnel history. A silent no-op rollback
        // would desynchronize Laravel's migration ledger from the actual schema.
        // Require an explicit, separately reviewed archival/restore procedure.
        throw new \RuntimeException(
            'This migration is intentionally irreversible because it contains personnel history. Use a reviewed backup/restore procedure.'
        );
    }
};
