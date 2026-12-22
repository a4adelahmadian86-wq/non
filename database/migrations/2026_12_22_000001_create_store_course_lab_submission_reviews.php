<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('store_course_lab_submission_reviews', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('submission_id')->unique()->constrained('store_course_lab_submissions')->restrictOnDelete();
            $table->foreignId('reviewer_id')->constrained('users')->restrictOnDelete();
            $table->string('decision', 24);
            $table->text('feedback')->nullable();
            $table->timestamp('reviewed_at');
            $table->timestamps();
            $table->index(['decision', 'reviewed_at']);
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('store_course_lab_submission_reviews')
            && DB::table('store_course_lab_submission_reviews')->exists()) {
            throw new RuntimeException('course_lab_submission_review_history_exists_rollback_refused');
        }

        Schema::dropIfExists('store_course_lab_submission_reviews');
    }
};
