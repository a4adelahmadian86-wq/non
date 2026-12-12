<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('store_course_assessments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('course_id')->constrained('store_courses')->cascadeOnDelete();
            $table->foreignId('lesson_id')->nullable()->constrained('store_course_lessons')->nullOnDelete();
            $table->string('title', 180);
            $table->text('description')->nullable();
            $table->unsignedTinyInteger('pass_percentage')->default(70);
            $table->unsignedSmallInteger('max_attempts')->nullable();
            $table->unsignedSmallInteger('time_limit_minutes')->nullable();
            $table->boolean('is_published')->default(false);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            $table->index(['course_id', 'is_published', 'sort_order'], 'course_assessments_course_publish_idx');
        });

        Schema::create('store_course_assessment_questions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('assessment_id')->constrained('store_course_assessments')->cascadeOnDelete();
            $table->text('prompt');
            $table->string('question_type', 24)->default('single_choice');
            $table->json('options');
            $table->json('correct_answers');
            $table->unsignedSmallInteger('points')->default(1);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            $table->index(['assessment_id', 'sort_order'], 'course_assessment_questions_order_idx');
        });

        Schema::create('store_course_assessment_attempts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('assessment_id')->constrained('store_course_assessments')->cascadeOnDelete();
            $table->foreignId('enrollment_id')->constrained('store_course_enrollments')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedSmallInteger('attempt_number');
            $table->json('answers')->nullable();
            $table->unsignedInteger('earned_points')->default(0);
            $table->unsignedInteger('total_points')->default(0);
            $table->unsignedTinyInteger('score_percentage')->nullable();
            $table->boolean('passed')->nullable();
            $table->timestamp('started_at');
            $table->timestamp('submitted_at')->nullable();
            $table->timestamps();
            $table->unique(['assessment_id', 'enrollment_id', 'attempt_number'], 'course_assessment_attempt_number_unique');
            $table->index(['user_id', 'assessment_id', 'submitted_at'], 'course_assessment_user_attempts_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('store_course_assessment_attempts');
        Schema::dropIfExists('store_course_assessment_questions');
        Schema::dropIfExists('store_course_assessments');
    }
};
