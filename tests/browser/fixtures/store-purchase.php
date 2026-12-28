<?php

use App\Models\StoreCategory;
use App\Models\StoreCoupon;
use App\Models\StoreProduct;
use App\Models\StoreProductFile;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$root = dirname(__DIR__, 3);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->environment('testing') || config('database.default') !== 'sqlite'
    || config('filesystems.disks.private.driver') !== 'local') {
    throw new RuntimeException('This fixture requires the isolated SQLite test application with local storage.');
}

$key = Str::lower(Str::random(12));
$password = Str::random(28);
$mobile = '0919'.random_int(1000000, 9999999);
$slug = 'store-browser-'.$key;
$code = strtoupper('BUY'.$key);
$contents = 'FARAST purchase '.$key;
$path = 'browser-tests/'.$slug.'.txt';
Storage::disk('private')->put($path, $contents);

DB::transaction(function () use ($slug, $code, $mobile, $password, $contents, $path) {
    $user = User::create([
        'mobile' => $mobile, 'name' => 'خریدار آزمایشی', 'password' => $password, 'is_verified' => true,
    ]);
    Wallet::create(['user_id' => $user->id, 'balance_rials' => 500000]);
    $category = StoreCategory::create(['name' => 'خرید آزمایشی', 'slug' => $slug, 'is_active' => true]);
    $product = StoreProduct::create([
        'category_id' => $category->id, 'title' => 'راهنمای مطالعه <نمونه> و تمرین',
        'slug' => $slug, 'sku' => strtoupper($slug), 'type' => 'digital_file',
        'price_rials' => 50000, 'status' => 'published', 'published_at' => now()->subMinute(),
    ]);
    StoreProductFile::create([
        'product_id' => $product->id, 'purpose' => 'product_download', 'version' => '1.0',
        'disk' => 'private', 'path' => $path, 'original_name' => 'راهنمای مطالعه.txt',
        'mime' => 'text/plain', 'size_bytes' => strlen($contents), 'sha256' => hash('sha256', $contents),
        'is_primary' => true, 'is_active' => true, 'scan_status' => 'clean',
    ]);
    StoreCoupon::create([
        'code' => $code, 'type' => 'percent', 'value' => 10, 'max_uses' => 1,
        'min_subtotal_rials' => 90000, 'is_active' => true,
    ]);
});

echo json_encode(compact('mobile', 'password', 'slug', 'contents', 'code'), JSON_THROW_ON_ERROR);
