<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('storage_volume_usage_monthly', function (Blueprint $table): void {
            $table->id();
            // Keep historical usage after a volume row is removed; never store credentials.
            $table->unsignedBigInteger('storage_volume_id');
            $table->char('usage_month', 7);
            $table->char('connection_fingerprint', 64);
            $table->string('volume_name', 191);
            $table->string('drive_key', 64);
            $table->string('provider', 64)->nullable();
            $table->string('endpoint_host', 255)->nullable();
            $table->string('bucket', 255)->nullable();
            $table->string('region', 64)->nullable();
            $table->unsignedBigInteger('request_count')->default(0);
            $table->unsignedBigInteger('head_requests')->default(0);
            $table->unsignedBigInteger('get_requests')->default(0);
            $table->unsignedBigInteger('list_requests')->default(0);
            $table->unsignedBigInteger('put_requests')->default(0);
            $table->unsignedBigInteger('post_requests')->default(0);
            $table->unsignedBigInteger('delete_requests')->default(0);
            $table->unsignedBigInteger('other_requests')->default(0);
            $table->unsignedBigInteger('multipart_requests')->default(0);
            $table->unsignedBigInteger('failed_requests')->default(0);
            $table->unsignedBigInteger('upload_bytes')->default(0);
            $table->unsignedBigInteger('download_bytes')->default(0);
            $table->unsignedBigInteger('unknown_downloads')->default(0);
            $table->timestamp('last_request_at')->nullable();
            $table->timestamps();
            $table->unique(['storage_volume_id', 'usage_month', 'connection_fingerprint'], 'storage_volume_usage_monthly_identity_unique');
            $table->index(['usage_month', 'storage_volume_id'], 'storage_volume_usage_monthly_month_volume_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('storage_volume_usage_monthly');
    }
};
