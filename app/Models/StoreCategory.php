<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

class StoreCategory extends Model
{
    protected $fillable = ['parent_id','name','slug','description','icon','cover_path','seo_title','seo_description','is_active','sort_order'];
    protected $casts = ['is_active'=>'boolean','sort_order'=>'integer'];

    protected static function booted(): void
    {
        // Published products must always belong to an active category. The publish
        // and move paths are validated in AdminStoreController; this closes the
        // remaining path where the category itself is deactivated underneath them.
        static::updating(function (self $category): void {
            if (! $category->isDirty('is_active') || $category->is_active) {
                return;
            }

            if ($category->products()->published()->exists()) {
                throw ValidationException::withMessages([
                    'is_active' => 'این دسته‌بندی محصول منتشرشده دارد؛ پیش از غیرفعال‌سازی، محصولات را به دسته‌ای فعال منتقل یا از انتشار خارج کنید.',
                ]);
            }
        });
    }

    public function parent(): BelongsTo { return $this->belongsTo(self::class, 'parent_id'); }
    public function children(): HasMany { return $this->hasMany(self::class, 'parent_id')->orderBy('sort_order'); }
    public function products(): HasMany { return $this->hasMany(StoreProduct::class, 'category_id'); }
}
