<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

class StorageVolume extends Model
{
    protected $attributes = [
        'used_bytes' => 0,
        'object_count' => 0,
    ];

    protected $fillable = [
        'drive_key', 'name', 'provider', 'driver', 'region', 'endpoint', 'bucket',
        'credentials', 'capacity_bytes', 'used_bytes', 'object_count', 'file_limit', 'max_file_bytes',
        'priority', 'is_active', 'status', 'last_checked_at', 'last_success_at',
        'capabilities', 'metadata',
    ];

    protected function casts(): array
    {
        return [
            'credentials' => 'encrypted:array',
            'capabilities' => 'array',
            'metadata' => 'array',
            'capacity_bytes' => 'integer',
            'used_bytes' => 'integer',
            'object_count' => 'integer',
            'file_limit' => 'integer',
            'max_file_bytes' => 'integer',
            'priority' => 'integer',
            'is_active' => 'boolean',
            'last_checked_at' => 'datetime',
            'last_success_at' => 'datetime',
        ];
    }


    /**
     * Stable identity for one physical S3 bucket. Logical volume rows pointing
     * at the same endpoint and bucket must never be treated as independent
     * capacity or write targets.
     */
    public function physicalConnectionKey(): string
    {
        if (! in_array($this->driver, ['s3', 'filesir'], true) || ! filled($this->endpoint)) {
            return 'volume:'.$this->getKey();
        }

        $endpoint = strtolower(rtrim(trim((string) $this->endpoint), '/'));
        if ($this->driver === 'filesir') {
            $token = trim((string) data_get($this->credentials, 'api_key', ''));
            if ($token === '') return 'volume:'.$this->getKey();

            // Files.ir quota belongs to the account, not an individual workspace.
            // Avoid counting one account multiple times when it has several workspace rows.
            return hash('sha256', $this->driver."\0".$endpoint."\0".hash('sha256', $token));
        }

        if (! filled($this->bucket)) return 'volume:'.$this->getKey();
        $bucket = strtolower(trim((string) $this->bucket));

        return hash('sha256', $this->driver."\0".$endpoint."\0".$bucket);
    }

    /**
     * Collapse legacy duplicate registrations without deleting or mutating
     * records. Prefer the active, healthy row with the strongest verified
     * capability set, then the most recently successful check and priority.
     */
    public static function uniquePhysicalConnections(Collection $volumes): Collection
    {
        return $volumes
            ->groupBy(fn (self $volume): string => $volume->physicalConnectionKey())
            ->map(function (Collection $group): self {
                return $group->sort(function (self $a, self $b): int {
                    $aScore = [
                        $a->is_active ? 0 : 1,
                        $a->status === 'healthy' ? 0 : 1,
                        -count(array_filter((array) $a->capabilities)),
                        -($a->last_success_at?->getTimestamp() ?? 0),
                        (int) $a->priority,
                        (int) $a->id,
                    ];
                    $bScore = [
                        $b->is_active ? 0 : 1,
                        $b->status === 'healthy' ? 0 : 1,
                        -count(array_filter((array) $b->capabilities)),
                        -($b->last_success_at?->getTimestamp() ?? 0),
                        (int) $b->priority,
                        (int) $b->id,
                    ];

                    return $aScore <=> $bScore;
                })->first();
            })
            ->values();
    }

    public function files(): HasMany
    {
        return $this->hasMany(StorageManagedFile::class)->where('status', '!=', 'deleted');
    }

    public function allFiles(): HasMany
    {
        return $this->hasMany(StorageManagedFile::class);
    }

    public function getFreeBytesAttribute(): ?int
    {
        return $this->capacity_bytes === null ? null : max(0, $this->capacity_bytes - $this->used_bytes);
    }
}