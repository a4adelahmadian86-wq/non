<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ai_provider_accounts') && ! Schema::hasColumn('ai_provider_accounts', 'tokens_per_minute')) {
            Schema::table('ai_provider_accounts', function (Blueprint $table) {
                $table->unsignedBigInteger('tokens_per_minute')->nullable()->after('requests_per_month');
            });
            DB::table('ai_provider_accounts')
                ->where('provider', 'groq')
                ->whereNull('tokens_per_minute')
                ->update(['tokens_per_minute' => 8000]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('ai_provider_accounts') && Schema::hasColumn('ai_provider_accounts', 'tokens_per_minute')) {
            Schema::table('ai_provider_accounts', function (Blueprint $table) {
                $table->dropColumn('tokens_per_minute');
            });
        }
    }
};
