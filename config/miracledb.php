<?php

declare(strict_types=1);

return [
    'connection' => [
        'host' => env('MIRACLEDB_HOST', '127.0.0.1'),
        'port' => (int) env('MIRACLEDB_PORT', 5432),
        'database' => env('MIRACLEDB_DATABASE', 'miracledb'),
        'user' => env('MIRACLEDB_USER', 'miracle'),
        'password' => env('MIRACLEDB_PASSWORD'),
        'ssl_mode' => env('MIRACLEDB_SSL_MODE'),
        'ssl_root_cert' => env('MIRACLEDB_SSL_ROOT_CERT'),
    ],

    'schema' => [
        'binary' => env('MIRACLEDB_BINARY', 'miracledb'),
        'cwd' => env('MIRACLEDB_CWD'),
        'current' => env('MIRACLEDB_SCHEMA_CURRENT'),
        'catalog' => env('MIRACLEDB_SCHEMA_CATALOG', base_path('database/miracledb.catalog.yaml')),
        'desired' => env('MIRACLEDB_SCHEMA_DESIRED', base_path('database/schema.miracledb')),
        'output' => env('MIRACLEDB_SCHEMA_OUTPUT'),
        'data' => env('MIRACLEDB_DATA', base_path('storage/miracledb/wal.log')),
        'key-file' => env('MIRACLEDB_KEY_FILE'),
        'audit-file' => env('MIRACLEDB_SCHEMA_AUDIT_FILE'),

        'hybrid' => [
            'enabled' => env('MIRACLEDB_SCHEMA_HYBRID', false),
            'connection' => env('MIRACLEDB_SCHEMA_HYBRID_CONNECTION'),
            'schema' => env('MIRACLEDB_SCHEMA_HYBRID_SCHEMA', base_path('database/schema.miracledb')),
            'lock' => env('MIRACLEDB_SCHEMA_HYBRID_LOCK', base_path('database/schema.miracledb.lock')),
            'allow_backfill' => env('MIRACLEDB_SCHEMA_HYBRID_ALLOW_BACKFILL', false),
            'allow_destructive' => env('MIRACLEDB_SCHEMA_HYBRID_ALLOW_DESTRUCTIVE', false),
            'allow_offline' => env('MIRACLEDB_SCHEMA_HYBRID_ALLOW_OFFLINE', false),
            'data' => env('MIRACLEDB_SCHEMA_HYBRID_DATA'),
            'key-file' => env('MIRACLEDB_SCHEMA_HYBRID_KEY_FILE'),
            'as-user' => env('MIRACLEDB_SCHEMA_HYBRID_AS_USER'),
            'audit-file' => env('MIRACLEDB_SCHEMA_HYBRID_AUDIT_FILE'),
            'on_error' => env('MIRACLEDB_SCHEMA_HYBRID_ON_ERROR', 'fail'),
        ],
    ],
];
