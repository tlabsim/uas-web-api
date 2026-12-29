<?php

return [

    'paths' => [
        'api/*',
        'sanctum/csrf-cookie',
    ],

    'allowed_methods' => ['*'],

    'allowed_origins' => array_values(array_filter(array_map('trim', explode(',',
        env('WEB_ALLOWED_ORIGINS', env('APP_ENV') === 'local'
            ? 'http://web.nstu.local,http://dashboard.nstu.local,https://dashboard.nstu.local,http://profiles.nstu.local,https://profiles.nstu.local,http://entities.nstu.local'
            : 'https://nstu.edu.bd,https://www.nstu.edu.bd,https://profiles.nstu.edu.bd,https://dashboard.nstu.edu.bd,https://dashboards.nstu.edu.bd,https://entities.nstu.edu.bd')
    )))),

    'allowed_origins_patterns' => [],

    'allowed_headers' => [
        'Content-Type',
        'X-Webclient-Secret',
        'Authorization',
        'Accept',
        'Origin',
        'X-Requested-With',
    ],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => true,

];
