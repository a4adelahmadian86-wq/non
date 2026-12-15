<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('storage_volume_objects', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('storage_volume_id')->constrained('storage_volumes')->cascadeOnDelete();
            $table->string('object_key', 1024);
            $table->char('object_key_hash', 64);
            $table->string('remote_entry_id', 80);
            $table->unsignedBigInteger('size_bytes')->default(0);
            $table->char('checksum', 64)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->unique(['storage_volume_id', 'object_key_hash']);
            $table->unique(['storage_volume_id', 'remote_entry_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('storage_volume_objects');
    }
};
