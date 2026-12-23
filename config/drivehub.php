<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Runtime Installation State & Database Override
    |--------------------------------------------------------------------------
    |
    | When AST DriveHub is configured through the web Setup Wizard or IT
    | database settings, the encrypted connection config and install lock
    | are persisted inside storage/app/private so configuration caching
    | and container rebuilds do not require editing .env.
    |
    */

    'installation_path' => env('DRIVEHUB_INSTALLATION_PATH', storage_path('app/private/installation.json')),

    'default_sqlite_path' => env('DRIVEHUB_DEFAULT_SQLITE_PATH', storage_path('app/private/drivehub.sqlite')),

    'allow_runtime_database_override' => filter_var(
        env('DRIVEHUB_RUNTIME_DATABASE_OVERRIDE', true),
        FILTER_VALIDATE_BOOLEAN,
    ),

    'enforce_setup_gate' => filter_var(
        env('DRIVEHUB_ENFORCE_SETUP_GATE', true),
        FILTER_VALIDATE_BOOLEAN,
    ),
];
