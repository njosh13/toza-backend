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
