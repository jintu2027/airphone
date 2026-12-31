<?php

return [
    'secret_key' => env('STRIPE_SECRET_KEY', ''),
    'webhook_secret' => env('STRIPE_WEBHOOK_SECRET', ''),
    'success_url' => env('STRIPE_SUCCESS_URL', ''),
    'cancel_url' => env('STRIPE_CANCEL_URL', ''),
    'webhook_tolerance_seconds' => (int) env('STRIPE_WEBHOOK_TOLERANCE_SECONDS', 300),
];
