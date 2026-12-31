<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\TenantServiceCreditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class ServiceBillingController extends Controller
{
    public function overview(Request $request): JsonResponse
    {
        $tenantId = $this->tenantId($request);
        $wallet = DB::table('tenant_service_wallets')->where('tenant_id', $tenantId)->first();
        abort_unless($wallet, 404, '租户服务余额账户不存在。');

        $subscription = DB::table('tenant_subscriptions')
            ->join('service_plans', 'service_plans.id', '=', 'tenant_subscriptions.plan_id')
            ->where('tenant_subscriptions.tenant_id', $tenantId)
            ->first([
                'tenant_subscriptions.status as subscription_status',
                'tenant_subscriptions.starts_at',
                'tenant_subscriptions.ends_at',
                'service_plans.code as plan_code',
                'service_plans.name as plan_name',
                'service_plans.currency as plan_currency',
            ]);

        $usage = DB::table('service_usage_events')
            ->where('tenant_id', $tenantId)
            ->selectRaw('COUNT(*) AS event_count')
            ->selectRaw("SUM(CASE WHEN status = 'charged' THEN amount ELSE 0 END) AS charged_amount")
            ->selectRaw("SUM(CASE WHEN status = 'unpriced' THEN 1 ELSE 0 END) AS unpriced_count")
            ->selectRaw("SUM(CASE WHEN status = 'insufficient_balance' THEN 1 ELSE 0 END) AS insufficient_count")
            ->first();

        return response()->json([
            'data' => [
                'tenant_id' => $tenantId,
                'service_wallet' => [
                    'currency' => $wallet->currency,
                    'balance' => (string) $wallet->balance,
                    'status' => $wallet->status,
                ],
                'subscription' => $subscription,
                'usage' => [
                    'event_count' => (int) ($usage->event_count ?? 0),
                    'charged_amount' => (string) ($usage->charged_amount ?? '0.0000'),
                    'unpriced_count' => (int) ($usage->unpriced_count ?? 0),
                    'insufficient_count' => (int) ($usage->insufficient_count ?? 0),
                ],
                'accounting_boundary' => '此余额仅用于 Airphone SaaS 服务计费，与 Telegram 群内 U 钱包及 Ledger 完全隔离。',
            ],
        ]);
    }

    public function ledger(Request $request): JsonResponse
    {
        $tenantId = $this->tenantId($request);
        $entries = DB::table('tenant_service_ledger_entries')
            ->where('tenant_id', $tenantId)
            ->orderByDesc('id')
            ->paginate(50);

        return response()->json(['data' => $entries]);
    }

    public function usage(Request $request): JsonResponse
    {
        $tenantId = $this->tenantId($request);
        $events = DB::table('service_usage_events')
            ->where('tenant_id', $tenantId)
            ->orderByDesc('id')
            ->paginate(50);

        return response()->json(['data' => $events]);
    }

    public function payments(Request $request): JsonResponse
    {
        $tenantId = $this->tenantId($request);
        $orders = DB::table('payment_orders')
            ->where('tenant_id', $tenantId)
            ->select(['id', 'order_number', 'amount', 'currency', 'provider', 'status', 'created_at', 'paid_at'])
            ->orderByDesc('id')
            ->paginate(25);

        return response()->json(['data' => $orders]);
    }

    public function retryUsage(Request $request, int $eventId, TenantServiceCreditService $credits): JsonResponse
    {
        $tenantId = $this->tenantId($request);

        try {
            $result = DB::transaction(function () use ($credits, $tenantId, $eventId, $request): array {
                $result = $credits->retryInsufficientUsage($tenantId, $eventId);
                if ($result['status'] === 'charged') {
                    app(\App\Services\LedgerAdjustmentService::class)->recordAuditEvent(
                        $tenantId,
                        (int) $request->user()->id,
                        'billing.usage_retry_charged',
                        'service_usage_event',
                        (string) $eventId,
                        ['amount' => $result['amount'] ?? null, 'status' => $result['status']],
                    );
                }

                return $result;
            }, 3);
        } catch (RuntimeException $exception) {
            $status = $exception->getMessage() === 'Usage event does not exist.' ? 404 : 422;

            return response()->json(['message' => $exception->getMessage()], $status);
        }

        if ($result['status'] !== 'charged') {
            return response()->json([
                'message' => '服务余额仍不足或账户不可用，本次未扣费。',
                'data' => $result,
            ], 409);
        }

        return response()->json([
            'message' => '用量事件已成功补扣费。',
            'data' => $result,
        ]);
    }

    private function tenantId(Request $request): int
    {
        if ($request->user()->is_super_admin) {
            $tenantId = (int) ($request->query('tenant_id') ?: $request->input('tenant_id'));
            abort_if($tenantId < 1, 422, '平台管理员操作时必须指定 tenant_id。');

            return $tenantId;
        }

        return (int) $request->attributes->get('tenant_id');
    }
}
