<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Services\TenantServiceCreditService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ServicePlanManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_super_admin_can_configure_a_rate_and_assign_the_plan_before_usage_is_charged(): void
    {
        $tenantId = DB::table('tenants')->insertGetId([
            'name' => 'Plan Assignment Tenant',
            'status' => 'active',
            'created_at' => now(),
        ]);
        DB::table('tenant_service_wallets')->insert([
            'tenant_id' => $tenantId,
            'currency' => 'USD',
            'balance' => '3.0000',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $adminId = DB::table('admin_users')->insertGetId([
            'name' => 'Platform Admin',
            'email' => 'plan-admin@example.test',
            'password' => Hash::make('a-long-test-password'),
            'is_super_admin' => true,
            'is_active' => true,
            'mfa_enabled' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        Sanctum::actingAs(AdminUser::query()->findOrFail($adminId));

        $plan = $this->postJson('/api/admin/billing/plans', [
            'code' => 'business-metered',
            'name' => 'Business Metered',
            'description' => 'Usage-based service plan',
            'currency' => 'USD',
        ])->assertCreated()->json('data');
        $planId = (int) $plan['id'];

        $this->putJson('/api/admin/billing/plans/'.$planId.'/rates/telegram_update', [
            'unit_name' => 'update',
            'unit_price' => '0.25000000',
            'billing_unit' => '1.000000',
            'is_active' => true,
        ])->assertOk();

        $this->putJson('/api/admin/billing/tenants/'.$tenantId.'/subscription', [
            'plan_id' => $planId,
            'status' => 'active',
        ])->assertOk();

        $usage = app(TenantServiceCreditService::class)->recordUsage(
            $tenantId,
            'telegram_update',
            '2',
            'plan-test:telegram-update:9001',
        );

        $this->assertSame('charged', $usage['status']);
        $this->assertSame('0.5000', $usage['amount']);
        $this->assertSame('2.5000', $usage['balance']);
        $this->assertDatabaseHas('tenant_subscriptions', [
            'tenant_id' => $tenantId,
            'plan_id' => $planId,
            'status' => 'active',
        ]);
    }
}
