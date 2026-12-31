<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_super_admin_can_create_admins_and_manage_custom_rbac_roles(): void
    {
        $tenantId = DB::table('tenants')->insertGetId([
            'name' => 'Admin Management Tenant',
            'status' => 'active',
            'created_at' => now(),
        ]);
        $superAdminId = DB::table('admin_users')->insertGetId([
            'name' => 'Platform Admin',
            'email' => 'rbac-super@example.test',
            'password' => bcrypt('a-long-test-password'),
            'is_super_admin' => true,
            'is_active' => true,
            'mfa_enabled' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        Sanctum::actingAs(AdminUser::query()->findOrFail($superAdminId));

        $operatorRoleId = (int) DB::table('admin_roles')->where('code', 'tenant-operator')->value('id');
        $create = $this->postJson('/api/admin/admins', [
            'tenant_id' => $tenantId,
            'name' => 'Tenant Operator',
            'email' => 'operator@example.test',
            'password' => 'a-very-long-initial-password',
            'role_ids' => [$operatorRoleId],
        ])->assertCreated()
            ->assertJsonPath('data.tenant_id', $tenantId);

        $adminId = (int) $create->json('data.id');
        $this->assertDatabaseHas('admin_user_roles', [
            'admin_user_id' => $adminId,
            'role_id' => $operatorRoleId,
            'tenant_id' => $tenantId,
        ]);

        $this->getJson('/api/admin/admins?tenant_id='.$tenantId)
            ->assertOk()
            ->assertJsonPath('data.data.0.email', 'operator@example.test');

        $this->postJson('/api/admin/roles', [
            'tenant_id' => $tenantId,
            'name' => 'Finance Reader',
            'description' => 'Read-only finance access',
            'permission_codes' => ['dashboard.view', 'groups.view'],
        ])->assertCreated()
            ->assertJsonPath('data.name', 'Finance Reader');

        $customRoleId = (int) DB::table('admin_roles')
            ->where('tenant_id', $tenantId)
            ->where('name', 'Finance Reader')
            ->value('id');

        $this->putJson('/api/admin/admins/'.$adminId.'/roles', [
            'tenant_id' => $tenantId,
            'role_ids' => [$customRoleId],
        ])->assertOk();

        $this->assertDatabaseHas('admin_user_roles', [
            'admin_user_id' => $adminId,
            'role_id' => $customRoleId,
            'tenant_id' => $tenantId,
        ]);
        $this->assertDatabaseHas('admin_audit_events', [
            'tenant_id' => $tenantId,
            'action' => 'admin.created',
            'subject_type' => 'admin_user',
            'subject_id' => (string) $adminId,
        ]);
        $this->assertDatabaseHas('admin_audit_events', [
            'tenant_id' => $tenantId,
            'action' => 'role.created',
            'subject_type' => 'admin_role',
            'subject_id' => (string) $customRoleId,
        ]);
        $this->assertDatabaseHas('admin_audit_events', [
            'tenant_id' => $tenantId,
            'action' => 'admin.roles_updated',
            'subject_type' => 'admin_user',
            'subject_id' => (string) $adminId,
        ]);

        $this->deleteJson('/api/admin/roles/'.$customRoleId.'?tenant_id='.$tenantId)
            ->assertStatus(409);
    }
}
