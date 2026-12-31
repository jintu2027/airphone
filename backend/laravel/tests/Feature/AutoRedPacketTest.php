<?php

namespace Tests\Feature;

use Airphone\AutoRedPacketService;
use Airphone\RedPacketService;
use Airphone\TelegramBot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PDO;
use Tests\TestCase;

class AutoRedPacketTest extends TestCase
{
    use RefreshDatabase;

    public function test_explicit_authorization_and_budgets_gate_scheduled_packet_creation_atomically(): void
    {
        [$tenantId, $chatId, $userId] = $this->createBoundGroup('10.0000');
        $pdo = DB::connection()->getPdo();
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $service = new AutoRedPacketService($pdo, new RedPacketService($pdo));

        $service->authorize($tenantId, $chatId, $userId, '2.0000', '4.0000', '6.0000', 'UTC');
        $scheduleId = $service->schedule($tenantId, $chatId, $userId, '2.0000', 2, 1, 2);
        DB::table('auto_red_packet_schedules')->where('id', $scheduleId)->update([
            'next_run_at' => now()->subMinute()->format('Y-m-d H:i:s'),
        ]);

        $this->assertSame(1, $service->runDue());
        $this->assertDatabaseCount('red_packets', 1);
        $this->assertDatabaseCount('telegram_outbox', 1);
        $this->assertDatabaseHas('auto_red_packet_runs', ['schedule_id' => $scheduleId, 'status' => 'completed']);
        $this->assertSame(0, bccomp((string) DB::table('user_wallets')->where('tenant_id', $tenantId)->where('telegram_user_id', $userId)->value('available'), '8.0000', 4));
        $this->assertSame(0, bccomp((string) DB::table('user_wallets')->where('tenant_id', $tenantId)->where('telegram_user_id', $userId)->value('frozen'), '2.0000', 4));
        $this->assertSame(0, bccomp((string) DB::table('auto_red_packet_authorizations')->where('tenant_id', $tenantId)->value('daily_spent'), '2.0000', 4));

        DB::table('auto_red_packet_schedules')->where('id', $scheduleId)->update([
            'next_run_at' => now()->subMinutes(2) ->format('Y-m-d H:i:s'),
        ]);
        $this->assertSame(1, $service->runDue());
        $this->assertDatabaseCount('red_packets', 2);
        $this->assertSame(0, bccomp((string) DB::table('auto_red_packet_authorizations')->where('tenant_id', $tenantId)->value('total_spent'), '4.0000', 4));

        DB::table('auto_red_packet_schedules')->where('id', $scheduleId)->update([
            'next_run_at' => now()->subMinutes(3) ->format('Y-m-d H:i:s'),
        ]);
        $this->assertSame(0, $service->runDue());
        $this->assertDatabaseCount('red_packets', 2);
        $this->assertSame('active', DB::table('auto_red_packet_schedules')->where('id', $scheduleId)->value('status'));
        $this->assertGreaterThan(now()->timestamp, strtotime((string) DB::table('auto_red_packet_schedules')->where('id', $scheduleId)->value('next_run_at')));
    }

    public function test_multiple_schedules_cannot_exceed_shared_total_budget(): void
    {
        [$tenantId, $chatId, $userId] = $this->createBoundGroup('10.0000');
        $pdo = DB::connection()->getPdo();
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $service = new AutoRedPacketService($pdo, new RedPacketService($pdo));

        $service->authorize($tenantId, $chatId, $userId, '2.0000', '3.0000', '3.0000', 'UTC');
        $first = $service->schedule($tenantId, $chatId, $userId, '2.0000', 1, 1, 2);
        $second = $service->schedule($tenantId, $chatId, $userId, '2.0000', 1, 1, 2);
        DB::table('auto_red_packet_schedules')->whereIn('id', [$first, $second])->update([
            'next_run_at' => now()->subMinute()->format('Y-m-d H:i:s'),
        ]);

        $this->assertSame(1, $service->runDue());
        $this->assertDatabaseCount('red_packets', 1);
        $this->assertSame(0, bccomp((string) DB::table('auto_red_packet_authorizations')->where('tenant_id', $tenantId)->value('total_spent'), '2.0000', 4));
        $this->assertSame(0, bccomp((string) DB::table('auto_red_packet_authorizations')->where('tenant_id', $tenantId)->value('daily_spent'), '2.0000', 4));
        $this->assertSame('completed', DB::table('auto_red_packet_schedules')->where('id', $first)->value('status'));
        $this->assertSame('budget_exhausted', DB::table('auto_red_packet_schedules')->where('id', $second)->value('status'));
    }

