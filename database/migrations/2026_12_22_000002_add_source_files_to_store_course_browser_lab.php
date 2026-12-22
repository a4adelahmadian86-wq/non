<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('store_course_lab_activity_versions', function (Blueprint $table): void {
            $table->json('starter_files')->nullable();
        });

        Schema::table('store_course_lab_submissions', function (Blueprint $table): void {
            $table->json('source_files')->nullable();
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('store_course_lab_activity_versions', 'starter_files')
            && DB::table('store_course_lab_activity_versions')->whereNotNull('starter_files')->exists()) {
            throw new RuntimeException('course_lab_starter_files_history_exists_rollback_refused');
        }

        if (Schema::hasColumn('store_course_lab_submissions', 'source_files')
            && DB::table('store_course_lab_submissions')->whereNotNull('source_files')->exists()) {
            throw new RuntimeException('course_lab_submission_files_history_exists_rollback_refused');
        }

        Schema::table('store_course_lab_activity_versions', function (Blueprint $table): void {
            if (Schema::hasColumn('store_course_lab_activity_versions', 'starter_files')) {
                $table->dropColumn('starter_files');
            }
        });

        Schema::table('store_course_lab_submissions', function (Blueprint $table): void {
            if (Schema::hasColumn('store_course_lab_submissions', 'source_files')) {
                $table->dropColumn('source_files');
            }
        });
    }
};
