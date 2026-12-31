<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

final class AdminRoleController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $tenantId = $this->tenantId($request);
        $roles = DB::table('admin_roles')
            ->where(function ($query) use ($tenantId): void {
                $query->whereNull('tenant_id')->where('code', '<>', 'platform-super-admin')
                    ->orWhere('tenant_id', $tenantId);
            })
            ->orderBy('is_system', 'desc')
            ->orderBy('name')
            ->get();

        $roles->transform(function ($role): object {
            $role->permission_codes = DB::table('admin_role_permissions')
                ->join('admin_permissions', 'admin_permissions.id', '=', 'admin_role_permissions.permission_id')
                ->where('admin_role_permissions.role_id', $role->id)
                ->pluck('admin_permissions.code')
                ->all();

            return $role;
        });

        return response()->json(['data' => $roles]);
    }

    public function permissions(): JsonResponse
    {
        return response()->json([
            'data' => DB::table('admin_permissions')
                ->orderBy('group_name')
                ->orderBy('code')
                ->get(['id', 'code', 'name', 'group_name']),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'tenant_id' => [$request->user()->is_super_admin ? 'required' : 'sometimes', 'integer', 'min:1'],
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'description' => ['nullable', 'string', 'max:1000'],
            'permission_codes' => ['required', 'array', 'min:1', 'max:100'],
            'permission_codes.*' => ['required', 'string', 'distinct'],
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => '角色信息不正确。', 'errors' => $validator->errors()], 422);
        }

        $tenantId = $this->tenantId($request);
        abort_unless(DB::table('tenants')->where('id', $tenantId)->where('status', 'active')->exists(), 422, '租户不存在或已暂停。');
        $permissionIds = $this->permissionIds($request->input('permission_codes'));
        if (count($permissionIds) !== count($request->input('permission_codes'))) {
            return response()->json(['message' => '包含无效的权限代码。'], 422);
        }

        $name = trim((string) $request->input('name'));
        $code = 'custom-'.Str::slug($name).'-'.Str::lower(Str::random(6));
        $roleId = DB::transaction(function () use ($tenantId, $name, $code, $request, $permissionIds): int {
            $roleId = DB::table('admin_roles')->insertGetId([
                'tenant_id' => $tenantId,
                'code' => $code,
                'name' => $name,
                'description' => $request->input('description'),
                'is_system' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->syncPermissions($roleId, $permissionIds);
            app(\App\Services\LedgerAdjustmentService::class)->recordAuditEvent(
                $tenantId,
                (int) $request->user()->id,
                'role.created',
                'admin_role',
                (string) $roleId,
                ['code' => $code, 'name' => $name, 'permission_codes' => $request->input('permission_codes')],
            );

            return $roleId;
        });

        return response()->json(['data' => ['id' => $roleId, 'code' => $code, 'name' => $name, 'permission_codes' => $request->input('permission_codes')]], 201);
    }

    public function update(Request $request, int $roleId): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'tenant_id' => [$request->user()->is_super_admin ? 'required' : 'sometimes', 'integer', 'min:1'],
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'description' => ['nullable', 'string', 'max:1000'],
            'permission_codes' => ['required', 'array', 'min:1', 'max:100'],
            'permission_codes.*' => ['required', 'string', 'distinct'],
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => '角色信息不正确。', 'errors' => $validator->errors()], 422);
        }

        $tenantId = $this->tenantId($request);
        $role = DB::table('admin_roles')->where('id', $roleId)->where('tenant_id', $tenantId)->where('is_system', false)->first();
        abort_unless($role, 404, '自定义角色不存在或不可修改。');
        $permissionIds = $this->permissionIds($request->input('permission_codes'));
        if (count($permissionIds) !== count($request->input('permission_codes'))) {
            return response()->json(['message' => '包含无效的权限代码。'], 422);
        }

        DB::transaction(function () use ($roleId, $tenantId, $role, $request, $permissionIds): void {
            $beforePermissions = DB::table('admin_role_permissions')
                ->join('admin_permissions', 'admin_permissions.id', '=', 'admin_role_permissions.permission_id')
                ->where('admin_role_permissions.role_id', $roleId)
                ->pluck('admin_permissions.code')
                ->all();
            DB::table('admin_roles')->where('id', $roleId)->update([
                'name' => trim((string) $request->input('name')),
                'description' => $request->input('description'),
                'updated_at' => now(),
            ]);
            $this->syncPermissions($roleId, $permissionIds);
            app(\App\Services\LedgerAdjustmentService::class)->recordAuditEvent(
                $tenantId,
                (int) $request->user()->id,
                'role.updated',
                'admin_role',
                (string) $roleId,
                ['previous_name' => $role->name, 'new_name' => trim((string) $request->input('name')), 'before_permissions' => $beforePermissions, 'after_permissions' => $request->input('permission_codes')],
            );
        });

        return response()->json(['message' => '自定义角色已更新。']);
    }

    public function destroy(Request $request, int $roleId): JsonResponse
    {
        $tenantId = $this->tenantId($request);
        $deleted = DB::transaction(function () use ($roleId, $tenantId): bool {
            $role = DB::table('admin_roles')
                ->where('id', $roleId)
                ->where('tenant_id', $tenantId)
                ->where('is_system', false)
                ->lockForUpdate()
                ->first();
            abort_unless($role, 404, '自定义角色不存在或不可删除。');

            if (DB::table('admin_user_roles')->where('role_id', $roleId)->lockForUpdate()->exists()) {
                return false;
            }

            DB::table('admin_roles')->where('id', $roleId)->delete();
            app(\App\Services\LedgerAdjustmentService::class)->recordAuditEvent(
                $tenantId,
                (int) request()->user()->id,
                'role.deleted',
                'admin_role',
                (string) $roleId,
                ['code' => $role->code, 'name' => $role->name],
            );

            return true;
        });

        if (!$deleted) {
            return response()->json(['message' => '该角色仍分配给管理员，请先调整人员角色。'], 409);
        }

        return response()->json(['message' => '自定义角色已删除。']);
    }

    private function tenantId(Request $request): int
    {
        if ($request->user()->is_super_admin) {
            $tenantId = (int) ($request->input('tenant_id') ?: $request->query('tenant_id'));
            abort_if($tenantId < 1, 422, '平台管理员操作时必须指定 tenant_id。');

            return $tenantId;
        }

        return (int) $request->attributes->get('tenant_id');
    }

    private function permissionIds(array $codes): array
    {
        return DB::table('admin_permissions')->whereIn('code', $codes)->pluck('id')->all();
    }

    private function syncPermissions(int $roleId, array $permissionIds): void
    {
        DB::table('admin_role_permissions')->where('role_id', $roleId)->delete();
        foreach ($permissionIds as $permissionId) {
            DB::table('admin_role_permissions')->insert([
                'role_id' => $roleId,
                'permission_id' => $permissionId,
            ]);
        }
    }
}
