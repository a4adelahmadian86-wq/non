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
        $iranProductPublicAsset = $file->visibility === 'public'
            && $file->drive_key === 'iran_product_primary';
        $foreignPublicAsset = $file->classification === 'non_critical'
            && $file->drive_key === 'foreign_primary';
        $legacyVolume = $file->volume;
        $legacyEndpointHost = strtolower((string) parse_url((string) ($legacyVolume?->endpoint ?? ''), PHP_URL_HOST));
        $legacyVolumeIsArvan = str_contains(strtolower((string) ($legacyVolume?->provider ?? '')), 'arvan')
            || $legacyEndpointHost === 'arvanstorage.ir'
            || str_ends_with($legacyEndpointHost, '.arvanstorage.ir');
        $legacyLocationIsSafe = $file->storage_volume_id === null
            ? data_get($file->metadata, 'disk') === 'private'
            : ($legacyVolume !== null
                && ! $legacyVolumeIsArvan
                && (strtolower((string) $legacyVolume->driver) === 'local' || $legacyEndpointHost !== ''));
        $legacyNonArvanProduct = $isProductAsset
            && $file->drive_key === 'iran_primary'
            && $legacyLocationIsSafe
            && in_array($file->status, ['active', 'pending_transfer', 'transfer_error'], true);
        abort_unless($iranProductPublicAsset || $foreignPublicAsset || $legacyNonArvanProduct, 404);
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
