<?php

declare(strict_types=1);

return [

    // Every legal deadline is counted in Nairobi calendar days, in one place:
    // App\Support\OrderCalendar. app.timezone stays UTC.
    'timezone' => env('TOZA_TIMEZONE', 'Africa/Nairobi'),

    // Origins allowed by CORS (with credentials), comma-separated.
    'frontend_origins' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('FRONTEND_ORIGINS', 'http://localhost:3000')),
    ))),
    'logos' => [
        'disk' => env('LOGO_DISK', 'local'),
        'directory' => trim((string) env('LOGO_DIRECTORY', 'logos'), '/'),
    ],

        /*
    |--------------------------------------------------------------------------
    | Taxation vouchers
    |--------------------------------------------------------------------------
    | Scanned vouchers and receipts are kept on this private disk and served only
    | through the API to signed-in users who can see the case. Type and size are
    | checked from the file itself. Set VOUCHER_SCANNER=clamav (and the clamd
    | address) to scan every upload; if clamd is then unreachable, uploads are
    | refused (503), never let through.
    */
    'vouchers' => [
        'disk' => env('VOUCHER_DISK', 'local'),
        'directory' => trim((string) env('VOUCHER_DIRECTORY', 'vouchers'), '/'),
        'max_kb' => (int) env('VOUCHER_MAX_KB', 5120),
        'scanner' => env('VOUCHER_SCANNER', 'none'),
        'clamav_address' => env('CLAMAV_ADDRESS', 'tcp://clamav:3310'),
    ],

    // Seed demo firm/users/matters in production too (staging only).
    'demo_seed' => (bool) env('DEMO_SEED', false),

        /*
    |--------------------------------------------------------------------------
    | Frontend URL
    |--------------------------------------------------------------------------
    |
    | Where "Open in Toza" links in reminder emails point (the SPA's own address,
    | e.g. "https://toza.invation-craft.org"). Defaults to the first CORS origin.
    */
    'frontend_url' => env('FRONTEND_URL') ?: (explode(',', (string) env('FRONTEND_ORIGINS', 'http://localhost:3000'))[0] ?? null),
];
