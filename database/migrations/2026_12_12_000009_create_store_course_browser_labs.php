<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('store_course_labs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('lesson_id')->unique()->constrained('store_course_lessons')->cascadeOnDelete();
            $table->string('runtime', 24)->default('html');
            $table->string('mode', 16)->default('practice');
            $table->longText('instructions')->nullable();
            $table->longText('starter_code')->nullable();
            $table->json('config')->nullable();
            $table->unsignedInteger('time_limit_seconds')->nullable();
            $table->unsignedSmallInteger('max_attempts')->nullable();
            $table->unsignedTinyInteger('pass_percentage')->default(70);
            $table->boolean('is_required_for_completion')->default(true);
            $table->boolean('is_enabled')->default(false);
            $table->timestamps();
            $table->index(['runtime', 'is_enabled'], 'course_labs_runtime_enabled_idx');
        });

        Schema::create('store_course_lab_attempts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('lab_id')->constrained('store_course_labs')->restrictOnDelete();
            $table->foreignId('enrollment_id')->constrained('store_course_enrollments')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->unsignedSmallInteger('attempt_number');
            $table->string('status', 24)->default('in_progress');
            $table->json('lab_config_snapshot')->nullable();
            $table->json('source_snapshot')->nullable();
            $table->longText('output_snapshot')->nullable();
            $table->json('runtime_metadata')->nullable();
            $table->unsignedTinyInteger('score_percentage')->nullable();
            $table->boolean('passed')->nullable();
            $table->longText('feedback')->nullable();
            $table->timestamp('started_at');
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['lab_id', 'enrollment_id', 'attempt_number'], 'course_lab_attempt_number_unique');
            $table->index(['enrollment_id', 'status'], 'course_lab_enrollment_status_idx');
            $table->index(['user_id', 'lab_id', 'submitted_at'], 'course_lab_user_attempts_idx');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('store_course_lab_attempts') && DB::table('store_course_lab_attempts')->exists()) {
            throw new RuntimeException('Course lab attempts are historical learning records and cannot be dropped.');
        }
        Schema::dropIfExists('store_course_lab_attempts');
        Schema::dropIfExists('store_course_labs');
    }
};
