<?php

use App\Models\Permission;
use App\Models\RolePermission;
use App\Services\AuthorizationService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('store_course_instructors', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('course_id')->constrained('store_courses')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->index(['course_id', 'user_id', 'revoked_at'], 'store_course_instructors_course_user_active_idx');
            $table->index(['user_id', 'revoked_at'], 'store_course_instructors_user_active_idx');
        });

        app(AuthorizationService::class)->syncDefaults();

        DB::table('roles')->insertOrIgnore([
            'key' => 'course_instructor',
            'name' => 'مدرس دوره',
            'is_system' => true,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $permissionIds = Permission::query()
            ->whereIn('key', [
                'courses.create',
                'courses.manage_assigned',
                'courses.manage_learners',
                'courses.assess',
                'courses.live.manage',
                'courses.reports.view',
                'courses.certificates.approve',
            ])
            ->pluck('id', 'key');

        foreach ($permissionIds as $permissionId) {
            RolePermission::query()->firstOrCreate([
                'role' => 'course_instructor',
                'permission_id' => $permissionId,
            ]);
        }
    }

    public function down(): void
    {
        // Keep shared role/permission definitions and assignments intact.
        // Removing the assignment table is safe only when it has no history.
        if (Schema::hasTable('store_course_instructors')
            && DB::table('store_course_instructors')->exists()) {
            throw new RuntimeException('Course instructor assignment history exists; refusing destructive rollback.');
        }

        Schema::dropIfExists('store_course_instructors');
    }
};
