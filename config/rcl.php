<?php

/*
|--------------------------------------------------------------------------
| RCL application settings
|--------------------------------------------------------------------------
| Everything deployment-specific lives in .env; these are the defaults.
*/

return [

    /* Seeded super admin. Change the password in .env, not in code. */
    'super_admin' => [
        'email'    => env('SUPER_ADMIN_EMAIL', 'sarfraz@gmail.com'),
        'password' => env('SUPER_ADMIN_PASSWORD'), // never in code: set it in .env
        'name'     => env('SUPER_ADMIN_NAME', 'Sarfraz'),
    ],

    /* App API tokens. Renewed on use when fewer than `renew_days` remain. */
    'tokens' => [
        'lifetime_days' => (int) env('APP_TOKEN_DAYS', 30),
        'renew_days'    => (int) env('APP_TOKEN_RENEW_DAYS', 10),
    ],

    /*
     | Oldest app build allowed to call authenticated endpoints. Older builds
     | get HTTP 426 with an "update the app" message instead of failing oddly.
     */
    'min_app_version' => env('MIN_APP_VERSION', '1.1.0'),
    'app_download_url' => env('APP_DOWNLOAD_URL', ''),

    /* Password reset by emailed code. */
    'reset_code' => [
        'ttl_minutes'  => 10,
        'max_attempts' => 5,
    ],

    /*
     | Google sign-in: every OAuth client ID the app may present (Android,
     | iOS, web), comma separated. Empty = Google sign-in switched off.
     */
    'google_client_ids' => array_values(array_filter(array_map('trim',
        explode(',', (string) env('GOOGLE_CLIENT_IDS', ''))
    ))),

    'activity_log_days' => (int) env('ACTIVITY_LOG_DAYS', 365),
];
