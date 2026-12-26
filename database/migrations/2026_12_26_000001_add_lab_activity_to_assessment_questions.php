<?php

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\DB;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('store_course_assessment_questions')
            || ! Schema::hasTable('store_course_lab_activities')) {
            throw new \\RuntimeException('Course assessment questions and lab activities must exist before linking practical assessments.');
        }

        if (Schema::hasColumn('store_course_assessment_questions', 'lab_activity_id')) {
            return;
        }

        Schema::table('store_course_assessment_questions', function (Blueprint $table): void {
            $table->foreignId('lab_activity_id')
                ->nullable()
                ->after('assessment_id')
                ->constrained('store_course_lab_activities')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('store_course_assessment_questions', 'lab_activity_id')) {
            return;
        }

        if (DB::table('store_course_assessment_questions')->whereNotNull('lab_activity_id')->exists()) {
            throw new \\RuntimeException('Cannot remove practical assessment links while assessment questions reference browser-lab activities.');
        }

        Schema::table('store_course_assessment_questions', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('lab_activity_id');
        });
    }
};
