<?php

namespace Tests\Feature;

use App\Services\LedgerAdjustmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Tests\TestCase;

class LedgerAdjustmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_group_wallet_adjustment_requires_two_admins_and_writes_audit_chain(): void
    {
        $tenantId = DB::table('tenants')->insertGetId([
            'name' => 'Dual Control Tenant', 'status' => 'active', 'created_at' => now(),
        ]);
        $walletId = DB::table('user_wallets')->insertGetId([
            'tenant_id' => $tenantId, 'chat_id' => '-1001234567890', 'telegram_user_id' => '7001',
            'available' => '5.0000', 'frozen' => '1.0000', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $requester = $this->createAdmin('adjust-requester@example.test');
        $approver = $this->createAdmin('adjust-approver@example.test');
        $service = app(LedgerAdjustmentService::class);

        $created = $service->createRequest(
            $tenantId, 'group_u', $walletId, null, '2.0000', '0.0000',
            'Correct verified opening balance', 'case://finance/1001', 'adjust-group-1001', $requester,
        );
        $this->assertSame('pending', $created['status']);
        $this->assertDatabaseHas('ledger_adjustment_requests', ['id' => $created['request_id'], 'status' => 'pending']);

        try {
            $service->approve($created['request_id'], $requester);
            $this->fail('The requester must not approve their own adjustment.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('cannot approve their own', $exception->getMessage());
        }

        $approved = $service->approve($created['request_id'], $approver);
        $this->assertSame('applied', $approved['status']);
        $wallet = DB::table('user_wallets')->where('id', $walletId)->first();
        $this->assertSame(0, bccomp((string) $wallet->available, '7.0000', 4));
        $this->assertSame(0, bccomp((string) $wallet->frozen, '1.0000', 4));
        $this->assertDatabaseHas('ledger_entries', [
            'tenant_id' => $tenantId, 'wallet_id' => $walletId, 'entry_type' => 'operator_adjustment',
            'available_delta' => '2.0000', 'frozen_delta' => '0.0000',
            'idempotency_key' => 'adjustment-request:'.$created['request_id'],
        ]);

        $chain = $service->verifyAuditChain();
        $this->assertTrue($chain['valid']);
        $this->assertSame(2, $chain['scanned']);
    }

    public function test_service_wallet_adjustment_is_ledgered_and_cannot_overdraw(): void
    {
        $tenantId = DB::table('tenants')->insertGetId([
            'name' => 'Service Adjustment Tenant', 'status' => 'active', 'created_at' => now(),
        ]);
        $walletId = DB::table('tenant_service_wallets')->insertGetId([
            'tenant_id' => $tenantId, 'currency' => 'USD', 'balance' => '10.0000',
            'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $requester = $this->createAdmin('service-adjust-requester@example.test');
        $approver = $this->createAdmin('service-adjust-approver@example.test');
        $service = app(LedgerAdjustmentService::class);

        $created = $service->createRequest(
            $tenantId, 'service', $walletId, '-3.0000', null, null,
            'Reverse verified duplicate top-up', 'case://stripe/charge-2002', 'adjust-service-2002', $requester,
        );
        $service->approve($created['request_id'], $approver);

        $wallet = DB::table('tenant_service_wallets')->where('id', $walletId)->first();
        $this->assertSame(0, bccomp((string) $wallet->balance, '7.0000', 4));
        $this->assertDatabaseHas('tenant_service_ledger_entries', [
            'tenant_id' => $tenantId, 'wallet_id' => $walletId, 'entry_type' => 'adjustment',
            'amount_delta' => '-3.0000', 'balance_after' => '7.0000',
            'idempotency_key' => 'adjustment-request:'.$created['request_id'],
        ]);

        $overdraw = $service->createRequest(
            $tenantId, 'service', $walletId, '-8.0000', null, null,
            'Attempt invalid wallet overdraw', null, 'adjust-service-2003', $requester,
        );
        try {
            $service->approve($overdraw['request_id'], $approver);
            $this->fail('An adjustment must not make the service balance negative.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('negative', $exception->getMessage());
        }
        $this->assertDatabaseHas('ledger_adjustment_requests', ['id' => $overdraw['request_id'], 'status' => 'pending']);
    }

    public function test_audit_hash_chain_detects_event_tampering(): void
    {
        $tenantId = DB::table('tenants')->insertGetId([
            'name' => 'Audit Chain Tenant', 'status' => 'active', 'created_at' => now(),
        ]);
        $walletId = DB::table('tenant_service_wallets')->insertGetId([
            'tenant_id' => $tenantId, 'currency' => 'USD', 'balance' => '1.0000',
            'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $adminId = $this->createAdmin('audit-chain@example.test');
        $service = app(LedgerAdjustmentService::class);
        $created = $service->createRequest(
            $tenantId, 'service', $walletId, '1.0000', null, null,
            'Verified balance correction', 'case://audit/3003', 'adjust-audit-3003', $adminId,
        );

        $this->assertTrue($service->verifyAuditChain()['valid']);
        // MySQL auto-increment values are not rolled back by RefreshDatabase transactions.
        // Locate this test's event by its subject instead of assuming its ID starts at 1.
        $eventId = DB::table('admin_audit_events')
            ->where('subject_type', 'ledger_adjustment_request')
            ->where('subject_id', (string) $created['request_id'])
            ->value('id');
        $this->assertNotNull($eventId);

        // Simulate privileged database-level tampering; the hash chain must detect it.
        $updated = DB::table('admin_audit_events')->where('id', $eventId)->update(['details' => json_encode(['tampered' => true])]);
        $this->assertSame(1, $updated);
        $result = $service->verifyAuditChain();
        $this->assertFalse($result['valid']);
        $this->assertSame('event_hash_mismatch', $result['reason']);
        $this->assertSame((int) $eventId, $result['broken_event_id']);
    }

    private function createAdmin(string $email): int
    {
        return DB::table('admin_users')->insertGetId([
            'name' => 'Finance Admin',
            'email' => $email,
            'password' => Hash::make('a-long-test-password'),
            'is_super_admin' => true,
            'is_active' => true,
            'mfa_enabled' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
