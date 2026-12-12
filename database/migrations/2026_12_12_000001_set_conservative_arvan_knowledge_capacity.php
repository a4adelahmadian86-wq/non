<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const SAFE_ARVAN_CAPACITY_BYTES = 4_500_000_000;

    public function up(): void
    {
        if (! Schema::hasTable('storage_volumes') || ! Schema::hasColumn('storage_volumes', 'capacity_bytes')) {
            return;
        }

        DB::table('storage_volumes')
            ->where('drive_key', 'iran_primary')
            ->where('driver', 's3')
            ->where('provider', 'arvan')
            ->where('bucket', 'farast-knowledge-ir')
            ->where(function ($query): void {
                $query->whereNull('capacity_bytes')
                    ->orWhere('capacity_bytes', '>', self::SAFE_ARVAN_CAPACITY_BYTES);
            })
            ->update(['capacity_bytes' => self::SAFE_ARVAN_CAPACITY_BYTES]);
    }

    public function down(): void
    {
        // Deliberately retain the conservative cap on rollback. Restoring a
        // previous value would require guessing whether an administrator later
        // changed the cap; removing this safety ceiling automatically is unsafe.
    }
};
