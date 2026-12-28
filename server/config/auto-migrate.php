<?php

return [
    // First-install safety net: pending migrations (plus the idempotent
    // plans/flags seeder) run automatically on the first HTTP request, so
    // the cPanel zip needs no Terminal "php artisan migrate" step. Set
    // AUTO_MIGRATE=false to turn it off.
    'enabled' => env('AUTO_MIGRATE', true),

    // Flag + lock live in storage/app (preserved across self-updates, so a
    // new migration file changes the hash and triggers one more run).
    'flag_path' => env('AUTO_MIGRATE_FLAG_PATH', storage_path('app/.auto-migrated.json')),
    'lock_path' => env('AUTO_MIGRATE_LOCK_PATH', storage_path('app/.auto-migrate.lock')),
    'migrations_path' => database_path('migrations'),
];
