<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Services\LedgerReconciliationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LedgerReconciliationTest extends TestCase
{
    use RefreshDatabase;

    public function test_reconciliation_detects_group_and_service_wallet_ledger_drift(): void
    {
        $tenantId = DB::table('tenants')->insertGetId([
            'name' => 'Reconciliation Tenant',
            'status' => 'active',
            'created_at' => now(),
        ]);
        $groupWalletId = DB::table('user_wallets')->insertGetId([
            'tenant_id' => $tenantId,
            'chat_id' => '-1001234567890',
            'telegram_user_id' => '8001',
            'available' => '5.0000',
            'frozen' => '0.0000',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('ledger_entries')->insert([
            'tenant_id' => $tenantId,
            'wallet_id' => $groupWalletId,
            'entry_type' => 'operator_credit',
            'available_delta' => '5.0000',
            'frozen_delta' => '0.0000',
            'reference_type' => 'operator',
            'reference_id' => 1,
            'idempotency_key' => 'reconcile:group:opening',
            'created_at' => now(),
        ]);

        $serviceWalletId = DB::table('tenant_service_wallets')->insertGetId([
            'tenant_id' => $tenantId,
            'currency' => 'USD',
            'balance' => '10.0000',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('tenant_service_ledger_entries')->insert([
            'tenant_id' => $tenantId,
            'wallet_id' => $serviceWalletId,
            'entry_type' => 'topup',
            'amount_delta' => '10.0000',
            'balance_after' => '10.0000',
            'reference_type' => 'manual_test',
            'reference_id' => '1',
            'idempotency_key' => 'reconcile:service:opening',
            'description' => 'Opening balance for reconciliation test',
            'created_at' => now(),
        ]);

        $service = app(LedgerReconciliationService::class);
        $clean = $service->run(100);
        $this->assertSame('clean', $clean['status']);
        $this->assertSame(0, $clean['discrepancy_count']);

        DB::table('user_wallets')->where('id', $groupWalletId)->update(['available' => '4.0000']);
        DB::table('tenant_service_wallets')->where('id', $serviceWalletId)->update(['balance' => '9.0000']);

        $report = $service->run(100);
        $this->assertSame('attention', $report['status']);
        $this->assertSame(2, $report['discrepancy_count']);
        $this->assertSame(1, $report['checks']['group_wallets']['discrepancies']);
        $this->assertSame(1, $report['checks']['service_wallets']['discrepancies']);
    }


    public function test_reconciliation_detects_paid_topup_amount_mismatch_and_orphaned_topup_ledger(): void
    {
        $tenantId = DB::table('tenants')->insertGetId([
            'name' => 'Payment Reconciliation Tenant',
            'status' => 'active',
            'created_at' => now(),
        ]);
        $walletId = DB::table('tenant_service_wallets')->insertGetId([
            'tenant_id' => $tenantId,
            'currency' => 'USD',
            'balance' => '12.0000',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $orderId = DB::table('payment_orders')->insertGetId([
            'tenant_id' => $tenantId,
            'order_number' => 'reconcile-paid-order-1',
            'amount' => '10.0000',
            'currency' => 'USD',
            'provider' => 'stripe',
            'provider_reference' => 'cs_reconcile_1',
            'status' => 'paid',
            'idempotency_key' => 'reconcile-payment-1',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('tenant_service_ledger_entries')->insert([
            [
                'tenant_id' => $tenantId,
                'wallet_id' => $walletId,
                'entry_type' => 'topup',
                'amount_delta' => '9.0000',
                'balance_after' => '9.0000',
                'reference_type' => 'payment_order',
                'reference_id' => (string) $orderId,
                'idempotency_key' => 'payment-order:'.$orderId,
                'description' => 'Deliberately mismatched payment ledger for reconciliation test',
                'created_at' => now(),
            ],
            [
                'tenant_id' => $tenantId,
                'wallet_id' => $walletId,
                'entry_type' => 'topup',
                'amount_delta' => '3.0000',
                'balance_after' => '12.0000',
                'reference_type' => 'payment_order',
                'reference_id' => '99999999',
                'idempotency_key' => 'orphan-payment-order:99999999',
                'description' => 'Deliberately orphaned top-up ledger for reconciliation test',
                'created_at' => now(),
            ],
        ]);

        $report = app(LedgerReconciliationService::class)->run(100);

        $this->assertSame(1, $report['checks']['paid_topup_amount_mismatch']['discrepancies']);
        $this->assertSame(1, $report['checks']['orphaned_topup_ledger_entries']['discrepancies']);
        $this->assertSame(0, $report['checks']['service_wallets']['discrepancies']);
        $this->assertSame('attention', $report['status']);
    }

    public function test_reconciliation_api_is_restricted_to_platform_super_admin(): void
    {
        $this->getJson('/api/admin/operations/reconciliation')->assertUnauthorized();

        $adminId = DB::table('admin_users')->insertGetId([
            'name' => 'Platform Admin',
            'email' => 'reconcile-super@example.test',
            'password' => Hash::make('a-long-test-password'),
            'is_super_admin' => true,
            'is_active' => true,
            'mfa_enabled' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        Sanctum::actingAs(AdminUser::query()->findOrFail($adminId));

        $this->getJson('/api/admin/operations/reconciliation?limit=50')
            ->assertOk()
            ->assertJsonPath('data.status', 'clean')
            ->assertJsonPath('data.batch_size', 50);
    }
}
