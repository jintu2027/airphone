<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class AdminAuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_super_admin_login_uses_an_http_only_cookie_and_accesses_the_profile(): void
    {
        AdminUser::query()->create([
            'name' => 'Platform Admin',
            'email' => 'root@example.test',
            'password' => Hash::make('a-very-long-test-password'),
            'is_super_admin' => true,
            'is_active' => true,
        ]);

        $login = $this->postJson('/api/admin/auth/login', [
            'email' => 'ROOT@example.test',
            'password' => 'a-very-long-test-password',
        ])->assertOk()->assertJsonPath('user.is_super_admin', true)->assertJsonMissingPath('access_token');

        $cookie = $login->getCookie('airphone_admin_auth', false);
        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('/api/admin', $cookie->getPath());
        $plainToken = Crypt::decryptString($cookie->getValue());
        $this->assertMatchesRegularExpression('/^[0-9]+\\|[A-Za-z0-9]+$/', $plainToken);

        $this->withHeader('Cookie', 'airphone_admin_auth='.$cookie->getValue())
            ->getJson('/api/admin/auth/me')
            ->assertOk()
            ->assertJsonPath('user.email', 'root@example.test');
    }

    public function test_mfa_login_requires_second_factor_and_accepts_a_single_use_recovery_code(): void
    {
        $user = AdminUser::query()->create([
            'name' => 'MFA Admin',
            'email' => 'mfa@example.test',
            'password' => Hash::make('a-very-long-test-password'),
            'is_super_admin' => true,
            'is_active' => true,
            'mfa_enabled' => true,
        ]);
        $user->forceFill([
            'mfa_secret' => app(Google2FA::class)->generateSecretKey(),
            'mfa_recovery_codes' => [Hash::make('RECOVERY123')],
        ])->save();

        $challenge = $this->postJson('/api/admin/auth/login', [
            'email' => 'mfa@example.test',
            'password' => 'a-very-long-test-password',
        ])->assertStatus(202)->assertJsonPath('code', 'MFA_REQUIRED');

        $token = $challenge->json('challenge_token');
        $this->assertIsString($token);

        $verified = $this->postJson('/api/admin/auth/login/mfa', [
            'challenge_token' => $token,
            'code' => 'RECOVERY123',
        ])->assertOk();

        $this->assertNotNull($verified->getCookie('airphone_admin_auth'));
        $this->assertNull($verified->json('access_token'));
        $this->assertSame([], $user->fresh()->mfa_recovery_codes);
    }



    public function test_mfa_challenge_is_invalidated_after_five_failed_attempts(): void
    {
        $secret = app(Google2FA::class)->generateSecretKey();
        $user = AdminUser::query()->create([
            'name' => 'MFA Lockout Admin',
            'email' => 'mfa-lockout@example.test',
            'password' => Hash::make('a-very-long-test-password'),
            'is_super_admin' => true,
            'is_active' => true,
            'mfa_enabled' => true,
        ]);
        $user->forceFill(['mfa_secret' => $secret])->save();

        $challenge = $this->postJson('/api/admin/auth/login', [
            'email' => 'mfa-lockout@example.test',
            'password' => 'a-very-long-test-password',
        ])->assertStatus(202);
        $challengeToken = $challenge->json('challenge_token');

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/api/admin/auth/login/mfa', [
                'challenge_token' => $challengeToken,
                'code' => '000000',
            ])->assertUnprocessable();
        }

        $this->assertDatabaseCount('admin_mfa_challenges', 0);
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_logout_revokes_the_cookie_token_and_expires_the_cookie(): void
    {
        AdminUser::query()->create([
            'name' => 'Logout Admin',
            'email' => 'logout@example.test',
            'password' => Hash::make('a-very-long-test-password'),
            'is_super_admin' => true,
            'is_active' => true,
        ]);

        $login = $this->postJson('/api/admin/auth/login', [
            'email' => 'logout@example.test',
            'password' => 'a-very-long-test-password',
        ])->assertOk();

        $cookie = $login->getCookie('airphone_admin_auth', false);
        $this->assertNotNull($cookie);
        $plainToken = Crypt::decryptString($cookie->getValue());
        [$tokenId] = explode('|', $plainToken, 2);

        $logout = $this->withHeader('Cookie', 'airphone_admin_auth='.$cookie->getValue())
            ->postJson('/api/admin/auth/logout')
            ->assertOk();

        $clearedCookie = $logout->getCookie('airphone_admin_auth', false);
        $this->assertNotNull($clearedCookie);
        $this->assertLessThan(now()->timestamp, $clearedCookie->getExpiresTime());
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => (int) $tokenId]);
    }

    public function test_admin_origin_middleware_rejects_untrusted_browser_origins(): void
    {
        $this->withHeader('Origin', 'https://attacker.example.test')
            ->postJson('/api/admin/auth/login', [
                'email' => 'nobody@example.test',
                'password' => 'irrelevant',
            ])
            ->assertForbidden();
    }


    public function test_admin_without_mfa_is_limited_to_enrollment_until_mfa_is_enabled(): void
    {
        config(['app.admin_mfa_required' => true]);

        $user = AdminUser::query()->create([
            'name' => 'MFA Enrollment Admin',
            'email' => 'enroll@example.test',
            'password' => Hash::make('a-very-long-test-password'),
            'is_super_admin' => true,
            'is_active' => true,
            'mfa_enabled' => false,
        ]);
        $token = $user->createToken('mfa-enrollment-test')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/admin/tenants')
            ->assertForbidden()
            ->assertJsonPath('code', 'MFA_ENROLLMENT_REQUIRED');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/admin/auth/mfa/setup', ['current_password' => 'a-very-long-test-password'])
            ->assertOk()
            ->assertJsonStructure(['secret', 'otpauth_uri']);
    }

    public function test_disabled_admin_is_rejected_even_if_a_stale_token_still_exists(): void
    {
        $user = AdminUser::query()->create([
            'name' => 'Disabled Admin',
            'email' => 'disabled-admin@example.test',
            'password' => Hash::make('a-very-long-test-password'),
            'is_super_admin' => true,
            'is_active' => true,
            'mfa_enabled' => false,
        ]);
        $token = $user->createToken('stale-session')->plainTextToken;

        $user->forceFill(['is_active' => false])->save();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/admin/auth/me')
            ->assertUnauthorized()
            ->assertJsonPath('message', 'Admin account is disabled.');
    }

    public function test_tenant_admin_without_a_granted_role_fails_closed(): void
    {
        $tenant = Tenant::query()->create([
            'name' => 'No Permission Tenant',
            'status' => 'active',
            'created_at' => now(),
        ]);
        $user = AdminUser::query()->create([
            'name' => 'Unassigned Admin',
            'email' => 'unassigned-admin@example.test',
            'password' => Hash::make('a-very-long-test-password'),
            'tenant_id' => $tenant->id,
            'is_super_admin' => false,
            'is_active' => true,
            'mfa_enabled' => false,
        ]);
        $token = $user->createToken('no-permission')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->getJson('/api/admin/groups')
            ->assertForbidden()
            ->assertJsonPath('message', '没有执行此操作的权限。');
    }

    public function test_role_revocation_takes_effect_without_issuing_a_new_token(): void
    {
        $tenant = Tenant::query()->create([
            'name' => 'Role Revocation Tenant',
            'status' => 'active',
            'created_at' => now(),
        ]);
        $user = AdminUser::query()->create([
            'name' => 'Role Revocation Admin',
            'email' => 'role-revocation@example.test',
            'password' => Hash::make('a-very-long-test-password'),
            'tenant_id' => $tenant->id,
            'is_super_admin' => false,
            'is_active' => true,
            'mfa_enabled' => false,
        ]);
        $roleId = (int) DB::table('admin_roles')
            ->whereNull('tenant_id')
            ->where('code', 'tenant-admin')
            ->value('id');
        DB::table('admin_user_roles')->insert([
            'admin_user_id' => $user->id,
            'role_id' => $roleId,
            'tenant_id' => $tenant->id,
        ]);
        $token = $user->createToken('role-revocation')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->getJson('/api/admin/groups')
            ->assertOk();

        DB::table('admin_user_roles')
            ->where('admin_user_id', $user->id)
            ->where('tenant_id', $tenant->id)
            ->delete();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->getJson('/api/admin/groups')
            ->assertForbidden()
            ->assertJsonPath('message', '没有执行此操作的权限。');
    }

    public function test_tenant_admin_cannot_access_a_different_tenant_scope(): void
    {
        $tenant = Tenant::query()->create([
            'name' => 'Tenant One',
            'status' => 'active',
            'created_at' => now(),
        ]);

        $otherTenant = Tenant::query()->create([
            'name' => 'Tenant Two',
            'status' => 'active',
            'created_at' => now(),
        ]);

        $user = AdminUser::query()->create([
            'name' => 'Tenant Admin',
            'email' => 'tenant@example.test',
            'password' => Hash::make('a-very-long-test-password'),
            'tenant_id' => $tenant->id,
            'is_super_admin' => false,
            'is_active' => true,
        ]);

        $roleId = DB::table('admin_roles')->whereNull('tenant_id')->where('code', 'tenant-admin')->value('id');
        DB::table('admin_user_roles')->insert([
            'admin_user_id' => $user->id,
            'role_id' => $roleId,
            'tenant_id' => $tenant->id,
        ]);

        $token = $user->createToken('test')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->withHeader('X-Tenant-ID', (string) $otherTenant->id)
            ->getJson('/api/admin/tenants')
            ->assertNotFound();

        $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->getJson('/api/admin/tenants')
            ->assertOk()
            ->assertJsonPath('data.data.0.id', $tenant->id);
    }
}
