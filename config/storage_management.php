<?php

return [
    'arvan' => [
        // Separate Arvan Object Storage Management API machine-user key (not an S3 access key).
        'management_api_key' => env('FARAST_ARVAN_MANAGEMENT_API_KEY'),
        'management_api_base_url' => 'https://storage.arvanapis.ir/v1',
        // Free-tier safety ceiling by default; raise only after upgrading and verifying the Arvan plan.
        'knowledge_capacity_bytes' => max(1, (int) env('FARAST_ARVAN_KNOWLEDGE_CAPACITY_BYTES', 4_500_000_000)),
    ],
    'knowledge' => [
        // Conservative FARAST safety budgets, not claims about Arvan's measured plan quota.
        // Increase only after checking the current provider dashboard and account billing.
        'publication_budget' => [
            'max_bundle_bytes' => max(1, (int) env('FARAST_KNOWLEDGE_MAX_BUNDLE_BYTES', 8 * 1024 * 1024)),
            'max_monthly_bytes' => max(1, (int) env('FARAST_KNOWLEDGE_MAX_MONTHLY_BYTES', 2 * 1024 * 1024 * 1024)),
            'max_monthly_objects' => max(1, (int) env('FARAST_KNOWLEDGE_MAX_MONTHLY_OBJECTS', 5000)),
        ],
        // Host-local cache stores ciphertext only; it is disposable and never replaces Arvan or SQL.
        'local_cache' => [
            'directory' => storage_path('framework/cache/farast-knowledge-cache'),
            'max_bytes' => max(1, (int) env('FARAST_KNOWLEDGE_LOCAL_CACHE_MAX_BYTES', 134217728)),
            'ttl_seconds' => max(300, min(604800, (int) env('FARAST_KNOWLEDGE_LOCAL_CACHE_TTL_SECONDS', 86400))),
        ],
        // Independent 32-byte key encoded as exactly 64 hexadecimal characters.
        // Keep it only in the local/host environment, never in Git or the database.
        'encryption_key' => env('FARAST_KNOWLEDGE_ENCRYPTION_KEY'),
    ],
    'backup' => [
        // Generate with: php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
        // Keep this secret outside the database and outside the backup destination.
        'encryption_key' => env('FARAST_BACKUP_ENCRYPTION_KEY'),
        'enable_iran_replica' => filter_var(env('FARAST_ENABLE_IRAN_BACKUP', false), FILTER_VALIDATE_BOOLEAN),
        // Full weekly snapshots read every managed source object; keep metered Iran primary excluded until incremental backup is implemented.
        'allow_iran_primary_full_source_reads' => filter_var(env('FARAST_BACKUP_ALLOW_IRAN_PRIMARY_FULL_READS', false), FILTER_VALIDATE_BOOLEAN),
        // Other remote S3 and Files.ir sources may incur transfer cost; block unbudgeted full reads until incremental backup is enabled.
        'allow_unbudgeted_remote_full_source_reads' => filter_var(env('FARAST_BACKUP_ALLOW_UNBUDGETED_REMOTE_FULL_READS', false), FILTER_VALIDATE_BOOLEAN),
        // Keep only the newest verified full snapshot per destination/type by default.
        'keep_latest' => max(1, min(10, (int) env('FARAST_BACKUP_KEEP_LATEST', 1))),
    ],
    'filesir' => [
        'upload_timeout' => max(60, min(3600, (int) env('FARAST_FILESIR_UPLOAD_TIMEOUT', 1800))),
        'transfer_timeout' => max(60, min(3600, (int) env('FARAST_FILESIR_TRANSFER_TIMEOUT', 1800))),
    ],
    'health' => [
        'connect_timeout' => (int) env('FARAST_STORAGE_CONNECT_TIMEOUT', 8),
        'request_timeout' => (int) env('FARAST_STORAGE_REQUEST_TIMEOUT', 300),
    ],
];