<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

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

        $tenant = Tenant::query()->create([
            'name' => trim((string) $request->input('name')),
            'status' => 'active',
            'created_at' => now(),
        ]);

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
