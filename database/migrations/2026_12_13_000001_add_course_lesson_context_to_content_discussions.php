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
        if (! Schema::hasColumn('content_discussions', 'course_lesson_id')) {
            Schema::table('content_discussions', function (Blueprint $table): void {
                $table->foreignId('course_lesson_id')
                    ->nullable()
                    ->after('target_key')
                    ->constrained('store_course_lessons')
                    ->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (
            Schema::hasColumn('content_discussions', 'course_lesson_id')
            && DB::table('content_discussions')->whereNotNull('course_lesson_id')->exists()
        ) {
            throw new RuntimeException('course_lesson_discussion_history_exists_rollback_refused');
        }

        if (Schema::hasColumn('content_discussions', 'course_lesson_id')) {
            Schema::table('content_discussions', function (Blueprint $table): void {
                $table->dropConstrainedForeignId('course_lesson_id');
            });
        }
    }
};
