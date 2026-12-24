<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('store_course_content_access_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('enrollment_id')->constrained('store_course_enrollments')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('store_products')->restrictOnDelete();
            $table->foreignId('lesson_id')->constrained('store_course_lessons')->restrictOnDelete();
            $table->foreignId('resource_id')->nullable()->constrained('store_product_files')->nullOnDelete();
            $table->char('session_key', 64)->nullable();
            $table->char('device_key_hash', 64)->nullable();
            $table->string('device_label', 120)->nullable();
            $table->string('access_type', 16);
            $table->string('delivery_policy', 24)->default('legacy');
            $table->unsignedBigInteger('content_bytes')->default(0);
            $table->timestamp('accessed_at');
            $table->timestamps();

            $table->index(['product_id', 'accessed_at'], 'course_access_product_time_idx');
            $table->index(['enrollment_id', 'accessed_at'], 'course_access_enrollment_time_idx');
            $table->index(['enrollment_id', 'device_key_hash', 'accessed_at'], 'course_access_device_time_idx');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('store_course_content_access_events')
            && DB::table('store_course_content_access_events')->exists()) {
            throw new \RuntimeException('Cannot roll back course content access history while audit records exist.');
        }

        Schema::dropIfExists('store_course_content_access_events');
    }
};
