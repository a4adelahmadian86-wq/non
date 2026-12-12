<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('store_course_lesson_annotations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('enrollment_id')->constrained('store_course_enrollments')->cascadeOnDelete();
            $table->foreignId('lesson_id')->constrained('store_course_lessons')->cascadeOnDelete();
            $table->longText('note')->nullable();
            $table->boolean('is_bookmarked')->default(false);
            $table->timestamps();
            $table->unique(['enrollment_id', 'lesson_id'], 'course_lesson_annotation_unique');
            $table->index(['enrollment_id', 'is_bookmarked'], 'course_lesson_bookmarks_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('store_course_lesson_annotations');
    }
};
