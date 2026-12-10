<?php

return [
    'arvan' => [
        // Separate Arvan Object Storage Management API machine-user key (not an S3 access key).
        'management_api_key' => env('FARAST_ARVAN_MANAGEMENT_API_KEY'),
        'management_api_base_url' => 'https://storage.arvanapis.ir/v1',
    ],
    'knowledge' => [
        // Conservative FARAST safety budgets, not claims about Arvan's measured plan quota.
        // Increase only after checking the current provider dashboard and account billing.
        'publication_budget' => [
            'max_bundle_bytes' => max(1, (int) env('FARAST_KNOWLEDGE_MAX_BUNDLE_BYTES', 8 * 1024 * 1024)),
            'max_monthly_bytes' => max(1, (int) env('FARAST_KNOWLEDGE_MAX_MONTHLY_BYTES', 2 * 1024 * 1024 * 1024)),
            'max_monthly_objects' => max(1, (int) env('FARAST_KNOWLEDGE_MAX_MONTHLY_OBJECTS', 5000)),
        ],
        // Independent 32-byte key encoded as exactly 64 hexadecimal characters.
        // Keep it only in the local/host environment, never in Git or the database.
        'encryption_key' => env('FARAST_KNOWLEDGE_ENCRYPTION_KEY'),
    ],
    'backup' => [
        // Keep this secret outside the database and outside the backup destination.
        'encryption_key' => env('FARAST_BACKUP_ENCRYPTION_KEY'),
        'enable_iran_replica' => filter_var(env('FARAST_ENABLE_IRAN_BACKUP', false), FILTER_VALIDATE_BOOLEAN),
        'allow_iran_primary_full_source_reads' => filter_var(env('FARAST_BACKUP_ALLOW_IRAN_PRIMARY_FULL_READS', false), FILTER_VALIDATE_BOOLEAN),
        'allow_unbudgeted_remote_full_source_reads' => filter_var(env('FARAST_BACKUP_ALLOW_UNBUDGETED_REMOTE_FULL_READS', false), FILTER_VALIDATE_BOOLEAN),
        'keep_latest' => max(1, min(10, (int) env('FARAST_BACKUP_KEEP_LATEST', 1))),
        // Incremental format remains disabled until a private Tigris bucket is configured and restore-tested.
        'use_incremental_format' => filter_var(env('FARAST_BACKUP_INCREMENTAL', false), FILTER_VALIDATE_BOOLEAN),
        'allow_legacy_full_external_backups' => filter_var(env('FARAST_BACKUP_ALLOW_LEGACY_FULL_EXTERNAL', false), FILTER_VALIDATE_BOOLEAN),
        'max_iran_source_read_bytes_per_run' => max(1, (int) env('FARAST_BACKUP_IRAN_READ_PER_RUN', 1073741824)),
        'max_iran_source_read_bytes_per_month' => max(1, (int) env('FARAST_BACKUP_IRAN_READ_PER_MONTH', 5368709120)),
        'orphan_grace_days' => max(14, (int) env('FARAST_BACKUP_ORPHAN_GRACE_DAYS', 35)),
        'max_target_storage_bytes' => max(1, (int) env('FARAST_BACKUP_TARGET_MAX_BYTES', 4294967296)),
        'max_class_a_ops_per_month' => max(1, (int) env('FARAST_BACKUP_MAX_CLASS_A_OPS', 8000)),
        'max_class_b_ops_per_month' => max(1, (int) env('FARAST_BACKUP_MAX_CLASS_B_OPS', 80000)),
        'max_iran_ops_per_month' => max(1, (int) env('FARAST_BACKUP_IRAN_MAX_OPS', 7000)),
    ],
    'health' => [
        'connect_timeout' => (int) env('FARAST_STORAGE_CONNECT_TIMEOUT', 8),
        'request_timeout' => (int) env('FARAST_STORAGE_REQUEST_TIMEOUT', 300),
    ],
];