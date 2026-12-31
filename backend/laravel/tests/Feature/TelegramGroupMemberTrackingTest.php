<?php

namespace Tests\Feature;

use Airphone\TelegramBot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PDO;
use Tests\TestCase;

class TelegramGroupMemberTrackingTest extends TestCase
{
    use RefreshDatabase;

    public function test_group_messages_upsert_an_observed_member_without_creating_a_wallet(): void
    {
        $tenantId = DB::table('tenants')->insertGetId([
            'name' => 'Member Tracking Tenant',
            'status' => 'active',
            'created_at' => now(),
        ]);
        $botId = DB::table('telegram_bots')->insertGetId([
            'tenant_id' => $tenantId,
            'bot_username' => 'member_tracking_bot',
            'bot_token_encrypted' => 'encrypted-placeholder',
            'webhook_path_secret' => str_repeat('c', 48),
            'webhook_secret_hash' => hash('sha256', str_repeat('d', 48)),
            'status' => 'active',
            'created_at' => now(),
        ]);
        DB::table('telegram_groups')->insert([
            'tenant_id' => $tenantId,
            'bot_id' => $botId,
            'chat_id' => '-1001234500002',
            'title' => 'Tracking Group',
            'status' => 'active',
            'bound_by_telegram_user_id' => '100',
            'bound_at' => now(),
        ]);

        $pdo = DB::connection()->getPdo();
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $bot = (array) DB::table('telegram_bots')->where('id', $botId)->first();

        $update = [
            'update_id' => 7001,
            'message' => [
                'message_id' => 12,
                'chat' => ['id' => '-1001234500002', 'type' => 'supergroup', 'title' => 'Tracking Group'],
                'from' => [
                    'id' => 20002,
                    'is_bot' => false,
                    'first_name' => 'Morgan',
                    'last_name' => 'Member',
                    'username' => 'morgan_member',
                ],
                'text' => 'ordinary group message',
            ],
        ];

        (new TelegramBot($pdo, $bot))->handle($update);
        (new TelegramBot($pdo, $bot))->handle($update);

        $this->assertDatabaseHas('telegram_group_members', [
            'tenant_id' => $tenantId,
            'chat_id' => '-1001234500002',
            'telegram_user_id' => '20002',
            'username' => 'morgan_member',
            'first_name' => 'Morgan',
            'last_name' => 'Member',
            'last_update_id' => 7001,
        ]);
        $this->assertDatabaseCount('telegram_group_members', 1);
        $this->assertDatabaseCount('user_wallets', 0);
        $this->assertDatabaseHas('telegram_updates', [
            'bot_id' => $botId,
            'update_id' => 7001,
            'status' => 'processed',
        ]);
    }
}
