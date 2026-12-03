<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('store_product_knowledge_bundles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('product_id')->constrained('store_products')->cascadeOnDelete();
            $table->unsignedInteger('bundle_version');
            $table->unsignedSmallInteger('schema_version')->default(1);
            $table->char('source_fingerprint', 64);
            $table->char('payload_sha256', 64);
            $table->foreignId('storage_managed_file_id')->nullable()
                ->constrained('storage_managed_files')
                ->nullOnDelete();
            $table->unsignedBigInteger('size_bytes')->default(0);
            $table->string('status', 24)->default('building');
            $table->json('metadata_json')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();

            $table->unique(['product_id', 'bundle_version']);
            $table->index(['product_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('store_product_knowledge_bundles');
    }
};
