<?php

namespace Tests\Feature;

use Airphone\AutoRedPacketService;
use Airphone\RedPacketService;
use App\Models\AdminUser;
use App\Services\LedgerAdjustmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use PDO;
use Tests\TestCase;

class TenantLifecycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_super_admin_can_suspend_and_restore_a_tenant_with_audit_events(): void
    {
        $tenantId = $this->createTenant('Lifecycle API Tenant');
        $adminId = $this->createSuperAdmin('tenant-lifecycle-admin@example.test');
        Sanctum::actingAs(AdminUser::query()->findOrFail($adminId));

        $this->patchJson('/api/admin/tenants/'.$tenantId.'/status', [
            'status' => 'suspended',
            'reason' => 'Pause tenant while reviewing a verified compliance issue',
        ])->assertOk()
            ->assertJsonPath('data.status', 'suspended')
            ->assertJsonPath('data.changed', true);

        $this->assertDatabaseHas('tenants', ['id' => $tenantId, 'status' => 'suspended']);
        $this->assertDatabaseHas('admin_audit_events', [
            'tenant_id' => $tenantId,
            'actor_admin_id' => $adminId,
            'action' => 'tenant.suspended',
            'subject_type' => 'tenant',
            'subject_id' => (string) $tenantId,
        ]);

        $this->patchJson('/api/admin/tenants/'.$tenantId.'/status', [
            'status' => 'active',
            'reason' => 'Compliance review completed and tenant access may resume',
        ])->assertOk()
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.changed', true);

        $this->assertDatabaseHas('admin_audit_events', [
            'tenant_id' => $tenantId,
            'actor_admin_id' => $adminId,
            'action' => 'tenant.restored',
            'subject_type' => 'tenant',
            'subject_id' => (string) $tenantId,
        ]);
        $chain = app(LedgerAdjustmentService::class)->verifyAuditChain();
        $this->assertTrue($chain['valid']);
        $this->assertSame(2, $chain['scanned']);
    }

    public function test_suspended_tenant_cannot_create_new_packets_but_existing_claims_and_refunds_continue(): void
    {
        $tenantId = $this->createTenant('Suspended Packet Tenant');
        $chatId = '-1007654300001';
        $ownerId = '76543001';
        $claimerId = '76543002';
        DB::table('user_wallets')->insert([
            'tenant_id' => $tenantId, 'chat_id' => $chatId, 'telegram_user_id' => $ownerId,
            'available' => '10.0000', 'frozen' => '0.0000', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('user_wallets')->insert([
            'tenant_id' => $tenantId, 'chat_id' => $chatId, 'telegram_user_id' => $claimerId,
            'available' => '0.0000', 'frozen' => '0.0000', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $pdo = DB::connection()->getPdo();
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $service = new RedPacketService($pdo);
        $claimPacketId = $service->create($tenantId, $chatId, $ownerId, '2.0000', 1, 'lifecycle:claim');
        $cancelPacketId = $service->create($tenantId, $chatId, $ownerId, '2.0000', 1, 'lifecycle:cancel');

        DB::table('tenants')->where('id', $tenantId)->update(['status' => 'suspended']);

        try {
            $service->create($tenantId, $chatId, $ownerId, '1.0000', 1, 'lifecycle:new-after-suspend');
            $this->fail('A suspended tenant must not create a new packet.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('租户已暂停', $exception->getMessage());
        }

        $claimed = $service->claim($tenantId, $claimPacketId, $chatId, $claimerId);
        $this->assertSame('2.0000', $claimed);
        $cancelled = $service->cancel($tenantId, $cancelPacketId, $chatId, $ownerId);
        $this->assertStringContainsString('cancelled:', $cancelled);

        $owner = DB::table('user_wallets')->where('tenant_id', $tenantId)->where('telegram_user_id', $ownerId)->first();
        $claimer = DB::table('user_wallets')->where('tenant_id', $tenantId)->where('telegram_user_id', $claimerId)->first();
        $this->assertSame(0, bccomp((string) $owner->available, '8.0000', 4));
        $this->assertSame(0, bccomp((string) $owner->frozen, '0.0000', 4));
        $this->assertSame(0, bccomp((string) $claimer->available, '2.0000', 4));
        $this->assertDatabaseCount('red_packets', 2);
    }

    public function test_suspended_tenant_automatic_schedules_pause_and_resume_after_restoration(): void
    {
        [$tenantId, $chatId, $ownerId] = $this->createBoundGroup('10.0000');
        $pdo = DB::connection()->getPdo();
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $service = new AutoRedPacketService($pdo, new RedPacketService($pdo));

        $service->authorize($tenantId, $chatId, $ownerId, '2.0000', '4.0000', '8.0000', 'UTC');
        $scheduleId = $service->schedule($tenantId, $chatId, $ownerId, '2.0000', 1, 1, 2);
        DB::table('auto_red_packet_schedules')->where('id', $scheduleId)->update([
            'next_run_at' => now()->subMinute()->format('Y-m-d H:i:s'),
        ]);

        DB::table('tenants')->where('id', $tenantId)->update(['status' => 'suspended']);
        $this->assertSame(0, $service->runDue());
        $this->assertDatabaseCount('red_packets', 0);
        $this->assertSame('active', DB::table('auto_red_packet_schedules')->where('id', $scheduleId)->value('status'));

        DB::table('tenants')->where('id', $tenantId)->update(['status' => 'active']);
        $this->assertSame(1, $service->runDue());
        $this->assertDatabaseCount('red_packets', 1);
        $this->assertDatabaseHas('auto_red_packet_runs', ['schedule_id' => $scheduleId, 'status' => 'completed']);
    }

    public function test_suspended_tenant_webhook_rejects_new_packet_commands_but_acknowledges_update(): void
    {
        $tenantId = $this->createTenant('Suspended Webhook Tenant');
        DB::table('tenants')->where('id', $tenantId)->update(['status' => 'suspended']);
        $pathSecret = str_repeat('a', 48);
        $headerSecret = str_repeat('b', 48);
        $botId = DB::table('telegram_bots')->insertGetId([
            'tenant_id' => $tenantId,
            'bot_username' => 'suspended_webhook_bot',
            'bot_token_encrypted' => 'not-used-by-outbox',
            'webhook_path_secret' => $pathSecret,
            'webhook_secret_hash' => hash('sha256', $headerSecret),
            'status' => 'active',
            'created_at' => now(),
        ]);

        $this->withHeader('X-Telegram-Bot-Api-Secret-Token', $headerSecret)
            ->postJson('/api/telegram/webhook/'.$pathSecret, [
                'update_id' => 998877,
                'message' => [
                    'chat' => ['id' => -1007654399999, 'type' => 'supergroup', 'title' => 'Suspended Group'],
                    'from' => ['id' => 76543999, 'is_bot' => false, 'first_name' => 'Member'],
                    'text' => '/redpacket 1.0000 1',
                ],
            ])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertDatabaseHas('telegram_updates', [
            'bot_id' => $botId, 'update_id' => 998877, 'status' => 'processed',
        ]);
        $this->assertDatabaseCount('red_packets', 0);
        $outbox = DB::table('telegram_outbox')->where('bot_id', $botId)->first();
        $this->assertNotNull($outbox);
        $payload = json_decode((string) $outbox->payload, true);
        $this->assertStringContainsString('租户当前已暂停', (string) ($payload['text'] ?? ''));
    }

    public function test_quota_changes_are_audited_and_admin_creation_obeys_the_limit(): void
    {
        $tenantId = $this->createTenant('Quota Admin Tenant');
        DB::table('tenant_quotas')->insert([
            'tenant_id' => $tenantId,
            'max_bots' => 1,
            'max_groups' => 2,
            'max_admins' => 1,
            'max_auto_schedules' => 3,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('admin_users')->insert([
            'tenant_id' => $tenantId,
            'name' => 'Existing Tenant Admin',
            'email' => 'quota-existing-admin@example.test',
            'password' => Hash::make('a-long-test-password'),
            'is_super_admin' => false,
            'is_active' => true,
            'mfa_enabled' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $superAdminId = $this->createSuperAdmin('quota-platform-admin@example.test');
        Sanctum::actingAs(AdminUser::query()->findOrFail($superAdminId));

        $this->putJson('/api/admin/tenants/'.$tenantId.'/quotas', [
            'max_bots' => 2,
            'max_groups' => 4,
            'max_admins' => 1,
            'max_auto_schedules' => null,
            'reason' => 'Set tenant resource ceilings after reviewing current capacity',
        ])->assertOk()
            ->assertJsonPath('data.max_bots', 2)
            ->assertJsonPath('data.max_admins', 1)
            ->assertJsonPath('data.max_auto_schedules', null);

        $this->getJson('/api/admin/tenants/'.$tenantId.'/quotas')
            ->assertOk()
            ->assertJsonPath('data.max_groups', 4)
            ->assertJsonPath('data.max_auto_schedules', null);

        $this->assertDatabaseHas('admin_audit_events', [
            'tenant_id' => $tenantId,
            'actor_admin_id' => $superAdminId,
            'action' => 'tenant.quotas_updated',
        ]);

        $operatorRoleId = (int) DB::table('admin_roles')->where('code', 'tenant-operator')->value('id');
        $this->postJson('/api/admin/admins', [
            'tenant_id' => $tenantId,
            'name' => 'Over Quota Admin',
            'email' => 'quota-over-admin@example.test',
            'password' => 'a-very-long-initial-password',
            'role_ids' => [$operatorRoleId],
        ])->assertStatus(429);

        $this->assertDatabaseCount('admin_users', 2);
    }

    public function test_automatic_schedule_quota_is_enforced_when_creating_a_plan(): void
    {
        [$tenantId, $chatId, $ownerId] = $this->createBoundGroup('10.0000');
        DB::table('tenant_quotas')->insert([
            'tenant_id' => $tenantId,
            'max_bots' => null,
            'max_groups' => null,
            'max_admins' => null,
            'max_auto_schedules' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $pdo = DB::connection()->getPdo();
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $service = new AutoRedPacketService($pdo, new RedPacketService($pdo));
        $service->authorize($tenantId, $chatId, $ownerId, '2.0000', '4.0000', '8.0000', 'UTC');
        $service->schedule($tenantId, $chatId, $ownerId, '2.0000', 1, 1, 2);

        try {
            $service->schedule($tenantId, $chatId, $ownerId, '2.0000', 1, 1, 2);
            $this->fail('A tenant must not exceed its automatic schedule quota.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('配额上限', $exception->getMessage());
        }

        $this->assertDatabaseCount('auto_red_packet_schedules', 1);
    }

    public function test_group_binding_helper_enforces_the_tenant_group_quota(): void
    {
        $tenantId = $this->createTenant('Quota Group Tenant');
        $botId = DB::table('telegram_bots')->insertGetId([
            'tenant_id' => $tenantId,
            'bot_username' => 'quota_group_bot_'.$tenantId,
            'bot_token_encrypted' => 'encrypted-placeholder',
            'webhook_path_secret' => str_repeat('8', 48),
            'webhook_secret_hash' => hash('sha256', str_repeat('q', 48)),
            'status' => 'active',
            'created_at' => now(),
        ]);
        DB::table('telegram_groups')->insert([
            'tenant_id' => $tenantId,
            'bot_id' => $botId,
            'chat_id' => '-1007654311111',
            'title' => 'Existing Group',
            'status' => 'active',
            'bound_by_telegram_user_id' => '76543111',
            'bound_at' => now(),
        ]);
        DB::table('tenant_quotas')->insert([
            'tenant_id' => $tenantId,
            'max_bots' => null,
            'max_groups' => 1,
            'max_admins' => null,
            'max_auto_schedules' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $pdo = DB::connection()->getPdo();
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $bot = new \Airphone\TelegramBot($pdo, [
            'id' => $botId,
            'tenant_id' => $tenantId,
        ]);
        $method = new \ReflectionMethod(\Airphone\TelegramBot::class, 'bindGroup');
        $method->setAccessible(true);

        try {
            $method->invoke($bot, '-1007654322222', 'Second Group', '76543222');
            $this->fail('A tenant must not bind more active groups than its quota.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('群组数量已达到配额上限', $exception->getMessage());
        }

        $this->assertDatabaseCount('telegram_groups', 1);
    }

    private function createTenant(string $name): int
    {
        return DB::table('tenants')->insertGetId([
            'name' => $name,
            'status' => 'active',
            'created_at' => now(),
        ]);
    }

    private function createSuperAdmin(string $email): int
    {
        return DB::table('admin_users')->insertGetId([
            'name' => 'Platform Admin',
            'email' => $email,
            'password' => Hash::make('a-long-test-password'),
            'is_super_admin' => true,
            'is_active' => true,
            'mfa_enabled' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createBoundGroup(string $available): array
    {
        $tenantId = $this->createTenant('Suspended Auto Packet Tenant');
        $botId = DB::table('telegram_bots')->insertGetId([
            'tenant_id' => $tenantId,
            'bot_username' => 'suspended_auto_bot_'.$tenantId,
            'bot_token_encrypted' => 'encrypted-placeholder',
            'webhook_path_secret' => str_repeat((string) ($tenantId % 9 + 1), 48),
            'webhook_secret_hash' => hash('sha256', str_repeat('e', 48)),
            'status' => 'active',
            'created_at' => now(),
        ]);
        $chatId = '-100'.(string) (1234500000 + $tenantId);
        $ownerId = (string) (30000 + $tenantId);
        DB::table('telegram_groups')->insert([
            'tenant_id' => $tenantId,
            'bot_id' => $botId,
            'chat_id' => $chatId,
            'title' => 'Suspended Auto Packet Group',
            'status' => 'active',
            'bound_by_telegram_user_id' => $ownerId,
            'bound_at' => now(),
        ]);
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
