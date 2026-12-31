<?php

use App\Http\Controllers\Api\AdminAuthController;
use App\Http\Controllers\Api\TenantController;
use Illuminate\Support\Facades\Route;

Route::get('/health', function () {
    return response()->json([
        'service' => 'airphone-api',
        'framework' => 'laravel-12',
        'status' => 'ok',
    ]);
});

Route::prefix('admin/auth')->group(function (): void {
    Route::post('/login', [AdminAuthController::class, 'login'])->middleware('throttle:admin-login');
    Route::post('/login/mfa', [AdminAuthController::class, 'verifyMfa'])->middleware('throttle:admin-mfa');

    Route::middleware('auth:sanctum')->group(function (): void {
        Route::get('/me', [AdminAuthController::class, 'me']);
        Route::post('/logout', [AdminAuthController::class, 'logout']);
        Route::post('/mfa/setup', [AdminAuthController::class, 'setupMfa'])->middleware('throttle:admin-mfa-setup');
        Route::post('/mfa/confirm', [AdminAuthController::class, 'confirmMfa'])->middleware('throttle:admin-mfa-setup');
        Route::post('/mfa/disable', [AdminAuthController::class, 'disableMfa'])->middleware('throttle:admin-mfa-setup');
    });
});

Route::middleware('auth:sanctum')->prefix('admin')->group(function (): void {
    Route::get('/tenants', [TenantController::class, 'index'])->middleware('permission:tenants.view');
    Route::post('/tenants', [TenantController::class, 'store'])->middleware('super-admin');
});
