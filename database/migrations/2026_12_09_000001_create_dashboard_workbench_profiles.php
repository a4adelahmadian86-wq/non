<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * میزکار پیش‌فرض هر نقش (تعیین‌شده توسط مدیر اصلی) و ترجیحات فردی کاربر.
 * فقط افزودنی است؛ هیچ جدول یا داده موجودی تغییر نمی‌کند.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('dashboard_workbench_profiles')) {
            return;
        }

        Schema::create('dashboard_workbench_profiles', function (Blueprint $table): void {
            $table->id();
            $table->string('scope_type', 16);   // role | user
            $table->string('scope_key', 64);    // کلید نقش یا شناسه کاربر
            $table->json('enabled_items')->nullable();    // نقش: null یعنی همه موارد مجاز
            $table->json('mandatory_items')->nullable();  // نقش: اجباری، غیرقابل حذف توسط کاربر
            $table->json('extra_items')->nullable();      // کاربر: موارد افزوده
            $table->json('hidden_items')->nullable();     // کاربر: موارد حذف‌شده
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();

            $table->unique(['scope_type', 'scope_key'], 'dashboard_workbench_scope_unique');
        });
    }

    public function down(): void
    {
        // This migration adopts pre-existing tables/columns when present.
        // Without a persisted ownership ledger, rollback cannot distinguish
        // objects created here from objects that already contained user data.
        // Keep the additive schema in place rather than risk deleting existing data.
    }
};