    public function test_multiple_schedules_share_the_same_daily_budget(): void
    {
        [$tenantId, $chatId, $userId] = $this->createBoundGroup('10.0000');
        $pdo = DB::connection()->getPdo();
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $service = new AutoRedPacketService($pdo, new RedPacketService($pdo));

        $service->authorize($tenantId, $chatId, $userId, '2.0000', '3.0000', '10.0000', 'UTC');
        $first = $service->schedule($tenantId, $chatId, $userId, '2.0000', 1, 1, 2);
        $second = $service->schedule($tenantId, $chatId, $userId, '2.0000', 1, 1, 2);
        DB::table('auto_red_packet_schedules')->whereIn('id', [$first, $second])->update([
            'next_run_at' => now()->subMinute()->format('Y-m-d H:i:s'),
        ]);

        $this->assertSame(1, $service->runDue());
        $this->assertDatabaseCount('red_packets', 1);
        $this->assertSame(0, bccomp((string) DB::table('auto_red_packet_authorizations')->where('tenant_id', $tenantId)->value('daily_spent'), '2.0000', 4));
        $this->assertSame(0, bccomp((string) DB::table('auto_red_packet_authorizations')->where('tenant_id', $tenantId)->value('total_spent'), '2.0000', 4));
        $this->assertSame('completed', DB::table('auto_red_packet_schedules')->where('id', $first)->value('status'));
        $this->assertSame('active', DB::table('auto_red_packet_schedules')->where('id', $second)->value('status'));
        $this->assertGreaterThan(now()->timestamp, strtotime((string) DB::table('auto_red_packet_schedules')->where('id', $second)->value('next_run_at')));
    }

    public function test_revoking_authorization_cancels_all_schedules_and_prevents_new_runs(): void
    {
        [$tenantId, $chatId, $userId] = $this->createBoundGroup('5.0000');
        $pdo = DB::connection()->getPdo();
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $service = new AutoRedPacketService($pdo, new RedPacketService($pdo));

        $service->authorize($tenantId, $chatId, $userId, '1.0000', '2.0000', '5.0000', 'UTC');
        $scheduleId = $service->schedule($tenantId, $chatId, $userId, '1.0000', 1, 1, 1);
        $service->revoke($tenantId, $chatId, $userId);

        DB::table('auto_red_packet_schedules')->where('id', $scheduleId)->update([
            'next_run_at' => now()->subMinute()->format('Y-m-d H:i:s'),
        ]);
        $this->assertSame(0, $service->runDue());
        $this->assertSame('cancelled', DB::table('auto_red_packet_schedules')->where('id', $scheduleId)->value('status'));
        $this->assertDatabaseCount('red_packets', 0);
    }

    public function test_insufficient_u_balance_pauses_schedule_without_spending_budget(): void
    {
        [$tenantId, $chatId, $userId] = $this->createBoundGroup('0.5000');
        $pdo = DB::connection()->getPdo();
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $service = new AutoRedPacketService($pdo, new RedPacketService($pdo));

        $service->authorize($tenantId, $chatId, $userId, '1.0000', '2.0000', '4.0000', 'UTC');
        $scheduleId = $service->schedule($tenantId, $chatId, $userId, '1.0000', 1, 1, 1);
        $this->assertGreaterThan(0, $scheduleId);
        $this->assertDatabaseHas('auto_red_packet_schedules', ['id' => $scheduleId, 'status' => 'active']);
        DB::table('auto_red_packet_schedules')->where('id', $scheduleId)->update([
            'next_run_at' => now()->subMinute()->format('Y-m-d H:i:s'),
        ]);

        $processed = $service->runDue();
        $schedule = DB::table('auto_red_packet_schedules')->where('id', $scheduleId)->first();
        $this->assertSame(0, $processed, (string) ($schedule->last_error ?? 'no scheduler error recorded'));
        $this->assertSame('paused', $schedule->status ?? null);
        $this->assertDatabaseHas('auto_red_packet_runs', ['schedule_id' => $scheduleId, 'status' => 'failed']);
        $this->assertSame(0, bccomp((string) DB::table('auto_red_packet_authorizations')->where('tenant_id', $tenantId)->value('total_spent'), '0.0000', 4));
        $this->assertDatabaseCount('red_packets', 0);
    }

