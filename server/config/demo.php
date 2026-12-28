<?php

return [
    // Default demo account for easy first login (Alice, 28-Dec-26). Seeded
    // idempotently by DemoUserSeeder during auto-migrate seeding, and the
    // login page is prefilled with these credentials while enabled.
    //
    // SECURITY: this is a PUBLIC default login - anyone who opens the site
    // can sign in as the demo user. Change its password (seeding never
    // resets it) or set DEMO_USER_ENABLED=false before real users arrive.
    'enabled' => env('DEMO_USER_ENABLED', true),
    'name' => env('DEMO_USER_NAME', 'Demo User'),
    'email' => env('DEMO_USER_EMAIL', 'demo@riseup-asia.co'),
    'password' => env('DEMO_USER_PASSWORD', 'LetsMarkNow@123'),
];
