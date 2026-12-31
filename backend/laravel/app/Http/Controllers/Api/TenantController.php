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