    public function test_only_the_original_telegram_user_can_resume_a_paused_schedule(): void
    {
        [$tenantId, $chatId, $userId] = $this->createBoundGroup('5.0000');
        $pdo = DB::connection()->getPdo();
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $service = new AutoRedPacketService($pdo, new RedPacketService($pdo));

        $service->authorize($tenantId, $chatId, $userId, '1.0000', '2.0000', '4.0000', 'UTC');
        $scheduleId = $service->schedule($tenantId, $chatId, $userId, '1.0000', 1, 5, 1);
        DB::table('auto_red_packet_schedules')->where('id', $scheduleId)->update(['status' => 'paused']);

        try {
            $service->resume($tenantId, $scheduleId, '999999');
            $this->fail('A different Telegram user must not resume this schedule.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('只有计划发起人', $exception->getMessage());
        }

        $service->resume($tenantId, $scheduleId, $userId);
        $this->assertDatabaseHas('auto_red_packet_schedules', ['id' => $scheduleId, 'status' => 'active']);
    }

    public function test_telegram_commands_require_explicit_user_consent_and_allow_revocation(): void
    {
        [$tenantId, $chatId, $userId] = $this->createBoundGroup('10.0000');
        $pdo = DB::connection()->getPdo();
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $bot = (array) DB::table('telegram_bots')->where('tenant_id', $tenantId)->first();
        $telegram = new TelegramBot($pdo, $bot, new RedPacketService($pdo));

        $makeUpdate = static function (int $updateId, string $text) use ($chatId, $userId): array {
            return [
                'update_id' => $updateId,
                'message' => [
                    'message_id' => $updateId,
                    'chat' => ['id' => $chatId, 'type' => 'supergroup', 'title' => 'Auto Packet Group'],
                    'from' => ['id' => (int) $userId, 'is_bot' => false, 'first_name' => 'Authorized User'],
                    'text' => $text,
                ],
            ];
        };

        $telegram->handle($makeUpdate(8101, '/autoauthorize 2 4 6 UTC'));
        $this->assertDatabaseHas('auto_red_packet_authorizations', [
            'tenant_id' => $tenantId,
            'chat_id' => $chatId,
            'telegram_user_id' => $userId,
            'status' => 'active',
            'single_packet_limit' => '2.0000',
            'daily_budget' => '4.0000',
            'total_budget' => '6.0000',
        ]);

        $telegram->handle($makeUpdate(8102, '/autostart 2 2 1 2'));
        $scheduleId = (int) DB::table('auto_red_packet_schedules')
            ->where('tenant_id', $tenantId)
            ->where('owner_telegram_user_id', $userId)
            ->value('id');
        $this->assertGreaterThan(0, $scheduleId);
        $this->assertDatabaseHas('auto_red_packet_schedules', [
            'id' => $scheduleId,
            'status' => 'active',
            'amount' => '2.0000',
        ]);

        $telegram->handle($makeUpdate(8103, '/autostop'));
        $this->assertDatabaseHas('auto_red_packet_authorizations', [
            'tenant_id' => $tenantId,
            'telegram_user_id' => $userId,
            'status' => 'revoked',
        ]);
        $this->assertDatabaseHas('auto_red_packet_schedules', [
            'id' => $scheduleId,
            'status' => 'cancelled',
        ]);
        $this->assertDatabaseCount('telegram_outbox', 3);
    }

    public function test_red_packet_idempotency_key_rejects_changed_creation_payload(): void
    {
        [$tenantId, $chatId, $userId] = $this->createBoundGroup('10.0000');
        $pdo = DB::connection()->getPdo();
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $service = new RedPacketService($pdo);

        $packetId = $service->create($tenantId, $chatId, $userId, '2.0000', 2, 'packet:create:stable-1');
        $this->assertGreaterThan(0, $packetId);

        try {
            $service->create($tenantId, $chatId, $userId, '3.0000', 2, 'packet:create:stable-1');
            $this->fail('A red-packet idempotency key must not be reused with a different amount.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('幂等键已被不同的创建参数使用', $exception->getMessage());
        }

        $this->assertDatabaseCount('red_packets', 1);
        $this->assertDatabaseCount('ledger_entries', 1);
        $wallet = DB::table('user_wallets')
            ->where('tenant_id', $tenantId)
            ->where('chat_id', $chatId)
            ->where('telegram_user_id', $userId)
            ->first();
        $this->assertSame(0, bccomp((string) $wallet->available, '8.0000', 4));
        $this->assertSame(0, bccomp((string) $wallet->frozen, '2.0000', 4));
    }

    private function createBoundGroup(string $available): array
    {
        $tenantId = DB::table('tenants')->insertGetId([
            'name' => 'Auto Packet Tenant',
            'status' => 'active',
            'created_at' => now(),
        ]);
        $botId = DB::table('telegram_bots')->insertGetId([
            'tenant_id' => $tenantId,
            'bot_username' => 'auto_packet_bot_'.$tenantId,
            'bot_token_encrypted' => 'encrypted-placeholder',
            'webhook_path_secret' => str_repeat((string) ($tenantId % 9 + 1), 48),
            'webhook_secret_hash' => hash('sha256', str_repeat('e', 48)),
            'status' => 'active',
            'created_at' => now(),
        ]);
        $chatId = '-100'.(string)(1234500000 + $tenantId);
        $userId = (string)(30000 + $tenantId);
        DB::table('telegram_groups')->insert([
            'tenant_id' => $tenantId,
            'bot_id' => $botId,
            'chat_id' => $chatId,
            'title' => 'Auto Packet Group',
            'status' => 'active',
            'bound_by_telegram_user_id' => $userId,
            'bound_at' => now(),
        ]);
        DB::table('user_wallets')->insert([
            'tenant_id' => $tenantId,
            'chat_id' => $chatId,
            'telegram_user_id' => $userId,
            'available' => $available,
            'frozen' => '0.0000',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [$tenantId, $chatId, $userId];
    }
}
