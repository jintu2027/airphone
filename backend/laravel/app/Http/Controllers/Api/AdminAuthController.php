<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AdminUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;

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

        if ($user->mfa_enabled) {
            if (!$user->mfa_secret) {
                return response()->json(['message' => 'MFA 配置异常，请联系平台管理员。'], 403);
            }

            DB::table('admin_mfa_challenges')->where('expires_at', '<=', now())->delete();
            DB::table('admin_mfa_challenges')->where('admin_user_id', $user->id)->delete();
            $challenge = bin2hex(random_bytes(32));
            DB::table('admin_mfa_challenges')->insert([
                'admin_user_id' => $user->id,
                'token_hash' => hash('sha256', $challenge),
                'attempts' => 0,
                'expires_at' => now()->addMinutes(5),
                'created_at' => now(),
            ]);

            return response()->json([
                'code' => 'MFA_REQUIRED',
                'challenge_token' => $challenge,
                'expires_in' => 300,
                'message' => '请输入身份验证器中的 6 位验证码。',
            ], 202);
        }

        return $this->issueToken($user);
    }

    public function verifyMfa(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'challenge_token' => ['required', 'string', 'size:64', 'regex:/^[a-f0-9]{64}$/'],
            'code' => ['required', 'string', 'min:6', 'max:20'],
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => 'MFA 验证信息格式不正确。', 'errors' => $validator->errors()], 422);
        }

        $result = DB::transaction(function () use ($request): array {
            $challenge = DB::table('admin_mfa_challenges')
                ->where('token_hash', hash('sha256', (string) $request->input('challenge_token')))
                ->where('expires_at', '>', now())
                ->lockForUpdate()
                ->first();

            if (!$challenge || $challenge->attempts >= 5) {
                return ['error' => 'MFA 验证已过期或尝试次数过多。', 'status' => 422];
            }

            $user = AdminUser::query()->find($challenge->admin_user_id);
            if (!$user || !$user->is_active || !$user->mfa_enabled || !$user->mfa_secret) {
                DB::table('admin_mfa_challenges')->where('id', $challenge->id)->delete();
                return ['error' => 'MFA 验证已失效。', 'status' => 422];
            }

            $code = strtoupper(trim((string) $request->input('code')));
            $valid = false;

            try {
                $valid = app(Google2FA::class)->verifyKey($user->mfa_secret, $code, 1);
            } catch (\Throwable) {
                $valid = false;
            }

            if (!$valid) {
                $recoveryHashes = $user->mfa_recovery_codes ?? [];
                foreach ($recoveryHashes as $index => $hash) {
                    if (Hash::check($code, $hash)) {
                        unset($recoveryHashes[$index]);
                        $user->mfa_recovery_codes = array_values($recoveryHashes);
                        $user->save();
                        $valid = true;
                        break;
                    }
                }
            }

            if (!$valid) {
                $attempts = (int) $challenge->attempts + 1;
                if ($attempts >= 5) {
                    DB::table('admin_mfa_challenges')->where('id', $challenge->id)->delete();
                } else {
                    DB::table('admin_mfa_challenges')->where('id', $challenge->id)->update(['attempts' => $attempts]);
                }
                return ['error' => '验证码错误或已失效。', 'status' => 422];
            }

            DB::table('admin_mfa_challenges')->where('id', $challenge->id)->delete();
            $user->forceFill(['last_login_at' => now()])->save();
            $token = $user->createToken('admin-console', ['admin'], now()->addHours(8));
            app(\App\Services\LedgerAdjustmentService::class)->recordAuditEvent(
                $user->tenant_id ? (int) $user->tenant_id : null,
                (int) $user->id,
                'admin.login',
                'admin_user',
                (string) $user->id,
                ['auth_method' => 'mfa'],
            );

            return ['user' => $user, 'token' => $token];
        });

        if (isset($result['error'])) {
            return response()->json(['message' => $result['error']], $result['status']);
        }

        return response()->json([
            'token_type' => 'Cookie',
            'expires_at' => $result['token']->accessToken->expires_at,
            'user' => $this->safeUser($result['user']),
        ])->withCookie($this->authCookie($result['token']->plainTextToken));
    }

    public function setupMfa(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'current_password' => ['required', 'string', 'max:200'],
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => '请输入当前密码。', 'errors' => $validator->errors()], 422);
        }

        $user = $request->user();
        abort_if($user->mfa_enabled, 409, 'MFA 已启用。');
        abort_unless(Hash::check((string) $request->input('current_password'), $user->password), 403, '当前密码不正确。');

        $secret = app(Google2FA::class)->generateSecretKey();
        $user->forceFill([
            'mfa_secret' => $secret,
            'mfa_recovery_codes' => null,
            'mfa_enabled' => false,
        ])->save();
        app(\App\Services\LedgerAdjustmentService::class)->recordAuditEvent(
            $user->tenant_id ? (int) $user->tenant_id : null, (int) $user->id,
            'admin.mfa_setup_started', 'admin_user', (string) $user->id, [],
        );

        $label = rawurlencode('Airphone:'.$user->email);
        $issuer = rawurlencode('Airphone');
        $uri = "otpauth://totp/{$label}?secret={$secret}&issuer={$issuer}&algorithm=SHA1&digits=6&period=30";

        return response()->json([
            'secret' => $secret,
            'otpauth_uri' => $uri,
            'message' => '请将密钥添加到身份验证器，再提交当前 6 位验证码完成启用。',
        ]);
    }

    public function confirmMfa(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'code' => ['required', 'digits:6'],
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => '请输入 6 位验证码。', 'errors' => $validator->errors()], 422);
        }

        $user = $request->user();
        abort_if($user->mfa_enabled, 409, 'MFA 已启用。');
        abort_unless($user->mfa_secret && app(Google2FA::class)->verifyKey($user->mfa_secret, (string) $request->input('code'), 1), 422, '验证码不正确。');

        $recoveryCodes = [];
        $recoveryHashes = [];
        for ($i = 0; $i < 10; $i++) {
            $code = strtoupper(Str::random(10));
            $recoveryCodes[] = $code;
            $recoveryHashes[] = Hash::make($code);
        }

        $user->forceFill([
            'mfa_enabled' => true,
            'mfa_recovery_codes' => $recoveryHashes,
        ])->save();
        app(\App\Services\LedgerAdjustmentService::class)->recordAuditEvent(
            $user->tenant_id ? (int) $user->tenant_id : null, (int) $user->id,
            'admin.mfa_enabled', 'admin_user', (string) $user->id, ['recovery_codes_issued' => count($recoveryCodes)],
        );

        return response()->json([
            'mfa_enabled' => true,
            'recovery_codes' => $recoveryCodes,
            'message' => 'MFA 已启用。恢复码只显示这一次，请离线妥善保存。',
        ]);
    }

    public function disableMfa(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'current_password' => ['required', 'string', 'max:200'],
            'code' => ['required', 'string', 'min:6', 'max:20'],
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => '请输入当前密码和 MFA 验证码。', 'errors' => $validator->errors()], 422);
        }

        $user = $request->user();
        abort_unless(Hash::check((string) $request->input('current_password'), $user->password), 403, '当前密码不正确。');
        $valid = $user->mfa_secret && app(Google2FA::class)->verifyKey($user->mfa_secret, (string) $request->input('code'), 1);
        abort_unless($valid, 403, 'MFA 验证码不正确。');

        $user->forceFill([
            'mfa_enabled' => false,
            'mfa_secret' => null,
            'mfa_recovery_codes' => null,
        ])->save();
        app(\App\Services\LedgerAdjustmentService::class)->recordAuditEvent(
            $user->tenant_id ? (int) $user->tenant_id : null, (int) $user->id,
            'admin.mfa_disabled', 'admin_user', (string) $user->id, [],
        );

        return response()->json(['mfa_enabled' => false, 'message' => 'MFA 已关闭。']);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(['user' => $this->safeUser($request->user())]);
    }

    public function logout(Request $request): JsonResponse
    {
        $user = $request->user();
        DB::transaction(function () use ($user): void {
            $user->currentAccessToken()?->delete();
            app(\App\Services\LedgerAdjustmentService::class)->recordAuditEvent(
                $user->tenant_id ? (int) $user->tenant_id : null,
                (int) $user->id,
                'admin.logout',
                'admin_user',
                (string) $user->id,
                [],
            );
        }, 3);

        return response()->json(['message' => '已安全退出。'])->withCookie($this->clearAuthCookie());
    }

    private function issueToken(AdminUser $user): JsonResponse
    {
        $token = DB::transaction(function () use ($user) {
            $user->forceFill(['last_login_at' => now()])->save();
            $token = $user->createToken('admin-console', ['admin'], now()->addHours(8));
            app(\App\Services\LedgerAdjustmentService::class)->recordAuditEvent(
                $user->tenant_id ? (int) $user->tenant_id : null,
                (int) $user->id,
                'admin.login',
                'admin_user',
                (string) $user->id,
                ['auth_method' => 'password'],
            );

            return $token;
        }, 3);

        return response()->json([
            'token_type' => 'Cookie',
            'expires_at' => $token->accessToken->expires_at,
            'user' => $this->safeUser($user),
        ])->withCookie($this->authCookie($token->plainTextToken));
    }

    private function authCookie(string $plainToken): \Symfony\Component\HttpFoundation\Cookie
    {
        $secure = app()->environment('production') || (bool) config('session.secure');

        return cookie(
            'airphone_admin_auth',
            Crypt::encryptString($plainToken),
            480,
            '/api/admin',
            config('session.domain'),
            $secure,
            true,
            false,
            'lax',
        );
    }

    private function clearAuthCookie(): \Symfony\Component\HttpFoundation\Cookie
    {
        $secure = app()->environment('production') || (bool) config('session.secure');

        return cookie(
            'airphone_admin_auth',
            '',
            -262800,
            '/api/admin',
            config('session.domain'),
            $secure,
            true,
            false,
            'lax',
        );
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
            'permissions' => $user->is_super_admin ? ['*'] : DB::table('admin_user_roles')
                ->join('admin_role_permissions', 'admin_role_permissions.role_id', '=', 'admin_user_roles.role_id')
                ->join('admin_permissions', 'admin_permissions.id', '=', 'admin_role_permissions.permission_id')
                ->where('admin_user_roles.admin_user_id', $user->id)
                ->where('admin_user_roles.tenant_id', $user->tenant_id)
                ->pluck('admin_permissions.code')->all(),
        ];
    }
}
