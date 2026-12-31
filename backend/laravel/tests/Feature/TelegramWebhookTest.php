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
