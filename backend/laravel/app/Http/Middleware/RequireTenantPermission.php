<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class RequireTenantPermission
{
    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $user = $request->user();
        abort_unless($user, 401);

        if ($user->is_super_admin) {
            return $next($request);
        }

        $tenantId = filter_var($request->header('X-Tenant-ID'), FILTER_VALIDATE_INT);
        abort_if (!$tenantId || $tenantId < 1, 422, '缺少有效的 X-Tenant-ID 请求头。');
        abort_if ((int) $user->tenant_id !== $tenantId, 404, '租户不存在。');
        abort_unless(
            DB::table('tenants')->where('id', $tenantId)->where('status', 'active')->exists(),
            403,
            '租户当前不可用。'
        );
        abort_unless($user->hasPermission($permission, $tenantId), 403, '没有执行此操作的权限。');

        $request->attributes->set('tenant_id', $tenantId);

        return $next($request);
    }
}
