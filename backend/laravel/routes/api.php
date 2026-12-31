<?php

use App\Http\Controllers\Api\AdminAuthController;
use App\Http\Controllers\Api\AdminAuditController;
use App\Http\Controllers\Api\LedgerAdjustmentController;
use App\Http\Controllers\Api\AdminUserController;
use App\Http\Controllers\Api\AdminRoleController;
use App\Http\Controllers\Api\OperationsController;
use App\Http\Controllers\Api\TelegramBotController;
use App\Http\Controllers\Api\TelegramGroupController;
use App\Http\Controllers\Api\TelegramModerationController;
use App\Http\Controllers\Api\TelegramOutboxController;
use App\Http\Controllers\Api\TelegramGroupMemberController;
use App\Http\Controllers\Api\ServiceBillingController;
use App\Http\Controllers\Api\ServicePlanController;
use App\Http\Controllers\Api\ServicePaymentController;
use App\Http\Controllers\Api\StripeWebhookController;
use App\Http\Controllers\Api\TenantController;
use App\Http\Controllers\Api\TelegramWebhookController;
use Illuminate\Support\Facades\Route;

Route::post('/telegram/webhook/{pathSecret}', TelegramWebhookController::class)->where('pathSecret', '[a-f0-9]{48}');
Route::post('/payments/stripe/webhook', StripeWebhookController::class)->middleware('throttle:stripe-webhook');

Route::get('/health', function () {
    return response()->json([
        'service' => 'airphone-api',
        'framework' => 'laravel-12',
        'status' => 'ok',
    ]);
});

Route::prefix('admin/auth')->middleware('admin.origin')->group(function (): void {
    Route::post('/login', [AdminAuthController::class, 'login'])->middleware('throttle:admin-login');
    Route::post('/login/mfa', [AdminAuthController::class, 'verifyMfa'])->middleware('throttle:admin-mfa');

    Route::middleware(['admin.auth', 'admin.mfa'])->group(function (): void {
        Route::get('/me', [AdminAuthController::class, 'me']);
        Route::post('/logout', [AdminAuthController::class, 'logout']);
        Route::post('/mfa/setup', [AdminAuthController::class, 'setupMfa'])->middleware('throttle:admin-mfa-setup');
        Route::post('/mfa/confirm', [AdminAuthController::class, 'confirmMfa'])->middleware('throttle:admin-mfa-setup');
        Route::post('/mfa/disable', [AdminAuthController::class, 'disableMfa'])->middleware('throttle:admin-mfa-setup');
    });
});

