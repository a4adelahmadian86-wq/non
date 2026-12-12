<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('store_course_lessons', function (Blueprint $table): void {
            $table->foreignId('prerequisite_lesson_id')->nullable()->after('section_id')
                ->constrained('store_course_lessons')->nullOnDelete();
            $table->index(['prerequisite_lesson_id', 'is_published'], 'course_lesson_prerequisite_idx');
        });
    }

    public function down(): void
    {
        Schema::table('store_course_lessons', function (Blueprint $table): void {
            $table->dropIndex('course_lesson_prerequisite_idx');
            $table->dropConstrainedForeignId('prerequisite_lesson_id');
        });
    }
};
