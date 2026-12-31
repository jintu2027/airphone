<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TelegramBotApiTest extends TestCase
{
    use RefreshDatabase;


    public function test_bot_provisioning_is_disabled_until_webhook_route_is_enabled(): void
    {
        config(['telegram.webhooks_enabled' => false]);
        $tenant = Tenant::query()->create([
            'name' => 'Disabled Bot Tenant',
            'status' => 'active',
            'created_at' => now(),
        ]);
        $admin = AdminUser::query()->create([
            'name' => 'Platform Admin',
            'email' => 'bot-gate@example.test',
            'password' => Hash::make('a-very-long-test-password'),
            'is_super_admin' => true,
            'is_active' => true,
        ]);

        Http::fake();
        $accessToken = $admin->createToken('test')->plainTextToken;
        $this->withHeader('Authorization', 'Bearer '.$accessToken)
            ->postJson('/api/admin/bots', [
                'tenant_id' => $tenant->id,
                'bot_token' => '123456789:ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijk',
            ])
            ->assertStatus(503);

        Http::assertNothingSent();
        $this->assertDatabaseCount('telegram_bots', 0);
    }

    public function test_super_admin_can_provision_a_bot_without_exposing_its_token(): void
    {
        config(['telegram.webhooks_enabled' => true]);
        $tenant = Tenant::query()->create([
            'name' => 'Bot Tenant',
            'status' => 'active',
            'created_at' => now(),
        ]);

        $admin = AdminUser::query()->create([
            'name' => 'Platform Admin',
            'email' => 'bot-admin@example.test',
            'password' => Hash::make('a-very-long-test-password'),
            'is_super_admin' => true,
            'is_active' => true,
        ]);

        $token = '123456789:ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijk';
        Http::fake([
            "https://api.telegram.org/bot{$token}/getMe" => Http::response([
                'ok' => true,
                'result' => ['id' => 123456789, 'username' => 'AirphoneDemoBot'],
            ], 200),
            "https://api.telegram.org/bot{$token}/setWebhook" => Http::response([
                'ok' => true,
                'result' => true,
            ], 200),
        ]);

        $accessToken = $admin->createToken('test')->plainTextToken;
        $response = $this->withHeader('Authorization', 'Bearer '.$accessToken)
            ->postJson('/api/admin/bots', [
                'tenant_id' => $tenant->id,
                'bot_token' => $token,
            ]);

        $response->assertCreated()
            ->assertJsonPath('data.bot_username', 'AirphoneDemoBot')
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.webhook_configured', true)
            ->assertJsonMissing(['bot_token' => $token]);

        $row = \Illuminate\Support\Facades\DB::table('telegram_bots')
            ->where('bot_username', 'AirphoneDemoBot')
            ->first();

        $this->assertNotNull($row);
        $this->assertSame('active', $row->status);
        $this->assertNotSame($token, $row->bot_token_encrypted);
        $this->assertDatabaseHas('admin_audit_events', [
            'tenant_id' => $tenant->id,
            'action' => 'bot.provisioning_started',
            'subject_type' => 'telegram_bot',
            'subject_id' => (string) $row->id,
        ]);
        $this->assertDatabaseHas('admin_audit_events', [
            'tenant_id' => $tenant->id,
            'action' => 'bot.activated',
            'subject_type' => 'telegram_bot',
            'subject_id' => (string) $row->id,
        ]);

        $packed = base64_decode($row->bot_token_encrypted, true);
        $nonce = substr($packed, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = substr($packed, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $decrypted = sodium_crypto_secretbox_open($cipher, $nonce, hash('sha256', 'ci-bot-token-key', true));
        $this->assertSame($token, $decrypted);

        Http::assertSentCount(2);
        Http::assertSent(fn (HttpRequest $request): bool => str_ends_with($request->url(), '/setWebhook')
            && $request['allowed_updates'] === ['message', 'callback_query', 'chat_member', 'my_chat_member']);
    }

    public function test_existing_bot_webhook_can_be_safely_resynchronized_for_member_updates(): void
    {
        config(['telegram.webhooks_enabled' => true]);
        $tenant = Tenant::query()->create([
            'name' => 'Existing Bot Tenant',
            'status' => 'active',
            'created_at' => now(),
        ]);
        $admin = AdminUser::query()->create([
            'name' => 'Platform Admin',
            'email' => 'bot-sync-admin@example.test',
            'password' => Hash::make('a-very-long-test-password'),
            'is_super_admin' => true,
            'is_active' => true,
        ]);
        $oldSecretHash = hash('sha256', 'old-webhook-secret');
        $botId = DB::table('telegram_bots')->insertGetId([
            'tenant_id' => $tenant->id,
            'bot_username' => 'ExistingAirphoneBot',
            'bot_token_encrypted' => 'encrypted-placeholder',
            'webhook_path_secret' => str_repeat('a', 48),
            'webhook_secret_hash' => $oldSecretHash,
            'status' => 'active',
            'created_at' => now(),
        ]);

        $token = '123456789:ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijk';
        Http::fake([
            "https://api.telegram.org/bot{$token}/getMe" => Http::response([
                'ok' => true,
                'result' => ['id' => 123456789, 'username' => 'ExistingAirphoneBot'],
            ], 200),
            "https://api.telegram.org/bot{$token}/setWebhook" => Http::response([
                'ok' => true,
                'result' => true,
            ], 200),
        ]);

        $accessToken = $admin->createToken('test')->plainTextToken;
        $this->withHeader('Authorization', 'Bearer '.$accessToken)
            ->postJson('/api/admin/bots/'.$botId.'/sync-webhook', ['bot_token' => $token])
            ->assertOk()
            ->assertJsonPath('data.membership_updates_enabled', true)
            ->assertJsonPath('data.status', 'active');

        $bot = DB::table('telegram_bots')->where('id', $botId)->first();
        $this->assertSame('active', $bot->status);
        $this->assertNotSame($oldSecretHash, $bot->webhook_secret_hash);
        Http::assertSentCount(2);
        Http::assertSent(fn (HttpRequest $request): bool => str_ends_with($request->url(), '/setWebhook')
            && $request['allowed_updates'] === ['message', 'callback_query', 'chat_member', 'my_chat_member']);
    }

    public function test_bot_provisioning_respects_the_tenant_bot_quota(): void
    {
        config(['telegram.webhooks_enabled' => true]);
        $tenant = Tenant::query()->create([
            'name' => 'Bot Quota Tenant',
            'status' => 'active',
            'created_at' => now(),
        ]);
        DB::table('tenant_quotas')->insert([
            'tenant_id' => $tenant->id,
            'max_bots' => 1,
            'max_groups' => null,
            'max_admins' => null,
            'max_auto_schedules' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('telegram_bots')->insert([
            'tenant_id' => $tenant->id,
            'bot_username' => 'existing_quota_bot',
            'bot_token_encrypted' => 'encrypted-placeholder',
            'webhook_path_secret' => str_repeat('a', 48),
            'webhook_secret_hash' => hash('sha256', str_repeat('b', 48)),
            'status' => 'active',
            'created_at' => now(),
        ]);
        $admin = AdminUser::query()->create([
            'name' => 'Platform Admin',
            'email' => 'bot-quota-admin@example.test',
            'password' => Hash::make('a-very-long-test-password'),
            'is_super_admin' => true,
            'is_active' => true,
        ]);
        $token = '123456789:ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijk';
        Http::fake([
            "https://api.telegram.org/bot{$token}/getMe" => Http::response([
                'ok' => true,
                'result' => ['id' => 123456789, 'username' => 'second_quota_bot'],
            ], 200),
        ]);

        $accessToken = $admin->createToken('test')->plainTextToken;
        $this->withHeader('Authorization', 'Bearer '.$accessToken)
            ->postJson('/api/admin/bots', [
                'tenant_id' => $tenant->id,
                'bot_token' => $token,
            ])
            ->assertStatus(429);

        $this->assertDatabaseCount('telegram_bots', 1);
        Http::assertSentCount(1);
    }

    public function test_bot_remains_disabled_when_telegram_does_not_confirm_webhook(): void
    {
        config(['telegram.webhooks_enabled' => true]);
        $tenant = Tenant::query()->create([
            'name' => 'Bot Tenant',
            'status' => 'active',
            'created_at' => now(),
        ]);
        $admin = AdminUser::query()->create([
            'name' => 'Platform Admin',
            'email' => 'bot-fail@example.test',
            'password' => Hash::make('a-very-long-test-password'),
            'is_super_admin' => true,
            'is_active' => true,
        ]);

        $token = '123456789:ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijk';
        Http::fake([
            "https://api.telegram.org/bot{$token}/getMe" => Http::response([
                'ok' => true,
                'result' => ['id' => 123456789, 'username' => 'AirphoneFailedBot'],
            ], 200),
            "https://api.telegram.org/bot{$token}/setWebhook" => Http::response([
                'ok' => false,
                'description' => 'Webhook rejected',
            ], 200),
        ]);

        $accessToken = $admin->createToken('test')->plainTextToken;
        $this->withHeader('Authorization', 'Bearer '.$accessToken)
            ->postJson('/api/admin/bots', [
                'tenant_id' => $tenant->id,
                'bot_token' => $token,
            ])
            ->assertStatus(502)
            ->assertJsonPath('data.status', 'disabled');

        $this->assertDatabaseHas('telegram_bots', [
            'bot_username' => 'AirphoneFailedBot',
            'status' => 'disabled',
        ]);
    }
}