Route::middleware(['admin.origin', 'admin.auth', 'admin.mfa'])->prefix('admin')->group(function (): void {
    Route::get('/tenants', [TenantController::class, 'index'])->middleware('permission:tenants.view');
    Route::post('/tenants', [TenantController::class, 'store'])->middleware('super-admin');
    Route::get('/tenants/{tenantId}/quotas', [TenantController::class, 'quotas'])->middleware('super-admin');
    Route::put('/tenants/{tenantId}/quotas', [TenantController::class, 'updateQuotas'])->middleware('super-admin');
    Route::patch('/tenants/{tenantId}/status', [TenantController::class, 'updateStatus'])->middleware('super-admin');
    Route::get('/bots', [TelegramBotController::class, 'index'])->middleware('permission:bots.view');
    Route::post('/bots', [TelegramBotController::class, 'store'])->middleware('permission:bots.manage');
    Route::post('/bots/{botId}/sync-webhook', [TelegramBotController::class, 'syncWebhook'])->middleware('permission:bots.manage');
    Route::post('/bots/{botId}/disable', [TelegramBotController::class, 'disable'])->middleware('permission:bots.manage');
    Route::get('/admins', [AdminUserController::class, 'index'])->middleware('permission:admins.manage');
    Route::post('/admins', [AdminUserController::class, 'store'])->middleware('permission:admins.manage');
    Route::patch('/admins/{adminId}/status', [AdminUserController::class, 'updateStatus'])->middleware('permission:admins.manage');
    Route::put('/admins/{adminId}/roles', [AdminUserController::class, 'syncRoles'])->middleware('permission:admins.manage');
    Route::get('/roles', [AdminRoleController::class, 'index'])->middleware('permission:admins.manage');
    Route::get('/permissions', [AdminRoleController::class, 'permissions'])->middleware('permission:admins.manage');
    Route::post('/roles', [AdminRoleController::class, 'store'])->middleware('permission:admins.manage');
    Route::put('/roles/{roleId}', [AdminRoleController::class, 'update'])->middleware('permission:admins.manage');
    Route::delete('/roles/{roleId}', [AdminRoleController::class, 'destroy'])->middleware('permission:admins.manage');
    Route::get('/groups', [TelegramGroupController::class, 'index'])->middleware('permission:groups.view');
    Route::patch('/groups/{groupId}/status', [TelegramGroupController::class, 'updateStatus'])->middleware('permission:groups.manage');
    Route::post('/groups/{groupId}/moderation', [TelegramModerationController::class, 'moderate'])->middleware('permission:groups.manage');
    Route::post('/groups/{groupId}/sync-administrators', [TelegramModerationController::class, 'syncAdministrators'])->middleware('permission:groups.manage');
    Route::get('/outbox', [TelegramOutboxController::class, 'index'])->middleware('permission:groups.view');
    Route::post('/outbox/{outboxId}/resend', [TelegramOutboxController::class, 'resend'])->middleware('permission:groups.manage');
    Route::get('/groups/{groupId}/members', [TelegramGroupMemberController::class, 'index'])->middleware('permission:groups.members.view');
    Route::post('/billing/topups', [ServicePaymentController::class, 'createTopup'])->middleware('permission:billing.manage');
    Route::get('/billing/overview', [ServiceBillingController::class, 'overview'])->middleware('permission:billing.view');
    Route::get('/billing/ledger', [ServiceBillingController::class, 'ledger'])->middleware('permission:billing.view');
    Route::get('/billing/usage', [ServiceBillingController::class, 'usage'])->middleware('permission:billing.view');
    Route::post('/billing/usage/{eventId}/retry', [ServiceBillingController::class, 'retryUsage'])->middleware('permission:billing.manage');
    Route::get('/billing/payments', [ServiceBillingController::class, 'payments'])->middleware('permission:billing.view');
    Route::get('/operations/reconciliation', [OperationsController::class, 'reconciliation'])->middleware('super-admin');
    Route::get('/operations/audit-events', [AdminAuditController::class, 'index'])->middleware('super-admin');
    Route::get('/operations/ledger-adjustments', [LedgerAdjustmentController::class, 'index'])->middleware('super-admin');
    Route::post('/operations/ledger-adjustments', [LedgerAdjustmentController::class, 'store'])->middleware('super-admin');
    Route::post('/operations/ledger-adjustments/{requestId}/approve', [LedgerAdjustmentController::class, 'approve'])->middleware('super-admin');
    Route::post('/operations/ledger-adjustments/{requestId}/reject', [LedgerAdjustmentController::class, 'reject'])->middleware('super-admin');
    Route::get('/operations/audit-chain/verify', [LedgerAdjustmentController::class, 'verifyAuditChain'])->middleware('super-admin');
    Route::get('/billing/plans', [ServicePlanController::class, 'index'])->middleware('super-admin');
    Route::post('/billing/plans', [ServicePlanController::class, 'store'])->middleware('super-admin');
    Route::put('/billing/plans/{planId}/rates/{meterCode}', [ServicePlanController::class, 'upsertRate'])->middleware('super-admin');
    Route::patch('/billing/plans/{planId}/status', [ServicePlanController::class, 'updateStatus'])->middleware('super-admin');
    Route::put('/billing/tenants/{tenantId}/subscription', [ServicePlanController::class, 'assignSubscription'])->middleware('super-admin');
});
