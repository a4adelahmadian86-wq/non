<?php

return [
    'backup' => [
        // Generate with: php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
        // Keep this secret outside the database and outside the backup destination.
        'encryption_key' => env('FARAST_BACKUP_ENCRYPTION_KEY'),
        'enable_iran_replica' => filter_var(env('FARAST_ENABLE_IRAN_BACKUP', false), FILTER_VALIDATE_BOOLEAN),
        // Keep full-snapshot reads from Iran disabled. The v3 incremental writer has separate byte and operation budgets.
        'allow_iran_primary_full_source_reads' => filter_var(env('FARAST_BACKUP_ALLOW_IRAN_PRIMARY_FULL_READS', false), FILTER_VALIDATE_BOOLEAN),
        'allow_unbudgeted_remote_full_source_reads' => filter_var(env('FARAST_BACKUP_ALLOW_UNBUDGETED_REMOTE_FULL_READS', false), FILTER_VALIDATE_BOOLEAN),
        // Keep only the newest verified snapshot per destination/type by default.
        'keep_latest' => max(1, min(10, (int) env('FARAST_BACKUP_KEEP_LATEST', 1))),
        'use_incremental_format' => filter_var(env('FARAST_BACKUP_INCREMENTAL', false), FILTER_VALIDATE_BOOLEAN),
        'allow_legacy_full_external_backups' => filter_var(env('FARAST_BACKUP_ALLOW_LEGACY_FULL_EXTERNAL', false), FILTER_VALIDATE_BOOLEAN),
        'max_iran_source_read_bytes_per_run' => max(1, (int) env('FARAST_BACKUP_IRAN_READ_PER_RUN', 4294967296)),
        'max_iran_source_read_bytes_per_run' => max(1, (int) env('FARAST_BACKUP_IRAN_READ_PER_RUN', 1073741824)),
        'max_iran_source_read_bytes_per_month' => max(1, (int) env('FARAST_BACKUP_IRAN_READ_PER_MONTH', 5368709120)),
        'orphan_grace_days' => max(14, (int) env('FARAST_BACKUP_ORPHAN_GRACE_DAYS', 35)),
        'max_target_storage_bytes_backblaze' => max(1, (int) env('FARAST_BACKUP_BACKBLAZE_MAX_BYTES', 9000000000)),
        'max_target_egress_bytes_per_month' => max(1, (int) env('FARAST_BACKUP_TARGET_EGRESS_PER_MONTH', 20000000000)),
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