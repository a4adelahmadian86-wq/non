<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('store_course_live_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('course_id')->constrained('store_courses')->restrictOnDelete();
            $table->foreignId('lesson_id')->nullable()->constrained('store_course_lessons')->restrictOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('title', 180);
            $table->text('description')->nullable();
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->string('timezone', 64)->default('UTC');
            $table->string('meeting_url', 2048)->nullable();
            $table->string('recording_url', 2048)->nullable();
            $table->unsignedInteger('capacity')->nullable();
            $table->string('status', 20)->default('scheduled');
            $table->timestamps();
            $table->index(['course_id', 'starts_at', 'status'], 'course_live_sessions_schedule_idx');
            $table->index(['lesson_id', 'starts_at'], 'course_live_sessions_lesson_idx');
        });

        Schema::create('store_course_live_attendance', function (Blueprint $table) {
            $table->id();
            $table->foreignId('live_session_id')->constrained('store_course_live_sessions')->restrictOnDelete();
            $table->foreignId('enrollment_id')->constrained('store_course_enrollments')->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('marked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 20)->default('present');
            $table->string('source', 20)->default('manual');
            $table->timestamp('joined_at')->nullable();
            $table->timestamp('left_at')->nullable();
            $table->unsignedInteger('duration_seconds')->default(0);
            $table->string('note', 500)->nullable();
            $table->timestamps();
            $table->unique(['live_session_id', 'enrollment_id'], 'course_live_attendance_once');
            $table->index(['user_id', 'status'], 'course_live_attendance_user_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('store_course_live_attendance');
        Schema::dropIfExists('store_course_live_sessions');
    }
};
