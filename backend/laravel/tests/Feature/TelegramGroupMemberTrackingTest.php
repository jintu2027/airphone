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

    public function test_chat_member_updates_track_join_leave_and_bot_removal(): void
    {
        $tenantId = DB::table('tenants')->insertGetId([
            'name' => 'Membership Lifecycle Tenant',
            'status' => 'active',
            'created_at' => now(),
        ]);
        $botId = DB::table('telegram_bots')->insertGetId([
            'tenant_id' => $tenantId,
            'bot_username' => 'membership_lifecycle_bot',
            'bot_token_encrypted' => 'encrypted-placeholder',
            'webhook_path_secret' => str_repeat('e', 48),
            'webhook_secret_hash' => hash('sha256', str_repeat('f', 48)),
            'status' => 'active',
            'created_at' => now(),
        ]);
        $chatId = '-1001234500003';
        DB::table('telegram_groups')->insert([
            'tenant_id' => $tenantId,
            'bot_id' => $botId,
            'chat_id' => $chatId,
            'title' => 'Membership Lifecycle Group',
            'status' => 'active',
            'bound_by_telegram_user_id' => '100',
            'bound_at' => now(),
        ]);

        $pdo = DB::connection()->getPdo();
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $bot = (array) DB::table('telegram_bots')->where('id', $botId)->first();
        $telegram = new TelegramBot($pdo, $bot);
        $member = ['id' => 20003, 'is_bot' => false, 'first_name' => 'Jordan', 'username' => 'jordan_member'];

        $telegram->handle([
            'update_id' => 7201,
            'chat_member' => [
                'chat' => ['id' => $chatId, 'type' => 'supergroup', 'title' => 'Membership Lifecycle Group'],
                'from' => ['id' => 100, 'is_bot' => false],
                'old_chat_member' => ['user' => $member, 'status' => 'left'],
                'new_chat_member' => ['user' => $member, 'status' => 'member'],
            ],
        ]);
        $this->assertDatabaseHas('telegram_group_members', [
            'chat_id' => $chatId,
            'telegram_user_id' => '20003',
            'member_status' => 'member',
            'is_member' => true,
            'is_admin' => false,
            'membership_verified' => true,
        ]);

        $telegram->handle([
            'update_id' => 7202,
            'chat_member' => [
                'chat' => ['id' => $chatId, 'type' => 'supergroup', 'title' => 'Membership Lifecycle Group'],
                'from' => ['id' => 100, 'is_bot' => false],
                'old_chat_member' => ['user' => $member, 'status' => 'member'],
                'new_chat_member' => ['user' => $member, 'status' => 'administrator'],
            ],
        ]);
        $this->assertDatabaseHas('telegram_group_members', [
            'chat_id' => $chatId,
            'telegram_user_id' => '20003',
            'member_status' => 'administrator',
            'is_member' => true,
            'is_admin' => true,
        ]);

        $telegram->handle([
            'update_id' => 7203,
            'chat_member' => [
                'chat' => ['id' => $chatId, 'type' => 'supergroup', 'title' => 'Membership Lifecycle Group'],
                'from' => ['id' => 100, 'is_bot' => false],
                'old_chat_member' => ['user' => $member, 'status' => 'administrator'],
                'new_chat_member' => ['user' => $member, 'status' => 'left'],
            ],
        ]);
        $this->assertDatabaseHas('telegram_group_members', [
            'chat_id' => $chatId,
            'telegram_user_id' => '20003',
            'member_status' => 'left',
            'is_member' => false,
            'is_admin' => false,
        ]);

        $telegram->handle([
            'update_id' => 7204,
            'my_chat_member' => [
                'chat' => ['id' => $chatId, 'type' => 'supergroup', 'title' => 'Membership Lifecycle Group'],
                'from' => ['id' => 100, 'is_bot' => false],
                'old_chat_member' => ['user' => ['id' => $botId, 'is_bot' => true], 'status' => 'member'],
                'new_chat_member' => ['user' => ['id' => $botId, 'is_bot' => true], 'status' => 'kicked'],
            ],
        ]);
        $this->assertDatabaseHas('telegram_groups', [
            'tenant_id' => $tenantId,
            'chat_id' => $chatId,
            'status' => 'disabled',
            'bot_member_status' => 'kicked',
        ]);
    }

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
            'member_status' => 'observed',
            'is_member' => true,
            'membership_verified' => false,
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
