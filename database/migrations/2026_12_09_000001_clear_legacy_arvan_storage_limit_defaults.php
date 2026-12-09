<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        // Earlier connection registration silently inserted these two values
        // when administrators omitted optional limits. They were FARAST
        // defaults, not limits or quota reported by Arvan.
        DB::table('storage_volumes')
            ->where('driver', 's3')
            ->where('provider', 'arvan')
            ->where('bucket', 'farast-knowledge-ir')
            ->where('capacity_bytes', 4500000000)
            ->update(['capacity_bytes' => null]);

        DB::table('storage_volumes')
            ->where('driver', 's3')
            ->where('provider', 'arvan')
            ->where('bucket', 'farast-knowledge-ir')
            ->where('max_file_bytes', 4294967296)
            ->update(['max_file_bytes' => null]);
    }

    public function down(): void
    {
        // Do not restore fabricated capacity or per-object limits.
    }
};
