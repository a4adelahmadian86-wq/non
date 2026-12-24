<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('store_product_files', function (Blueprint $table): void {
            $table->string('delivery_policy', 24)->default('legacy')->after('purpose');
            $table->index(['product_id', 'course_lesson_id', 'delivery_policy'], 'store_product_files_delivery_policy_idx');
        });
    }

    public function down(): void
    {
        Schema::table('store_product_files', function (Blueprint $table): void {
            $table->dropIndex('store_product_files_delivery_policy_idx');
            $table->dropColumn('delivery_policy');
        });
    }
};
