<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('storage_volume_reservations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('storage_volume_id')->constrained('storage_volumes')->cascadeOnDelete();
            $table->uuid('reservation_key')->unique();
            $table->string('object_key', 1024);
            $table->unsignedBigInteger('bytes');
            $table->unsignedInteger('objects')->default(1);
            $table->string('status', 24)->default('active')->index();
            $table->timestamp('expires_at')->nullable()->index();
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->index(['storage_volume_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('storage_volume_reservations');
    }
};
