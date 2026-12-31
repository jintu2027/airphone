<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\DB;

class TenantController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Tenant::query()->select(['id', 'name', 'status', 'created_at'])->orderByDesc('id');

        if (!$request->user()->is_super_admin) {
            $query->where('id', $request->user()->tenant_id);
        }

        return response()->json(['data' => $query->paginate(25)]);
    }

    public function updateStatus(Request $request, int $tenantId, \\App\\Services\\LedgerAdjustmentService $audit): JsonResponse
    {
        abort_unless($request->user()->is_super_admin, 403, '只有平台超级管理员可以变更租户状态。');

        $validator = Validator::make($request->all(), [
            'status' => ['required', 'in:active,suspended'],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => '租户状态变更参数不正确。', 'errors' => $validator->errors()], 422);
        }

        $nextStatus = (string) $request->input('status');
        $result = DB::transaction(function () use ($tenantId, $nextStatus, $request, $audit): array {
            $tenant = DB::table('tenants')->where('id', $tenantId)->lockForUpdate()->first();
            abort_unless($tenant, 404, '租户不存在。');

            $previousStatus = (string) $tenant->status;
            if ($previousStatus === $nextStatus) {
                return ['changed' => false, 'status' => $previousStatus];
            }

            DB::table('tenants')->where('id', $tenantId)->update(['status' => $nextStatus]);
            $action = $nextStatus === 'suspended' ? 'tenant.suspended' : 'tenant.restored';
            $audit->recordAuditEvent($tenantId, (int) $request->user()->id, $action, 'tenant', (string) $tenantId, [
                'previous_status' => $previousStatus,
                'new_status' => $nextStatus,
                'reason' => trim((string) $request->input('reason')),
            ]);

            return ['changed' => true, 'status' => $nextStatus, 'previous_status' => $previousStatus];
        }, 3);

        return response()->json([
            'data' => ['id' => $tenantId, 'status' => $result['status'], 'changed' => $result['changed']],
            'message' => $result['changed'] ? '租户状态已更新。' : '租户状态未变化。',
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        abort_unless($request->user()->is_super_admin, 403, '只有平台超级管理员可以创建租户。');

        $validator = Validator::make($request->all(), [
            'name' => ['required', 'string', 'min:2', 'max:120'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => '租户信息不正确。',
                'errors' => $validator->errors(),
            ], 422);
        }

        $tenant = DB::transaction(function () use ($request): Tenant {
            $tenant = Tenant::query()->create([
                'name' => trim((string) $request->input('name')),
                'status' => 'active',
                'created_at' => now(),
            ]);

            $planId = DB::table('service_plans')->where('code', 'pay-as-you-go')->value('id');
            abort_unless($planId, 503, 'SaaS 服务套餐尚未初始化。');

            DB::table('tenant_service_wallets')->insert([
                'tenant_id' => $tenant->id,
                'currency' => 'USD',
                'balance' => '0.0000',
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('tenant_subscriptions')->insert([
                'tenant_id' => $tenant->id,
                'plan_id' => $planId,
                'status' => 'active',
                'starts_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return $tenant;
        });

        return response()->json([
            'data' => [
                'id' => $tenant->id,
                'name' => $tenant->name,
                'status' => $tenant->status,
                'created_at' => $tenant->created_at,
            ],
        ], 201);
    }
}
