<?php

return [
    'defaults' => [
        'guard' => env('AUTH_GUARD', 'web'),
        'passwords' => env('AUTH_PASSWORD_BROKER', 'admin_users'),
    ],
    'guards' => [
        'web' => [
            'driver' => 'session',
            'provider' => 'admin_users',
        ],
        'api' => [
            'driver' => 'sanctum',
            'provider' => 'admin_users',
        ],
    ],
    'providers' => [
        'admin_users' => [
            'driver' => 'eloquent',
            'model' => App\\Models\\AdminUser::class,
        ],
    ],
    'passwords' => [
        'admin_users' => [
            'provider' => 'admin_users',
            'table' => 'password_reset_tokens',
            'expire' => 60,
            'throttle' => 60,
        ],
    ],
    'password_timeout' => 10800,
];
