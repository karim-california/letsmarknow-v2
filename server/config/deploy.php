<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Self-update deploy endpoint
    |--------------------------------------------------------------------------
    |
    | Matches the wp-exam auto-deploy contract: first upload is manual
    | (cPanel File Manager extract, including the bootstrap deploy-auth
    | hash), after that POST /api/v1/system/self-update extracts a flat
    | deploy zip in place. The plaintext token lives only in the local
    | .env (LMN_DEPLOY_TOKEN); the server stores only its SHA-256 hash
    | in storage/app/deploy-auth.json, outside the public document root.
    |
    */

    // Server root the flat zip extracts over. Null = Laravel base path.
    // Tests override this with a temp directory.
    'root' => env('LMN_DEPLOY_ROOT'),

    // Path to deploy-auth.json. Null = storage/app/deploy-auth.json.
    'auth_file' => env('LMN_DEPLOY_AUTH_FILE'),

    // 100 MB. The Laravel deploy zip is about 19 MB.
    'max_zip_bytes' => 100 * 1024 * 1024,

    // Run "php artisan migrate --force" after extracting. Tests may
    // disable this; production must keep it on.
    'run_migrations' => env('LMN_DEPLOY_RUN_MIGRATIONS', true),
];
