<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminAuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_super_admin_can_login_and_access_their_profile_with_a_bearer_token(): void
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
        ])->assertOk()->assertJsonPath('user.is_super_admin', true);

        $token = $login->json('access_token');
        $this->assertIsString($token);
        $this->assertNotSame('', $token);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/admin/auth/me')
            ->assertOk()
            ->assertJsonPath('user.email', 'root@example.test');
    }

    public function test_mfa_enabled_account_never_receives_a_token_without_second_factor(): void
    {
        AdminUser::query()->create([
            'name' => 'MFA Admin',
            'email' => 'mfa@example.test',
            'password' => Hash::make('a-very-long-test-password'),
            'is_super_admin' => true,
            'is_active' => true,
            'mfa_enabled' => true,
        ]);

        $this->postJson('/api/admin/auth/login', [
            'email' => 'mfa@example.test',
            'password' => 'a-very-long-test-password',
        ])->assertForbidden()->assertJsonPath('code', 'MFA_REQUIRED');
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
