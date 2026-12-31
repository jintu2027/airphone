<?php

use Illuminate\\Support\\Facades\\Route;

Route::get('/health', function () {
    return response()->json([
        'service' => 'airphone-api',
        'framework' => 'laravel-12',
        'status' => 'ok',
    ]);
});
