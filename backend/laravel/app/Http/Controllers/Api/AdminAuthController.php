<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AdminUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

class AdminAuthController extends Controller
{
    public function login(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'email' => ['required', 'email:rfc', 'max:190'],
            'password' => ['required', 'string', 'max:200'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => '登录信息格式不正确。',
                'errors' => $validator->errors(),
            ], 422);
        }

        $user = AdminUser::query()
            ->where('email', mb_strtolower(trim((string) $request->input('email'))))
            ->first();

        if (!$user || !$user->is_active || !Hash::check((string) $request->input('password'), $user->password)) {
            return response()->json(['message' => '邮箱或密码错误。'], 422);
        }

        // Never issue an API token for an MFA-protected account before a
        // second-factor challenge has been verified.
        if ($user->mfa_enabled) {
            return response()->json([
                'code' => 'MFA_REQUIRED',
                'message' => '此账户已启用 MFA，需要完成第二因素验证。',
            ], 403);
        }

        $user->forceFill(['last_login_at' => now()])->save();
        $token = $user->createToken('admin-console', ['admin'], now()->addHours(8));

        return response()->json([
            'token_type' => 'Bearer',
            'access_token' => $token->plainTextToken,
            'expires_at' => $token->accessToken->expires_at,
            'user' => $this->safeUser($user),
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(['user' => $this->safeUser($request->user())]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();

        return response()->json(['message' => '已安全退出。']);
    }

    private function safeUser(AdminUser $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'tenant_id' => $user->tenant_id,
            'is_super_admin' => $user->is_super_admin,
            'mfa_enabled' => $user->mfa_enabled,
        ];
    }
}
