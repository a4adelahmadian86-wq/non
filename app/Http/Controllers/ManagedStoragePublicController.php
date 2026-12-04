<?php

namespace App\Http\Controllers;

use App\Models\StorageManagedFile;
use App\Services\Storage\StorageManager;
use Symfony\Component\HttpFoundation\Response;

class ManagedStoragePublicController extends Controller
{
    public function show(StorageManagedFile $file, StorageManager $storage): Response
    {
        abort_unless($file->visibility === 'public', 404);

        $isProductAsset = $file->product_id !== null
            || str_contains(strtolower((string) $file->source_module), 'product')
            || in_array(strtolower((string) $file->source_module), ['products', 'store-cover'], true)
            || in_array((string) $file->source_type, [
                \App\Models\StoreProduct::class,
                \App\Models\StoreProductImage::class,
            ], true);
        $foreignProductAsset = $isProductAsset
            && $file->classification === 'non_critical'
            && $file->drive_key === 'foreign_primary';
        $legacyLocalProduct = $isProductAsset
            && $file->drive_key === 'iran_primary'
            && $file->storage_volume_id === null
            && in_array($file->status, ['pending_transfer', 'transfer_error'], true)
            && data_get($file->metadata, 'disk') === 'private';
        abort_unless($foreignProductAsset || $legacyLocalProduct, 404);
        abort_unless(in_array($file->status, ['active', 'pending_transfer', 'transfer_error'], true), 404);
        abort_unless(in_array(strtolower((string) $file->mime), ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true), 404);

        $disk = (string) data_get(
            $file->metadata,
            'disk',
            $file->storage_volume_id ? 'storage_volume:'.$file->storage_volume_id : 'private'
        );
        abort_unless($storage->exists($disk, $file->file_key), 404);

        $contents = $storage->get($disk, $file->file_key);
        $etag = '"'.(string) ($file->checksum ?: hash('sha256', $contents)).'"';

        return response($contents, 200, [
            'Content-Type' => strtolower((string) $file->mime),
            'Content-Length' => (string) strlen($contents),
            'Content-Disposition' => 'inline; filename="asset-'.$file->id.'"',
            'Cache-Control' => 'public, max-age=3600, stale-while-revalidate=86400',
            'ETag' => $etag,
            'X-Content-Type-Options' => 'nosniff',
            'Cross-Origin-Resource-Policy' => 'cross-origin',
        ]);
    }
}
