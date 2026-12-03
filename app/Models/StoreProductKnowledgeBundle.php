<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StoreProductKnowledgeBundle extends Model
{
    protected $fillable = [
        'product_id',
        'bundle_version',
        'schema_version',
        'source_fingerprint',
        'payload_sha256',
        'storage_managed_file_id',
        'size_bytes',
        'status',
        'metadata_json',
        'published_at',
    ];

    protected $casts = [
        'bundle_version' => 'integer',
        'schema_version' => 'integer',
        'size_bytes' => 'integer',
        'metadata_json' => 'array',
        'published_at' => 'datetime',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(StoreProduct::class, 'product_id');
    }

    public function managedFile(): BelongsTo
    {
        return $this->belongsTo(StorageManagedFile::class, 'storage_managed_file_id');
    }
}
