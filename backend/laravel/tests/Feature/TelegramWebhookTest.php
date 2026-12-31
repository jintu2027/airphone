<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TelegramWebhookTest extends TestCase
{
    use RefreshDatabase;

    public function test_authenticated_start_update_is_processed_and_outboxed(): void
    {
        $tenantId = DB::table('tenants')->insertGetId([
            'name' => 'Webhook Test Tenant',
            'status' => 'active',
            'created_at' => now(),
        ]);
        $pathSecret = str_repeat('a', 48);
        $headerSecret = str_repeat('b', 48);
        $botId = DB::table('telegram_bots')->insertGetId([
            'tenant_id' => $tenantId,
            'bot_username' => 'webhook_test_bot',
            'bot_token_encrypted' => 'not-used-by-outbox',
            'webhook_path_secret' => $pathSecret,
            'webhook_secret_hash' => hash('sha256', $headerSecret),
            'status' => 'active',
            'created_at' => now(),
        ]);

        $planId = DB::table('service_plans')->insertGetId([
            'code' => 'webhook-payg',
            'name' => 'Webhook PAYG',
            'currency' => 'USD',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('tenant_service_wallets')->insert([
            'tenant_id' => $tenantId,
            'currency' => 'USD',
            'balance' => '1.0000',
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

        $this->withHeader('X-Telegram-Bot-Api-Secret-Token', $headerSecret)
            ->postJson('/api/telegram/webhook/'.$pathSecret, [
                'update_id' => 987654,
                'message' => [
                    'chat' => ['id' => -1001234567890, 'type' => 'private'],
                    'from' => ['id' => 123456789],
                    'text' => '/start',
                ],
            ])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertDatabaseHas('telegram_updates', [
            'bot_id' => $botId,
            'update_id' => 987654,
            'status' => 'processed',
        ]);
        $this->assertDatabaseHas('telegram_outbox', [
            'bot_id' => $botId,
            'method' => 'sendMessage',
            'status' => 'pending',
        ]);
        $this->assertDatabaseHas('service_usage_events', [
            'tenant_id' => $tenantId,
            'meter_code' => 'telegram_update',
            'idempotency_key' => 'telegram-update:'.$botId.':987654',
            'status' => 'unpriced',
        ]);

        // Telegram may redeliver the same update after a network timeout.
        // The webhook must acknowledge it without repeating business effects
        // or creating another billable usage event.
        $this->withHeader('X-Telegram-Bot-Api-Secret-Token', $headerSecret)
            ->postJson('/api/telegram/webhook/'.$pathSecret, [
                'update_id' => 987654,
                'message' => [
                    'chat' => ['id' => -1001234567890, 'type' => 'private'],
                    'from' => ['id' => 123456789],
                    'text' => '/start',
                ],
            ])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertDatabaseCount('telegram_updates', 1);
        $this->assertDatabaseCount('service_usage_events', 1);
        $this->assertDatabaseCount('telegram_outbox', 1);
        $this->assertDatabaseHas('telegram_updates', [
            'bot_id' => $botId,
            'update_id' => 987654,
            'status' => 'processed',
            'attempts' => 1,
        ]);
    }

    public function test_authenticated_chat_member_update_flows_through_webhook_and_verifies_membership(): void
    {
        $tenantId = DB::table('tenants')->insertGetId([
            'name' => 'Membership Webhook Tenant',
            'status' => 'active',
            'created_at' => now(),
        ]);
        $pathSecret = str_repeat('d', 48);
        $headerSecret = str_repeat('e', 48);
        $botId = DB::table('telegram_bots')->insertGetId([
            'tenant_id' => $tenantId,
            'bot_username' => 'membership_webhook_bot',
            'bot_token_encrypted' => 'not-used-by-webhook',
            'webhook_path_secret' => $pathSecret,
            'webhook_secret_hash' => hash('sha256', $headerSecret),
            'status' => 'active',
            'created_at' => now(),
        ]);
        $chatId = '-1001234567899';
        DB::table('telegram_groups')->insert([
            'tenant_id' => $tenantId,
            'bot_id' => $botId,
            'chat_id' => $chatId,
            'title' => 'Membership Webhook Group',
            'status' => 'active',
            'bound_by_telegram_user_id' => '123456789',
            'bound_at' => now(),
        ]);

        $planId = DB::table('service_plans')->insertGetId([
            'code' => 'membership-webhook-payg',
            'name' => 'Membership Webhook PAYG',
            'currency' => 'USD',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('tenant_service_wallets')->insert([
            'tenant_id' => $tenantId,
            'currency' => 'USD',
            'balance' => '1.0000',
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

        $this->withHeader('X-Telegram-Bot-Api-Secret-Token', $headerSecret)
            ->postJson('/api/telegram/webhook/'.$pathSecret, [
                'update_id' => 987656,
                'chat_member' => [
                    'chat' => ['id' => $chatId, 'type' => 'supergroup', 'title' => 'Membership Webhook Group'],
                    'from' => ['id' => 123456789, 'is_bot' => false],
                    'old_chat_member' => [
                        'user' => ['id' => 22334455, 'is_bot' => false, 'first_name' => 'Taylor'],
                        'status' => 'left',
                    ],
                    'new_chat_member' => [
                        'user' => ['id' => 22334455, 'is_bot' => false, 'first_name' => 'Taylor'],
                        'status' => 'member',
                    ],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertDatabaseHas('telegram_group_members', [
            'tenant_id' => $tenantId,
            'chat_id' => $chatId,
            'telegram_user_id' => '22334455',
            'member_status' => 'member',
            'is_member' => true,
            'membership_verified' => true,
        ]);
        $this->assertDatabaseHas('telegram_updates', [
            'bot_id' => $botId,
            'update_id' => 987656,
            'status' => 'processed',
        ]);
        $this->assertDatabaseHas('service_usage_events', [
            'tenant_id' => $tenantId,
            'meter_code' => 'telegram_update',
            'idempotency_key' => 'telegram-update:'.$botId.':987656',
        ]);
    }

    public function test_command_messages_are_rate_limited_per_bot_chat_and_telegram_user(): void
    {
        $tenantId = DB::table('tenants')->insertGetId([
            'name' => 'Command Rate Limit Tenant',
            'status' => 'active',
            'created_at' => now(),
        ]);
        $pathSecret = str_repeat('f', 48);
        $headerSecret = str_repeat('g', 48);
        $botId = DB::table('telegram_bots')->insertGetId([
            'tenant_id' => $tenantId,
            'bot_username' => 'command_rate_limit_bot',
            'bot_token_encrypted' => 'not-used-by-outbox',
            'webhook_path_secret' => $pathSecret,
            'webhook_secret_hash' => hash('sha256', $headerSecret),
            'status' => 'active',
            'created_at' => now(),
        ]);

        for ($updateId = 1; $updateId <= 12; $updateId++) {
            $this->withHeader('X-Telegram-Bot-Api-Secret-Token', $headerSecret)
                ->postJson('/api/telegram/webhook/'.$pathSecret, [
                    'update_id' => 990000 + $updateId,
                    'message' => [
                        'chat' => ['id' => -1007654321, 'type' => 'private'],
                        'from' => ['id' => 7654321],
                        'text' => '/start',
                    ],
                ])
                ->assertOk()
                ->assertJsonPath('ok', true);
        }

        $this->assertDatabaseCount('telegram_updates', 12);
        $this->assertDatabaseHas('telegram_command_rate_limits', [
            'bot_id' => $botId,
            'chat_id' => '-1007654321',
            'telegram_user_id' => '7654321',
            'hit_count' => 12,
        ]);
        $this->assertSame(10, DB::table('telegram_outbox')->where('bot_id', $botId)->count());
        $this->assertSame(12, DB::table('telegram_updates')->where('bot_id', $botId)->where('status', 'processed')->count());
    }

    public function test_webhook_rejects_an_invalid_secret_header(): void
    {
        $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'wrong-secret')
            ->postJson('/api/telegram/webhook/'.str_repeat('c', 48), [
                'update_id' => 987655,
                'message' => ['chat' => ['id' => 1], 'from' => ['id' => 2], 'text' => '/start'],
            ])
            ->assertForbidden();
    }
}
