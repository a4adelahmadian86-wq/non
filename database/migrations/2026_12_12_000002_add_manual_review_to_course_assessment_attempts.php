<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('store_course_assessment_attempts', function (Blueprint $table): void {
            $table->string('review_status', 24)->default('auto_graded')->after('passed');
            $table->foreignId('reviewed_by')->nullable()->after('review_status')->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable()->after('reviewed_by');
            $table->text('review_feedback')->nullable()->after('reviewed_at');
            $table->index(['review_status', 'submitted_at'], 'course_assessment_review_queue_idx');
        });
    }

    public function down(): void
    {
        Schema::table('store_course_assessment_attempts', function (Blueprint $table): void {
            $table->dropIndex('course_assessment_review_queue_idx');
            $table->dropConstrainedForeignId('reviewed_by');
            $table->dropColumn(['review_status', 'reviewed_at', 'review_feedback']);
        });
    }
};
