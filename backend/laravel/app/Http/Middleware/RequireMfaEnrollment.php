<?php

namespace App\\Http\\Middleware;

use Closure;
use Illuminate\\Http\\Request;
use Symfony\\Component\\HttpFoundation\\Response;

final class RequireMfaEnrollment
{
    public function handle(Request $request, Closure $next): Response
    {
        if (!(bool) config('app.admin_mfa_required', true) || $request->user()?->mfa_enabled) {
            return $next($request);
        }

        $allowedPaths = [
            '/api/admin/auth/me',
            '/api/admin/auth/logout',
            '/api/admin/auth/mfa/setup',
            '/api/admin/auth/mfa/confirm',
        ];
        $path = '/'.ltrim($request->getPathInfo(), '/');

        if (in_array($path, $allowedPaths, true)) {
            return $next($request);
        }

        return response()->json([
            'code' => 'MFA_ENROLLMENT_REQUIRED',
            'message' => '请先启用 MFA，完成身份验证器绑定后才能使用管理功能。',
        ], 403);
    }
}
