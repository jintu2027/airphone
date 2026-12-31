<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class ServicePlanController extends Controller
{
    public function index(): JsonResponse
    {
        $plans = DB::table('service_plans')->orderBy('id')->get();
        $plans->transform(function ($plan): object {
            $plan->rates = DB::table('service_plan_rates')
                ->where('plan_id', $plan->id)
                ->orderBy('meter_code')
                ->get();

            return $plan;
        });

        return response()->json(['data' => $plans]);
    }

    public function store(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'code' => ['required', 'string', 'max:64', 'regex:/^[a-z][a-z0-9-]{1,63}$/', 'unique:service_plans,code'],
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'description' => ['nullable', 'string', 'max:2000'],
            'currency' => ['required', 'string', 'size:3', 'regex:/^[A-Z]{3}$/'],
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => '套餐信息不正确。', 'errors' => $validator->errors()], 422);
        }

        $id = DB::transaction(function () use ($request): int {
            $id = DB::table('service_plans')->insertGetId([
                'code' => $request->string('code')->toString(),
                'name' => trim((string) $request->input('name')),
                'description' => $request->input('description'),
                'currency' => $request->string('currency')->toString(),
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            app(\App\Services\LedgerAdjustmentService::class)->recordAuditEvent(
                null, (int) $request->user()->id, 'service_plan.created', 'service_plan', (string) $id,
                ['code' => $request->string('code')->toString(), 'name' => trim((string) $request->input('name')), 'currency' => $request->string('currency')->toString()],
            );

            return $id;
        }, 3);

        return response()->json(['data' => DB::table('service_plans')->where('id', $id)->first()], 201);
    }

    public function upsertRate(Request $request, int $planId, string $meterCode): JsonResponse
    {
        $validator = Validator::make(array_merge($request->all(), ['meter_code' => $meterCode]), [
            'meter_code' => ['required', 'string', 'max:80', 'regex:/^[a-z][a-z0-9_.-]{1,79}$/'],
            'unit_name' => ['required', 'string', 'max:40'],
            'unit_price' => ['required', 'string', 'regex:/^(0|[1-9][0-9]{0,11})(\.[0-9]{1,8})?$/'],
            'billing_unit' => ['required', 'string', 'regex:/^(0|[1-9][0-9]{0,11})(\.[0-9]{1,6})?$/'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => '费率参数不正确。', 'errors' => $validator->errors()], 422);
        }

        abort_unless(DB::table('service_plans')->where('id', $planId)->exists(), 404, '套餐不存在。');
        $billingUnit = (string) $request->input('billing_unit');
        abort_if(bccomp($billingUnit, '0', 6) <= 0, 422, '计费单位必须大于零。');

        $rateValues = [
            'unit_name' => trim((string) $request->input('unit_name')),
            'unit_price' => (string) $request->input('unit_price'),
            'billing_unit' => $billingUnit,
            'is_active' => $request->boolean('is_active', true),
            'updated_at' => now(),
        ];
        DB::transaction(function () use ($request, $planId, $meterCode, $rateValues): void {
            $before = DB::table('service_plan_rates')->where('plan_id', $planId)->where('meter_code', $meterCode)->first();
            if ($before) {
                DB::table('service_plan_rates')->where('plan_id', $planId)->where('meter_code', $meterCode)->update($rateValues);
            } else {
                DB::table('service_plan_rates')->insert($rateValues + [
                    'plan_id' => $planId,
                    'meter_code' => $meterCode,
                    'created_at' => now(),
                ]);
            }
            app(\App\Services\LedgerAdjustmentService::class)->recordAuditEvent(
                null, (int) $request->user()->id, $before ? 'service_plan.rate_updated' : 'service_plan.rate_created',
                'service_plan_rate', $planId.':'.$meterCode,
                ['before' => $before ? ['unit_price' => $before->unit_price, 'billing_unit' => $before->billing_unit, 'is_active' => $before->is_active] : null,
                 'after' => ['unit_price' => $rateValues['unit_price'], 'billing_unit' => $rateValues['billing_unit'], 'is_active' => $rateValues['is_active']]],
            );
        }, 3);

        return response()->json([
            'message' => '套餐费率已保存。',
            'data' => DB::table('service_plan_rates')->where('plan_id', $planId)->where('meter_code', $meterCode)->first(),
        ]);
    }

    public function assignSubscription(Request $request, int $tenantId): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'plan_id' => ['required', 'integer', 'exists:service_plans,id'],
            'status' => ['sometimes', 'in:active,suspended,cancelled'],
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => '订阅参数不正确。', 'errors' => $validator->errors()], 422);
        }

        abort_unless(DB::table('tenants')->where('id', $tenantId)->exists(), 404, '租户不存在。');
        $plan = DB::table('service_plans')->where('id', $request->integer('plan_id'))->first();
        abort_unless($plan && $plan->status === 'active', 422, '只能分配启用中的套餐。');
        $wallet = DB::table('tenant_service_wallets')->where('tenant_id', $tenantId)->first();
        abort_unless($wallet, 404, '租户服务余额账户不存在。');
        abort_unless($wallet->currency === $plan->currency, 422, '套餐币种必须与租户服务余额账户一致。');

        DB::transaction(function () use ($tenantId, $plan, $request): void {
            $before = DB::table('tenant_subscriptions')->where('tenant_id', $tenantId)->first();
            $subscriptionValues = [
                'plan_id' => $plan->id,
                'status' => $request->input('status', 'active'),
                'starts_at' => now(),
                'ends_at' => null,
                'updated_at' => now(),
            ];
            if ($before) {
                DB::table('tenant_subscriptions')->where('tenant_id', $tenantId)->update($subscriptionValues);
            } else {
                DB::table('tenant_subscriptions')->insert($subscriptionValues + [
                    'tenant_id' => $tenantId,
                    'created_at' => now(),
                ]);
            }
            app(\App\Services\LedgerAdjustmentService::class)->recordAuditEvent(
                $tenantId, (int) $request->user()->id, 'tenant.subscription_updated', 'tenant', (string) $tenantId,
                ['before_plan_id' => $before?->plan_id, 'after_plan_id' => $plan->id, 'status' => $subscriptionValues['status']],
            );
        }, 3);

        return response()->json(['message' => '租户套餐已更新。']);
    }

    public function updateStatus(Request $request, int $planId): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'status' => ['required', 'in:active,disabled'],
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => '套餐状态不正确。', 'errors' => $validator->errors()], 422);
        }

        $plan = DB::table('service_plans')->where('id', $planId)->first();
        abort_unless($plan, 404, '套餐不存在。');
        $nextStatus = $request->string('status')->toString();
        DB::transaction(function () use ($plan, $planId, $nextStatus, $request): void {
            DB::table('service_plans')->where('id', $planId)->update([
                'status' => $nextStatus,
                'updated_at' => now(),
            ]);
            if ((string) $plan->status !== $nextStatus) {
                app(\App\Services\LedgerAdjustmentService::class)->recordAuditEvent(
                    null, (int) $request->user()->id, 'service_plan.status_updated', 'service_plan', (string) $planId,
                    ['code' => $plan->code, 'previous_status' => $plan->status, 'new_status' => $nextStatus],
                );
            }
        }, 3);

        return response()->json(['message' => '套餐状态已更新。']);
    }
}
