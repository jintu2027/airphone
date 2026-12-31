<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\StripePaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class ServicePaymentController extends Controller
{
    public function createTopup(Request $request, StripePaymentService $stripe): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'tenant_id' => [$request->user()->is_super_admin ? 'required' : 'sometimes', 'integer', 'min:1'],
            'amount' => ['required', 'string', 'regex:/^(0|[1-9][0-9]{0,4})(\.[0-9]{1,2})?$/'],
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => '充值金额参数不正确。', 'errors' => $validator->errors()], 422);
        }

        $tenantId = $request->user()->is_super_admin
            ? (int) $request->input('tenant_id')
            : (int) $request->attributes->get('tenant_id');
        $amount = bcadd((string) $request->input('amount'), '0', 2);
        if (bccomp($amount, '5.00', 2) < 0 || bccomp($amount, '10000.00', 2) > 0) {
            return response()->json(['message' => '单次充值金额范围为 USD 5.00 至 USD 10,000.00。'], 422);
        }

        $idempotencyKey = (string) $request->header('Idempotency-Key', '');
        if ($idempotencyKey === '' || strlen($idempotencyKey) > 120 || !preg_match('/^[A-Za-z0-9:._-]+$/', $idempotencyKey)) {
            return response()->json(['message' => '必须提供有效的 Idempotency-Key 请求头。'], 422);
        }

        $wallet = DB::table('tenant_service_wallets')->where('tenant_id', $tenantId)->first();
        if (!$wallet || $wallet->currency !== 'USD' || $wallet->status !== 'active') {
            return response()->json(['message' => '租户服务余额账户不存在、币种不匹配或已冻结。'], 422);
        }

        $order = DB::table('payment_orders')
            ->where('tenant_id', $tenantId)
            ->where('idempotency_key', $idempotencyKey)
            ->first();

        if (!$order) {
            $orderId = DB::transaction(function () use ($tenantId, $amount, $idempotencyKey, $request): int {
                $id = DB::table('payment_orders')->insertGetId([
                    'tenant_id' => $tenantId,
                    'order_number' => (string) Str::ulid(),
                    'amount' => $amount,
                    'currency' => 'USD',
                    'provider' => 'stripe',
                    'status' => 'pending',
                    'idempotency_key' => $idempotencyKey,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                app(\App\Services\LedgerAdjustmentService::class)->recordAuditEvent(
                    $tenantId, (int) $request->user()->id, 'billing.topup_order_created', 'payment_order', (string) $id,
                    ['amount' => $amount, 'currency' => 'USD', 'provider' => 'stripe'],
                );

                return $id;
            }, 3);
            $order = DB::table('payment_orders')->where('id', $orderId)->first();
        } elseif (bccomp((string) $order->amount, $amount, 2) !== 0 || $order->currency !== 'USD' || $order->provider !== 'stripe') {
            return response()->json(['message' => 'Idempotency-Key 已用于不同的充值订单参数。'], 409);
        }

        if ($order->status !== 'pending') {
            return response()->json(['message' => '此充值订单已不处于待支付状态。', 'order' => $order], 409);
        }

        try {
            $checkout = $stripe->createCheckoutSession($order);
        } catch (Throwable $exception) {
            report($exception);

            return response()->json([
                'message' => '暂时无法创建 Stripe Checkout。若请求结果不确定，请使用相同 Idempotency-Key 重试；支付到账以签名 Webhook 确认为准。',
                'order_number' => $order->order_number,
            ], 502);
        }

        $freshOrder = DB::table('payment_orders')->where('id', $order->id)->first();

        return response()->json([
            'data' => [
                'order_number' => $freshOrder->order_number,
                'amount' => (string) $freshOrder->amount,
                'currency' => $freshOrder->currency,
                'status' => $freshOrder->status,
                'checkout_url' => $checkout['checkout_url'],
                'reused' => $checkout['reused'],
            ],
        ], 201);
    }
}
