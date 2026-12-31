<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Services\TenantServiceCreditService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TenantServiceBillingTest extends TestCase
{
    use RefreshDatabase;

    public function test_service_credit_and_usage_are_idempotent_and_separate_from_group_u(): void
    {
        [$tenantId, $walletId] = $this->createTenantWallet('Billing Tenant', '5.0000');
        $planId = $this->createPlan($tenantId, '0.50000000');
        $service = app(TenantServiceCreditService::class);

        $credit = $service->credit($tenantId, '10.0000', 'payment:verified:order-1001');
        $replay = $service->credit($tenantId, '10.0000', 'payment:verified:order-1001');
        $this->assertSame('15.0000', $credit['balance']);
        $this->assertTrue($replay['replayed']);

        $usage = $service->recordUsage($tenantId, 'telegram_update', '3', 'telegram:update:bot-1:3001');
        $usageReplay = $service->recordUsage($tenantId, 'telegram_update', '3.000000', 'telegram:update:bot-1:3001');

        $this->assertSame('charged', $usage['status']);
        $this->assertSame('1.5000', $usage['amount']);
        $this->assertTrue($usageReplay['replayed']);
        $this->assertSame(0, bccomp((string) DB::table('tenant_service_wallets')->where('id', $walletId)->value('balance'), '13.5000', 4));
        $this->assertDatabaseCount('tenant_service_ledger_entries', 2);
        $this->assertDatabaseCount('user_wallets', 0);
        $this->assertSame($planId, (int) DB::table('tenant_subscriptions')->where('tenant_id', $tenantId)->value('plan_id'));
    }

    public function test_insufficient_usage_is_not_charged_until_balance_is_replenished(): void
    {
        [$tenantId, $walletId] = $this->createTenantWallet('Low Balance Tenant', '0.5000');
        $this->createPlan($tenantId, '1.00000000');
        $service = app(TenantServiceCreditService::class);

        $usage = $service->recordUsage($tenantId, 'telegram_update', '1', 'telegram:update:bot-2:4001');
        $this->assertSame('insufficient_balance', $usage['status']);
        $this->assertSame(0, bccomp((string) DB::table('tenant_service_wallets')->where('id', $walletId)->value('balance'), '0.5000', 4));

        $service->credit($tenantId, '2.0000', 'payment:verified:order-2001');
        $retry = $service->retryInsufficientUsage($tenantId, (int) $usage['usage_event_id']);
        $replay = $service->retryInsufficientUsage($tenantId, (int) $usage['usage_event_id']);

        $this->assertSame('charged', $retry['status']);
        $this->assertTrue($replay['replayed']);
        $this->assertSame(0, bccomp((string) DB::table('tenant_service_wallets')->where('id', $walletId)->value('balance'), '1.5000', 4));
        $this->assertDatabaseHas('service_usage_events', [
            'id' => $usage['usage_event_id'],
            'status' => 'charged',
        ]);
        $this->assertDatabaseCount('tenant_service_ledger_entries', 2);
    }

    public function test_unpriced_usage_is_recorded_without_debiting_the_service_wallet(): void
    {
        [$tenantId, $walletId] = $this->createTenantWallet('Unpriced Tenant', '8.0000');
        $this->createPlan($tenantId, null);
        $service = app(TenantServiceCreditService::class);

        $usage = $service->recordUsage($tenantId, 'telegram_update', '2', 'telegram:update:bot-3:5001');

        $this->assertSame('unpriced', $usage['status']);
        $this->assertSame('0.0000', $usage['amount']);
        $this->assertSame(0, bccomp((string) DB::table('tenant_service_wallets')->where('id', $walletId)->value('balance'), '8.0000', 4));
        $this->assertDatabaseCount('tenant_service_ledger_entries', 0);
    }

    public function test_usage_charge_rounds_half_up_without_truncating_fractional_precision(): void
    {
        [$tenantId, $walletId] = $this->createTenantWallet('Rounding Tenant', '1.0000');
        $planId = $this->createPlan($tenantId, '0.12345678');
        $service = app(TenantServiceCreditService::class);

        $usage = $service->recordUsage($tenantId, 'telegram_update', '1', 'telegram:update:rounding:1');

        $this->assertSame('charged', $usage['status']);
        $this->assertSame('0.1235', $usage['amount']);
        $this->assertSame(0, bccomp((string) DB::table('tenant_service_wallets')->where('id', $walletId)->value('balance'), '0.8765', 4));
        $this->assertDatabaseHas('service_usage_events', [
            'tenant_id' => $tenantId,
            'plan_rate_id' => DB::table('service_plan_rates')->where('plan_id', $planId)->value('id'),
            'amount' => '0.1235',
            'status' => 'charged',
        ]);
    }

    public function test_super_admin_can_retry_insufficient_usage_after_service_wallet_credit(): void
    {
        [$tenantId, $walletId] = $this->createTenantWallet('Usage Retry Tenant', '0.5000');
        $this->createPlan($tenantId, '1.00000000');
        $service = app(TenantServiceCreditService::class);
        $usage = $service->recordUsage($tenantId, 'telegram_update', '1', 'telegram:update:retry:1');
        $this->assertSame('insufficient_balance', $usage['status']);

        $service->credit($tenantId, '1.0000', 'payment:verified:retry-1');
        $adminId = DB::table('admin_users')->insertGetId([
            'name' => 'Platform Admin',
            'email' => 'billing-retry-admin@example.test',
            'password' => Hash::make('a-long-test-password'),
            'is_super_admin' => true,
            'is_active' => true,
            'mfa_enabled' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        Sanctum::actingAs(AdminUser::query()->findOrFail($adminId));

        $this->postJson('/api/admin/billing/usage/'.$usage['usage_event_id'].'/retry', [
            'tenant_id' => $tenantId,
        ])->assertOk()
            ->assertJsonPath('data.status', 'charged');

        $this->assertSame(0, bccomp((string) DB::table('tenant_service_wallets')->where('id', $walletId)->value('balance'), '0.5000', 4));
        $this->assertDatabaseHas('service_usage_events', [
            'id' => $usage['usage_event_id'],
            'status' => 'charged',
        ]);
        $this->assertDatabaseCount('tenant_service_ledger_entries', 2);
    }

    public function test_idempotency_keys_reject_reused_keys_with_changed_credit_or_usage_payloads(): void
    {
        [$tenantId] = $this->createTenantWallet('Idempotency Tenant', '5.0000');
        $this->createPlan($tenantId, '0.25000000');
        $service = app(TenantServiceCreditService::class);

        $service->credit($tenantId, '2.0000', 'payment:stable:credit-1');
        try {
            $service->credit($tenantId, '3.0000', 'payment:stable:credit-1');
            $this->fail('A credit idempotency key must not be reused with a different amount.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('different credit payload', $exception->getMessage());
        }

        $service->recordUsage($tenantId, 'telegram_update', '2', 'usage:stable:event-1');
        try {
            $service->recordUsage($tenantId, 'telegram_update', '3', 'usage:stable:event-1');
            $this->fail('A usage idempotency key must not be reused with a different quantity.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('different usage payload', $exception->getMessage());
        }

        $this->assertSame(0, bccomp((string) DB::table('tenant_service_wallets')->where('tenant_id', $tenantId)->value('balance'), '6.5000', 4));
        $this->assertDatabaseCount('tenant_service_ledger_entries', 2);
        $this->assertDatabaseCount('service_usage_events', 1);
    }

    public function test_usage_retry_cannot_charge_another_tenants_wallet_or_event(): void
    {
        [$ownerTenantId] = $this->createTenantWallet('Usage Owner Tenant', '0.1000');
        $this->createPlan($ownerTenantId, '1.00000000');
        $service = app(TenantServiceCreditService::class);
        $usage = $service->recordUsage($ownerTenantId, 'telegram_update', '1', 'usage:owner:event-1');
        $this->assertSame('insufficient_balance', $usage['status']);

        [$otherTenantId] = $this->createTenantWallet('Other Tenant', '20.0000');
        $this->createPlan($otherTenantId, '0.01000000');

        try {
            $service->retryInsufficientUsage($otherTenantId, (int) $usage['usage_event_id']);
            $this->fail('A tenant must not retry another tenant\'s usage event.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Usage event does not exist', $exception->getMessage());
        }

        $this->assertSame(0, bccomp((string) DB::table('tenant_service_wallets')->where('tenant_id', $ownerTenantId)->value('balance'), '0.1000', 4));
        $this->assertSame(0, bccomp((string) DB::table('tenant_service_wallets')->where('tenant_id', $otherTenantId)->value('balance'), '20.0000', 4));
        $this->assertDatabaseHas('service_usage_events', [
            'id' => $usage['usage_event_id'],
            'tenant_id' => $ownerTenantId,
            'status' => 'insufficient_balance',
        ]);
    }

    private function createTenantWallet(string $name, string $balance): array
    {
        $tenantId = DB::table('tenants')->insertGetId([
            'name' => $name,
            'status' => 'active',
            'created_at' => now(),
        ]);
        $walletId = DB::table('tenant_service_wallets')->insertGetId([
            'tenant_id' => $tenantId,
            'currency' => 'USD',
            'balance' => $balance,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [$tenantId, $walletId];
    }

    private function createPlan(int $tenantId, ?string $unitPrice): int
    {
        $planId = DB::table('service_plans')->insertGetId([
            'code' => 'test-plan-'.$tenantId,
            'name' => 'Test pay as you go',
            'currency' => 'USD',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('tenant_subscriptions')->insert([
            'tenant_id' => $tenantId,
            'plan_id' => $planId,
            'status' => 'active',
            'starts_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        if ($unitPrice !== null) {
            DB::table('service_plan_rates')->insert([
                'plan_id' => $planId,
                'meter_code' => 'telegram_update',
                'unit_name' => 'update',
                'unit_price' => $unitPrice,
                'billing_unit' => '1.000000',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return $planId;
    }
}
