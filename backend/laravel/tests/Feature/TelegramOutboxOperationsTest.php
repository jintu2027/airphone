<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TelegramOutboxOperationsTest extends TestCase
{
    use RefreshDatabase;

    public function test_super_admin_can_queue_one_audited_manual_resend_for_unknown_delivery(): void
    {
        [$tenantId, $botId, $outboxId] = $this->createOutboxFixture('unknown');
        $adminId = $this->createSuperAdmin();

        Sanctum::actingAs(AdminUser::query()->findOrFail($adminId));

        $this->postJson('/api/admin/outbox/'.$outboxId.'/resend', [
            'confirmed_not_delivered' => true,
            'reason' => 'Checked Telegram chat history and confirmed no message was delivered',
        ])->assertCreated()
            ->assertJsonPath('data.source_outbox_id', $outboxId)
            ->assertJsonPath('data.status', 'pending');

        $newOutboxId = (int) DB::table('telegram_outbox_manual_resends')
            ->where('source_outbox_id', $outboxId)
            ->value('new_outbox_id');

        $this->assertGreaterThan(0, $newOutboxId);
        $this->assertDatabaseHas('telegram_outbox', [
            'id' => $outboxId,
            'status' => 'unknown',
        ]);
        $this->assertDatabaseHas('telegram_outbox', [
            'id' => $newOutboxId,
            'bot_id' => $botId,
            'status' => 'pending',
            'method' => 'sendMessage',
        ]);
        $queuedPayload = json_decode(
            (string) DB::table('telegram_outbox')->where('id', $newOutboxId)->value('payload'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        $this->assertSame('-10076549001', (string) $queuedPayload['chat_id']);
        $this->assertSame('Original delivery payload', $queuedPayload['text']);
        $this->assertDatabaseHas('telegram_outbox_manual_resends', [
            'tenant_id' => $tenantId,
            'source_outbox_id' => $outboxId,
            'new_outbox_id' => $newOutboxId,
            'requested_by' => $adminId,
            'confirmed_not_delivered' => true,
            'reason' => 'Checked Telegram chat history and confirmed no message was delivered',
        ]);
        $this->assertDatabaseHas('admin_audit_events', [
            'tenant_id' => $tenantId,
            'actor_admin_id' => $adminId,
            'action' => 'telegram.outbox_manual_resend_queued',
            'subject_type' => 'telegram_outbox',
            'subject_id' => (string) $outboxId,
        ]);
    }

    public function test_manual_resend_is_idempotently_rejected_after_first_request(): void
    {
        [, , $outboxId] = $this->createOutboxFixture('failed');
        Sanctum::actingAs(AdminUser::query()->findOrFail($this->createSuperAdmin()));

        $payload = [
            'confirmed_not_delivered' => true,
            'reason' => 'Telegram returned a definitive rejection and delivery was verified',
        ];

        $this->postJson('/api/admin/outbox/'.$outboxId.'/resend', $payload)->assertCreated();
        $this->postJson('/api/admin/outbox/'.$outboxId.'/resend', $payload)
            ->assertStatus(409)
            ->assertJsonPath('message', '此 Outbox 记录已经申请过人工重发，请检查对应的新 Outbox 记录。');

        $this->assertDatabaseCount('telegram_outbox_manual_resends', 1);
    }

    public function test_manual_resend_requires_explicit_delivery_confirmation_and_a_review_reason(): void
    {
        [, , $outboxId] = $this->createOutboxFixture('unknown');
        Sanctum::actingAs(AdminUser::query()->findOrFail($this->createSuperAdmin()));

        $this->postJson('/api/admin/outbox/'.$outboxId.'/resend', [
            'confirmed_not_delivered' => false,
            'reason' => 'unclear',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['confirmed_not_delivered', 'reason']);

        $this->assertDatabaseCount('telegram_outbox_manual_resends', 0);
        $this->assertDatabaseCount('telegram_outbox', 1);
    }

    public function test_pending_or_sent_outbox_records_cannot_be_manually_resent(): void
    {
        [, , $pendingId] = $this->createOutboxFixture('pending');
        [, , $sentId] = $this->createOutboxFixture('sent');
        Sanctum::actingAs(AdminUser::query()->findOrFail($this->createSuperAdmin()));

        $payload = [
            'confirmed_not_delivered' => true,
            'reason' => 'Verified no delivery from Telegram message history',
        ];

        $this->postJson('/api/admin/outbox/'.$pendingId.'/resend', $payload)
            ->assertConflict()
            ->assertJsonPath('message', '只有发送结果未知或明确失败的消息可以申请人工重发。');
        $this->postJson('/api/admin/outbox/'.$sentId.'/resend', $payload)
            ->assertConflict()
            ->assertJsonPath('message', '只有发送结果未知或明确失败的消息可以申请人工重发。');

        $this->assertDatabaseCount('telegram_outbox_manual_resends', 0);
        $this->assertDatabaseCount('telegram_outbox', 2);
    }

    public function test_tenant_admin_cannot_list_or_manually_resend_another_tenants_outbox(): void
    {
        [$tenantA, , $outboxA] = $this->createOutboxFixture('unknown');
        [$tenantB, , $outboxB] = $this->createOutboxFixture('unknown');
        $adminId = DB::table('admin_users')->insertGetId([
            'tenant_id' => $tenantA,
            'name' => 'Tenant Outbox Admin',
            'email' => 'tenant-outbox-'.bin2hex(random_bytes(4)).'@example.test',
            'password' => Hash::make('a-long-test-password'),
            'is_super_admin' => false,
            'is_active' => true,
            'mfa_enabled' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $roleId = (int) DB::table('admin_roles')
            ->whereNull('tenant_id')
            ->where('code', 'tenant-admin')
            ->value('id');
        DB::table('admin_user_roles')->insert([
            'admin_user_id' => $adminId,
            'role_id' => $roleId,
            'tenant_id' => $tenantA,
        ]);
        Sanctum::actingAs(AdminUser::query()->findOrFail($adminId));

        $this->withHeader('X-Tenant-ID', (string) $tenantA)
            ->getJson('/api/admin/outbox')
            ->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.id', $outboxA)
            ->assertJsonPath('data.data.0.tenant_id', $tenantA);

        $this->withHeader('X-Tenant-ID', (string) $tenantA)
            ->postJson('/api/admin/outbox/'.$outboxB.'/resend', [
                'confirmed_not_delivered' => true,
                'reason' => 'Verified delivery status with the tenant owner and chat history',
            ])->assertNotFound();

        $this->assertDatabaseCount('telegram_outbox_manual_resends', 0);
        $this->assertDatabaseHas('telegram_outbox', ['id' => $outboxB, 'status' => 'unknown']);
    }

    private function createOutboxFixture(string $status): array
    {
        $tenantId = DB::table('tenants')->insertGetId([
            'name' => 'Outbox Operations Tenant',
            'status' => 'active',
            'created_at' => now(),
        ]);

        $botId = DB::table('telegram_bots')->insertGetId([
            'tenant_id' => $tenantId,
            'bot_username' => 'outbox_bot_'.$tenantId,
            'bot_token_encrypted' => 'encrypted-test-token',
            'webhook_path_secret' => str_repeat((string) ($tenantId % 9 + 1), 48),
            'webhook_secret_hash' => hash('sha256', str_repeat('z', 48)),
            'status' => 'active',
            'created_at' => now(),
        ]);

        $outboxId = DB::table('telegram_outbox')->insertGetId([
            'bot_id' => $botId,
            'idempotency_key' => 'original-message-'.bin2hex(random_bytes(6)),
            'method' => 'sendMessage',
            'payload' => json_encode([
                'chat_id' => '-10076549001',
                'text' => 'Original delivery payload',
            ]),
            'status' => $status,
            'attempts' => 1,
            'available_at' => now(),
            'sent_at' => $status === 'sent' ? now() : null,
            'last_error' => $status === 'unknown' ? 'Network timeout after request write' : null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [$tenantId, $botId, $outboxId];
    }

    private function createSuperAdmin(): int
    {
        return DB::table('admin_users')->insertGetId([
            'name' => 'Outbox Platform Admin',
            'email' => 'outbox-admin-'.bin2hex(random_bytes(4)).'@example.test',
            'password' => Hash::make('a-long-test-password'),
            'is_super_admin' => true,
            'is_active' => true,
            'mfa_enabled' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
