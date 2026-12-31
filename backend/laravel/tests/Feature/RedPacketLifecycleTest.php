<?php

namespace Tests\Feature;

use Airphone\RedPacketService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PDO;
use RuntimeException;
use Tests\TestCase;

class RedPacketLifecycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_duplicate_claim_is_idempotent_and_never_transfers_twice(): void
    {
        [$tenantId, $chatId, $ownerId] = $this->createOwnerWallet('5.0000');
        $service = $this->service();

        $packetId = $service->create($tenantId, $chatId, $ownerId, '3.0000', 3, 'lifecycle:claim:1');
        $firstAmount = $service->claim($tenantId, $packetId, $chatId, 'claimer-1');
        $retryAmount = $service->claim($tenantId, $packetId, $chatId, 'claimer-1');

        $this->assertSame(0, bccomp($firstAmount, $retryAmount, 4), 'A duplicate claim must return the same numeric amount regardless of database decimal string formatting.');
        $this->assertDatabaseCount('red_packet_claims', 1);
        $this->assertDatabaseCount('ledger_entries', 3);

        $owner = DB::table('user_wallets')->where('tenant_id', $tenantId)->where('telegram_user_id', $ownerId)->first();
        $claimer = DB::table('user_wallets')->where('tenant_id', $tenantId)->where('telegram_user_id', 'claimer-1')->first();
        $this->assertSame(0, bccomp((string) $owner->available, '2.0000', 4));
        $expectedFrozen = bcsub('3.0000', $firstAmount, 4);
        $this->assertSame(0, bccomp((string) $owner->frozen, $expectedFrozen, 4));
        $this->assertSame(0, bccomp((string) $claimer->available, $firstAmount, 4));
    }

    public function test_partial_claim_then_owner_cancel_refunds_only_unclaimed_amount(): void
    {
        [$tenantId, $chatId, $ownerId] = $this->createOwnerWallet('10.0000');
        $service = $this->service();

        $packetId = $service->create($tenantId, $chatId, $ownerId, '6.0000', 2, 'lifecycle:cancel:1');
        $claimed = $service->claim($tenantId, $packetId, $chatId, 'claimer-2');
        $result = $service->cancel($tenantId, $packetId, $chatId, $ownerId);

        $this->assertStringStartsWith('cancelled:', $result);
        $this->assertDatabaseHas('red_packets', ['id' => $packetId, 'status' => 'cancelled', 'remaining_amount' => '0.0000']);
        $this->assertDatabaseCount('red_packet_claims', 1);

        $owner = DB::table('user_wallets')->where('tenant_id', $tenantId)->where('telegram_user_id', $ownerId)->first();
        $claimer = DB::table('user_wallets')->where('tenant_id', $tenantId)->where('telegram_user_id', 'claimer-2')->first();
        $this->assertSame(0, bccomp((string) $owner->frozen, '0.0000', 4));
        $this->assertSame(0, bccomp((string) $claimer->available, $claimed, 4));
        $totalAvailable = bcadd((string) $owner->available, (string) $claimer->available, 4);
        $this->assertSame(0, bccomp($totalAvailable, '10.0000', 4));
        $this->assertDatabaseCount('ledger_entries', 4);
    }

    public function test_expired_packet_claim_refunds_frozen_balance_exactly_once(): void
    {
        [$tenantId, $chatId, $ownerId] = $this->createOwnerWallet('7.0000');
        $service = $this->service();

        $packetId = $service->create($tenantId, $chatId, $ownerId, '3.0000', 1, 'lifecycle:expire:1');
        DB::table('red_packets')->where('id', $packetId)->update(['expires_at' => now()->subMinute()]);

        try {
            $service->claim($tenantId, $packetId, $chatId, 'claimer-3');
            $this->fail('An expired packet cannot be claimed.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('红包已过期', $exception->getMessage());
        }

        $this->assertDatabaseHas('red_packets', ['id' => $packetId, 'status' => 'expired', 'remaining_amount' => '0.0000']);
        $owner = DB::table('user_wallets')->where('tenant_id', $tenantId)->where('telegram_user_id', $ownerId)->first();
        $this->assertSame(0, bccomp((string) $owner->available, '7.0000', 4));
        $this->assertSame(0, bccomp((string) $owner->frozen, '0.0000', 4));
        $this->assertDatabaseCount('ledger_entries', 2);
        $this->assertDatabaseCount('red_packet_claims', 0);

        $this->assertSame(0, $service->expireDue());
        $this->assertDatabaseCount('ledger_entries', 2);
    }

    private function service(): RedPacketService
    {
        $pdo = DB::connection()->getPdo();
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

        return new RedPacketService($pdo);
    }

    private function createOwnerWallet(string $available): array
    {
        $tenantId = DB::table('tenants')->insertGetId([
            'name' => 'Packet Lifecycle Tenant',
            'status' => 'active',
            'created_at' => now(),
        ]);
        $chatId = '-100'.(string) (880000000 + $tenantId);
        $ownerId = (string) (770000 + $tenantId);

        DB::table('user_wallets')->insert([
            'tenant_id' => $tenantId,
            'chat_id' => $chatId,
            'telegram_user_id' => $ownerId,
            'available' => $available,
            'frozen' => '0.0000',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [$tenantId, $chatId, $ownerId];
    }
}
