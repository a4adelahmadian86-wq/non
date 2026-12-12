<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('store_course_certificates', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('course_id')->constrained('store_courses')->restrictOnDelete();
            $table->foreignId('enrollment_id')->unique()->constrained('store_course_enrollments')->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('certificate_number', 64)->nullable()->unique();
            $table->string('verification_code', 96)->nullable()->unique();
            $table->string('status', 24)->default('pending_approval');
            $table->string('issued_to_name', 180);
            $table->string('course_title', 220);
            $table->string('issuer_name', 120)->default('FARAST');
            $table->unsignedTinyInteger('completion_percent');
            $table->unsignedTinyInteger('attendance_percent')->nullable();
            $table->json('assessment_snapshot')->nullable();
            $table->boolean('approval_required')->default(false);
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('issued_at')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('revoked_at')->nullable();
            $table->string('revocation_reason', 500)->nullable();
            $table->timestamps();
            $table->index(['course_id', 'status', 'issued_at'], 'course_certificates_course_status_idx');
            $table->index(['user_id', 'status'], 'course_certificates_user_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('store_course_certificates');
    }
};
