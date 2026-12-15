<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('store_courses', function (Blueprint $table): void {
            $table->foreignId('owner_user_id')->nullable()->after('product_id')->constrained('users')->restrictOnDelete();
            $table->index(['owner_user_id', 'product_id'], 'store_courses_owner_product_idx');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('store_courses', 'owner_user_id')
            && DB::table('store_courses')->whereNotNull('owner_user_id')->exists()) {
            throw new RuntimeException('Course ownership assignments exist; refusing destructive rollback.');
        }

        Schema::table('store_courses', function (Blueprint $table): void {
            $table->dropIndex('store_courses_owner_product_idx');
            $table->dropConstrainedForeignId('owner_user_id');
        });
    }
};
