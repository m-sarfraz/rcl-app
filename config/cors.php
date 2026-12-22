<?php

return [
    'paths'                    => ['api/*'],
    'allowed_methods'          => ['*'],
    // The app sends Bearer tokens, not cookies, so '*' is safe; narrow it with CORS_ALLOWED_ORIGINS=https://a.com,https://b.com
    'allowed_origins'          => array_filter(array_map('trim', explode(',', env('CORS_ALLOWED_ORIGINS', '*')))),
    'allowed_origins_patterns' => [],
    'allowed_headers'          => ['*'],
    'exposed_headers'          => [],
    'max_age'                  => 3600,
    'supports_credentials'     => false,
];
