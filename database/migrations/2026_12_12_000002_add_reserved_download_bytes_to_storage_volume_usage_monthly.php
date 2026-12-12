<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('storage_volume_usage_monthly')
            || Schema::hasColumn('storage_volume_usage_monthly', 'reserved_download_bytes')) {
            return;
        }

        Schema::table('storage_volume_usage_monthly', function (Blueprint $table): void {
            $table->unsignedBigInteger('reserved_download_bytes')->default(0)->after('download_bytes');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('storage_volume_usage_monthly')
            && Schema::hasColumn('storage_volume_usage_monthly', 'reserved_download_bytes')) {
            Schema::table('storage_volume_usage_monthly', function (Blueprint $table): void {
                $table->dropColumn('reserved_download_bytes');
            });
        }
    }
};
