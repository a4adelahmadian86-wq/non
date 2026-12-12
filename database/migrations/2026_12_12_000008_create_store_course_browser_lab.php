<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('store_course_lab_activities', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('course_id')->constrained('store_courses')->restrictOnDelete();
            $table->foreignId('lesson_id')->unique()->constrained('store_course_lessons')->restrictOnDelete();
            $table->unsignedInteger('current_version')->default(1);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index(['course_id', 'is_active']);
        });

        Schema::create('store_course_lab_activity_versions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('activity_id')->constrained('store_course_lab_activities')->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->string('title', 180);
            $table->string('device_requirement', 24)->default('any');
            $table->text('instructions')->nullable();
            $table->longText('starter_html');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['activity_id', 'version'], 'course_lab_activity_version_unique');
        });

        Schema::create('store_course_lab_submissions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('activity_id')->constrained('store_course_lab_activities')->restrictOnDelete();
            $table->foreignId('enrollment_id')->constrained('store_course_enrollments')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->unsignedInteger('activity_version');
            $table->unsignedInteger('revision');
            $table->longText('source_html');
            $table->string('status', 24)->default('submitted');
            $table->timestamp('submitted_at');
            $table->timestamps();
            $table->unique(['activity_id', 'enrollment_id', 'revision'], 'course_lab_submission_revision_unique');
            $table->index(['enrollment_id', 'submitted_at']);
        });
    }

    public function down(): void
    {
        foreach ([
            'store_course_lab_submissions',
            'store_course_lab_activity_versions',
            'store_course_lab_activities',
        ] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException('course_browser_lab_history_exists_rollback_refused');
            }
        }

        Schema::dropIfExists('store_course_lab_submissions');
        Schema::dropIfExists('store_course_lab_activity_versions');
        Schema::dropIfExists('store_course_lab_activities');
    }
};
