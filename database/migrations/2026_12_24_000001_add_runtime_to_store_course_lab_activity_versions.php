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
        if (! Schema::hasTable('store_course_lab_activity_versions')) {
            throw new RuntimeException('Course lab activity versions table is required before adding runtime support.');
        }

        if (Schema::hasColumn('store_course_lab_activity_versions', 'runtime')) {
            return;
        }

        Schema::table('store_course_lab_activity_versions', function (Blueprint $table): void {
            $table->string('runtime', 16)->default('web');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('store_course_lab_activity_versions', 'runtime')) {
            return;
        }

        if (DB::table('store_course_lab_activity_versions')->where('runtime', '!=', 'web')->exists()) {
            throw new RuntimeException('Cannot remove course lab runtime support while SQL or Python activity versions exist.');
        }

        Schema::table('store_course_lab_activity_versions', function (Blueprint $table): void {
            $table->dropColumn('runtime');
        });
    }
};
