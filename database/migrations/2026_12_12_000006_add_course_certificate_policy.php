<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('store_courses', function (Blueprint $table): void {
            $table->unsignedTinyInteger('certificate_min_attendance_percent')->default(0)->after('certificate_min_completion_percent');
            $table->boolean('certificate_requires_instructor_approval')->default(false)->after('certificate_enabled');
        });

        Schema::table('store_course_assessments', function (Blueprint $table): void {
            $table->boolean('is_required_for_certificate')->default(true)->after('is_published');
        });
    }

    public function down(): void
    {
        Schema::table('store_course_assessments', function (Blueprint $table): void {
            $table->dropColumn('is_required_for_certificate');
        });
        Schema::table('store_courses', function (Blueprint $table): void {
            $table->dropColumn(['certificate_min_attendance_percent', 'certificate_requires_instructor_approval']);
        });
    }
};
