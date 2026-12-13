<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('store_product_faqs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained('store_products')->restrictOnDelete();
            $table->string('question', 500);
            $table->longText('answer');
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index(['product_id', 'is_active', 'sort_order'], 'store_product_faqs_display_idx');
        });

        Schema::create('store_product_audiences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained('store_products')->restrictOnDelete();
            $table->string('name', 160);
            $table->text('description')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index(['product_id', 'is_active', 'sort_order'], 'store_product_audiences_display_idx');
        });
    }

    public function down(): void
    {
        // Never discard seller-authored product details during an ordinary rollback.
        // Empty tables can be rolled back safely; populated tables require an explicit,
        // separately reviewed data-retention decision.
        if (Schema::hasTable('store_product_audiences')
            && DB::table('store_product_audiences')->exists()) {
            throw new RuntimeException('Cannot roll back populated store_product_audiences without an approved data migration.');
        }

        if (Schema::hasTable('store_product_faqs')
            && DB::table('store_product_faqs')->exists()) {
            throw new RuntimeException('Cannot roll back populated store_product_faqs without an approved data migration.');
        }

        Schema::dropIfExists('store_product_audiences');
        Schema::dropIfExists('store_product_faqs');
    }
};
