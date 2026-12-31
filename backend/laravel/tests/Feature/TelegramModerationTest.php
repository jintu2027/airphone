<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TelegramModerationTest extends TestCase
{
    use RefreshDatabase;

    public function test_super_admin_can_ban_a_verified_member_and_the_action_is_audited(): void
    {
        [$tenantId, $botId, $groupId, $chatId, $token] = $this->createGroupFixture();
        $this->createMember($tenantId, $groupId, $chatId, '76549901');
        $adminId = $this->createSuperAdmin();
        Sanctum::actingAs(AdminUser::query()->findOrFail($adminId));
        $this->setEncryptionKey();

        Http::fake([
            "https://api.telegram.org/bot{$token}/banChatMember" => Http::response(['ok' => true, 'result' => true], 200),
        ]);

        $this->postJson('/api/admin/groups/'.$groupId.'/moderation', [
            'action' => 'ban',
            'telegram_user_id' => '76549901',
            'reason' => 'Repeated spam after multiple moderator warnings',
        ])->assertOk()
            ->assertJsonPath('data.outcome', 'success')
            ->assertJsonPath('data.action', 'ban');

        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/banChatMember')
            && $request['chat_id'] === $chatId
            && (string) $request['user_id'] === '76549901');

        $this->assertDatabaseHas('telegram_group_members', [
            'group_id' => $groupId,
            'telegram_user_id' => '76549901',
            'member_status' => 'kicked',
            'is_member' => false,
            'membership_verified' => true,
        ]);
        $this->assertDatabaseHas('admin_audit_events', [
            'tenant_id' => $tenantId,
            'actor_admin_id' => $adminId,
            'action' => 'telegram.member_ban',
            'subject_type' => 'telegram_group_member',
            'subject_id' => $groupId.':76549901',
        ]);
    }

    public function test_super_admin_can_sync_telegram_admin_roster_but_not_claim_a_full_member_list(): void
    {
        [$tenantId, $botId, $groupId, $chatId, $token] = $this->createGroupFixture();
        $adminId = $this->createSuperAdmin();
        Sanctum::actingAs(AdminUser::query()->findOrFail($adminId));
        $this->setEncryptionKey();

        Http::fake([
            "https://api.telegram.org/bot{$token}/getChatAdministrators" => Http::response([
                'ok' => true,
                'result' => [
                    [
                        'status' => 'administrator',
                        'user' => [
                            'id' => 76549902,
                            'is_bot' => false,
                            'first_name' => 'Group',
                            'last_name' => 'Admin',
                            'username' => 'group_admin',
                        ],
                    ],
                ],
            ], 200),
        ]);

        $this->postJson('/api/admin/groups/'.$groupId.'/sync-administrators')
            ->assertOk()
            ->assertJsonPath('data.admins_synced', 1)
            ->assertJsonPath('data.full_member_roster_available', false);

        $this->assertDatabaseHas('telegram_group_members', [
            'tenant_id' => $tenantId,
            'group_id' => $groupId,
            'chat_id' => $chatId,
            'telegram_user_id' => '76549902',
            'username' => 'group_admin',
            'member_status' => 'administrator',
            'is_member' => true,
            'is_admin' => true,
            'membership_verified' => true,
        ]);
        $this->assertDatabaseHas('admin_audit_events', [
            'tenant_id' => $tenantId,
            'action' => 'telegram.group_admin_roster_synced',
            'subject_id' => (string) $groupId,
        ]);
    }

    private function createGroupFixture(): array
    {
        $tenantId = DB::table('tenants')->insertGetId([
            'name' => 'Telegram Moderation Tenant',
            'status' => 'active',
            'created_at' => now(),
        ]);
        $token = '123456789:ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijk';
        $key = 'ci-bot-token-key';
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $encrypted = base64_encode($nonce.sodium_crypto_secretbox($token, $nonce, hash('sha256', $key, true)));
        $botId = DB::table('telegram_bots')->insertGetId([
            'tenant_id' => $tenantId,
            'bot_username' => 'moderation_bot_'.$tenantId,
            'bot_token_encrypted' => $encrypted,
            'webhook_path_secret' => str_repeat((string) ($tenantId % 9 + 1), 48),
            'webhook_secret_hash' => hash('sha256', str_repeat('z', 48)),
            'status' => 'active',
            'created_at' => now(),
        ]);
        $chatId = '-100'.(string) (7654900000 + $tenantId);
        $groupId = DB::table('telegram_groups')->insertGetId([
            'tenant_id' => $tenantId,
            'bot_id' => $botId,
            'chat_id' => $chatId,
            'title' => 'Moderation Test Group',
            'status' => 'active',
            'bound_by_telegram_user_id' => '76549000',
            'bound_at' => now(),
        ]);

        return [$tenantId, $botId, $groupId, $chatId, $token];
    }

    private function createMember(int $tenantId, int $groupId, string $chatId, string $userId): void
    {
        DB::table('telegram_group_members')->insert([
            'tenant_id' => $tenantId,
            'group_id' => $groupId,
            'chat_id' => $chatId,
            'telegram_user_id' => $userId,
            'username' => 'member_'.$userId,
            'first_name' => 'Member',
            'is_bot' => false,
            'first_seen_at' => now(),
            'last_seen_at' => now(),
            'member_status' => 'member',
            'is_member' => true,
            'is_admin' => false,
            'membership_verified' => true,
            'joined_at' => now(),
        ]);
    }

    private function createSuperAdmin(): int
    {
        return DB::table('admin_users')->insertGetId([
            'name' => 'Moderation Platform Admin',
            'email' => 'moderation-platform-admin@example.test',
            'password' => Hash::make('a-long-test-password'),
            'is_super_admin' => true,
            'is_active' => true,
            'mfa_enabled' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function setEncryptionKey(): void
    {
        putenv('APP_ENCRYPTION_KEY=ci-bot-token-key');
        $_ENV['APP_ENCRYPTION_KEY'] = 'ci-bot-token-key';
        $_SERVER['APP_ENCRYPTION_KEY'] = 'ci-bot-token-key';
    }
}
