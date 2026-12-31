<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

final class AdminUserController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $tenantId = $this->tenantId($request);
        $paginator = DB::table('admin_users')
            ->select(['id', 'tenant_id', 'name', 'email', 'is_active', 'mfa_enabled', 'last_login_at', 'created_at'])
            ->where('tenant_id', $tenantId)
            ->where('is_super_admin', false)
            ->orderByDesc('id')
            ->paginate(25);

        $paginator->getCollection()->transform(function ($admin) use ($tenantId): object {
            $admin->roles = DB::table('admin_user_roles')
                ->join('admin_roles', 'admin_roles.id', '=', 'admin_user_roles.role_id')
                ->where('admin_user_roles.admin_user_id', $admin->id)
                ->where('admin_user_roles.tenant_id', $tenantId)
                ->pluck('admin_roles.name')
                ->all();

            return $admin;
        });

        return response()->json(['data' => $paginator]);
    }

    public function store(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'tenant_id' => [$request->user()->is_super_admin ? 'required' : 'sometimes', 'integer', 'min:1'],
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'email' => ['required', 'email:rfc', 'max:190', 'unique:admin_users,email'],
            'password' => ['required', 'string', 'min:14', 'max:200'],
            'role_ids' => ['required', 'array', 'min:1', 'max:10'],
            'role_ids.*' => ['required', 'integer', 'distinct'],
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => '管理员资料不正确。', 'errors' => $validator->errors()], 422);
        }

        $tenantId = $this->tenantId($request);
        abort_unless(DB::table('tenants')->where('id', $tenantId)->where('status', 'active')->exists(), 422, '租户不存在或已暂停。');
        $roleIds = array_map('intval', $request->input('role_ids'));
        $roles = $this->allowedRoles($tenantId, $roleIds);
        if ($roles->count() !== count($roleIds)) {
            return response()->json(['message' => '角色不存在、超出当前租户范围或不可分配。'], 422);
        }

        $adminId = DB::transaction(function () use ($request, $tenantId, $roleIds): int {
            app(\App\Services\TenantQuotaService::class)->assertWithinLimit($tenantId, 'admins');
            $adminId = DB::table('admin_users')->insertGetId([
                'tenant_id' => $tenantId,
                'name' => trim((string) $request->input('name')),
                'email' => mb_strtolower(trim((string) $request->input('email'))),
                'password' => Hash::make((string) $request->input('password')),
                'is_super_admin' => false,
                'is_active' => true,
                'mfa_enabled' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            foreach ($roleIds as $roleId) {
                DB::table('admin_user_roles')->insert([
                    'admin_user_id' => $adminId,
                    'role_id' => $roleId,
                    'tenant_id' => $tenantId,
                ]);
            }

            app(\App\Services\LedgerAdjustmentService::class)->recordAuditEvent(
                $tenantId,
                (int) $request->user()->id,
                'admin.created',
                'admin_user',
                (string) $adminId,
                ['name' => trim((string) $request->input('name')), 'email' => mb_strtolower(trim((string) $request->input('email'))), 'role_ids' => $roleIds],
            );

            return $adminId;
        });

        return response()->json([
            'data' => [
                'id' => $adminId,
                'tenant_id' => $tenantId,
                'name' => trim((string) $request->input('name')),
                'email' => mb_strtolower(trim((string) $request->input('email'))),
                'is_active' => true,
                'mfa_enabled' => false,
                'role_ids' => $roleIds,
            ],
            'message' => '管理员账号已创建。请通过安全渠道交付初始密码，并要求首次登录后启用 MFA。',
        ], 201);
    }

    public function updateStatus(Request $request, int $adminId): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'tenant_id' => [$request->user()->is_super_admin ? 'required' : 'sometimes', 'integer', 'min:1'],
            'is_active' => ['required', 'boolean'],
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => '管理员状态参数不正确。', 'errors' => $validator->errors()], 422);
        }

        abort_if((int) $request->user()->id === $adminId, 422, '不能停用当前登录账号。');
        $tenantId = $this->tenantId($request);
        DB::transaction(function () use ($adminId, $tenantId, $request): void {
            $target = DB::table('admin_users')
                ->where('id', $adminId)
                ->where('tenant_id', $tenantId)
                ->where('is_super_admin', false)
                ->lockForUpdate()
                ->first();
            abort_unless($target, 404, '管理员不存在。');

            DB::table('admin_users')->where('id', $adminId)->update([
                'is_active' => (bool) $request->boolean('is_active'),
                'updated_at' => now(),
            ]);

            if (!$request->boolean('is_active')) {
                DB::table('personal_access_tokens')
                    ->where('tokenable_type', 'App\\Models\\AdminUser')
                    ->where('tokenable_id', $adminId)
                    ->delete();
            }

            app(\App\Services\LedgerAdjustmentService::class)->recordAuditEvent(
                $tenantId,
                (int) $request->user()->id,
                $request->boolean('is_active') ? 'admin.activated' : 'admin.disabled',
                'admin_user',
                (string) $adminId,
                ['previous_is_active' => (bool) $target->is_active, 'new_is_active' => $request->boolean('is_active')],
            );
        });

        return response()->json(['message' => $request->boolean('is_active') ? '管理员已启用。' : '管理员已停用，现有登录令牌已撤销。']);
    }

    public function syncRoles(Request $request, int $adminId): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'tenant_id' => [$request->user()->is_super_admin ? 'required' : 'sometimes', 'integer', 'min:1'],
            'role_ids' => ['required', 'array', 'min:1', 'max:10'],
            'role_ids.*' => ['required', 'integer', 'distinct'],
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => '角色分配参数不正确。', 'errors' => $validator->errors()], 422);
        }

        $tenantId = $this->tenantId($request);
        $target = DB::table('admin_users')
            ->where('id', $adminId)
            ->where('tenant_id', $tenantId)
            ->where('is_super_admin', false)
            ->first();
        abort_unless($target, 404, '管理员不存在。');

        $roleIds = array_map('intval', $request->input('role_ids'));
        if ($this->allowedRoles($tenantId, $roleIds)->count() !== count($roleIds)) {
            return response()->json(['message' => '角色不存在、超出当前租户范围或不可分配。'], 422);
        }

        DB::transaction(function () use ($adminId, $tenantId, $roleIds, $request): void {
            $beforeRoleIds = DB::table('admin_user_roles')->where('admin_user_id', $adminId)->where('tenant_id', $tenantId)->pluck('role_id')->map(fn ($id): int => (int) $id)->all();
            DB::table('admin_user_roles')->where('admin_user_id', $adminId)->where('tenant_id', $tenantId)->delete();
            foreach ($roleIds as $roleId) {
                DB::table('admin_user_roles')->insert([
                    'admin_user_id' => $adminId,
                    'role_id' => $roleId,
                    'tenant_id' => $tenantId,
                ]);
            }
            app(\App\Services\LedgerAdjustmentService::class)->recordAuditEvent(
                $tenantId,
                (int) $request->user()->id,
                'admin.roles_updated',
                'admin_user',
                (string) $adminId,
                ['before_role_ids' => $beforeRoleIds, 'after_role_ids' => $roleIds],
            );
        });

        return response()->json(['message' => '管理员角色已更新。', 'role_ids' => $roleIds]);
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

    private function allowedRoles(int $tenantId, array $roleIds): \Illuminate\Support\Collection
    {
        return DB::table('admin_roles')
            ->whereIn('id', $roleIds)
            ->where('code', '<>', 'platform-super-admin')
            ->where(function ($query) use ($tenantId): void {
                $query->whereNull('tenant_id')->orWhere('tenant_id', $tenantId);
            })
            ->get(['id']);
    }
}
