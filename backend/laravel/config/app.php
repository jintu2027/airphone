<?php

return [
    'name' => env('APP_NAME', 'Airphone'),
    'env' => env('APP_ENV', 'production'),
    'debug' => (bool) env('APP_DEBUG', false),
    'url' => env('APP_URL', 'http://localhost'),
    'admin_allowed_origins' => env('ADMIN_ALLOWED_ORIGINS', ''),
    'admin_allow_bearer_tokens' => env('ADMIN_ALLOW_BEARER_TOKENS', false),
    'admin_mfa_required' => env('ADMIN_MFA_REQUIRED', true),
    'timezone' => 'UTC',
    'locale' => 'zh_CN',
    'fallback_locale' => 'en',
    'faker_locale' => 'en_US',
    'key' => env('APP_KEY'),
    'bot_token_encryption_key' => env('APP_ENCRYPTION_KEY'),
    'cipher' => 'AES-256-CBC',
    'previous_keys' => array_filter(explode(',', (string) env('APP_PREVIOUS_KEYS', ''))),
    'maintenance' => [
        'driver' => env('APP_MAINTENANCE_DRIVER', 'file'),
        'store' => env('APP_MAINTENANCE_STORE', 'database'),
    ],
];
