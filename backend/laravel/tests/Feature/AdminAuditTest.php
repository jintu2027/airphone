<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Services\LedgerAdjustmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminAuditTest extends TestCase
{
    use RefreshDatabase;

    public function test_super_admin_can_filter_audit_history_and_verify_the_chain(): void
    {
        $tenantId = DB::table('tenants')->insertGetId([
            'name' => 'Audit History Tenant',
            'status' => 'active',
            'created_at' => now(),
        ]);
        $adminId = DB::table('admin_users')->insertGetId([
            'name' => 'Audit Platform Admin',
            'email' => 'audit-platform-admin@example.test',
            'password' => Hash::make('a-long-test-password'),
            'is_super_admin' => true,
            'is_active' => true,
            'mfa_enabled' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::transaction(function () use ($tenantId, $adminId): void {
            $audit = app(LedgerAdjustmentService::class);
            $audit->recordAuditEvent($tenantId, $adminId, 'tenant.suspended', 'tenant', (string) $tenantId, [
                'previous_status' => 'active',
                'new_status' => 'suspended',
                'reason' => 'Compliance review requested by platform operations',
            ]);
            $audit->recordAuditEvent($tenantId, $adminId, 'tenant.restored', 'tenant', (string) $tenantId, [
                'previous_status' => 'suspended',
                'new_status' => 'active',
                'reason' => 'Compliance review completed',
            ]);
        });

        Sanctum::actingAs(AdminUser::query()->findOrFail($adminId));
        $this->getJson('/api/admin/operations/audit-events?tenant_id='.$tenantId.'&action=tenant.suspended')
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.action', 'tenant.suspended')
            ->assertJsonPath('data.data.0.actor_name', 'Audit Platform Admin')
            ->assertJsonPath('data.data.0.details.new_status', 'suspended');

        $this->getJson('/api/admin/operations/audit-chain/verify')
            ->assertOk()
            ->assertJsonPath('data.valid', true)
            ->assertJsonPath('data.scanned', 2);
    }

    public function test_tenant_admin_cannot_view_platform_audit_history(): void
    {
        $tenantId = DB::table('tenants')->insertGetId([
            'name' => 'Restricted Audit Tenant',
            'status' => 'active',
            'created_at' => now(),
        ]);
        $adminId = DB::table('admin_users')->insertGetId([
            'tenant_id' => $tenantId,
            'name' => 'Tenant Operator',
            'email' => 'audit-tenant-operator@example.test',
            'password' => Hash::make('a-long-test-password'),
            'is_super_admin' => false,
            'is_active' => true,
            'mfa_enabled' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Sanctum::actingAs(AdminUser::query()->findOrFail($adminId));
        $this->getJson('/api/admin/operations/audit-events')->assertForbidden();
    }
}
