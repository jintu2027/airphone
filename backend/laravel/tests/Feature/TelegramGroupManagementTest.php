<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TelegramGroupManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_super_admin_can_list_and_disable_a_bound_group(): void
    {
        $tenantId = DB::table('tenants')->insertGetId([
            'name' => 'Group Test Tenant',
            'status' => 'active',
            'created_at' => now(),
        ]);
        $adminId = DB::table('admin_users')->insertGetId([
            'name' => 'Platform Admin',
            'email' => 'group-admin@example.test',
            'password' => Hash::make('a-long-test-password'),
            'is_super_admin' => true,
            'is_active' => true,
            'mfa_enabled' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        Sanctum::actingAs(AdminUser::query()->findOrFail($adminId));

        $botId = DB::table('telegram_bots')->insertGetId([
            'tenant_id' => $tenantId,
            'bot_username' => 'group_test_bot',
            'bot_token_encrypted' => 'encrypted-placeholder',
            'webhook_path_secret' => str_repeat('d', 48),
            'webhook_secret_hash' => hash('sha256', str_repeat('e', 48)),
            'status' => 'active',
            'created_at' => now(),
        ]);
        $groupId = DB::table('telegram_groups')->insertGetId([
            'tenant_id' => $tenantId,
            'bot_id' => $botId,
            'chat_id' => '-1001234567890',
            'title' => 'Test Group',
            'status' => 'active',
            'bound_by_telegram_user_id' => '123456789',
            'bound_at' => now(),
        ]);

        $this->getJson('/api/admin/groups')
            ->assertOk()
            ->assertJsonPath('data.data.0.title', 'Test Group')
            ->assertJsonPath('data.data.0.bot_username', 'group_test_bot');

        $this->patchJson('/api/admin/groups/'.$groupId.'/status', ['status' => 'disabled'])
            ->assertOk();

        $this->assertDatabaseHas('telegram_groups', [
            'id' => $groupId,
            'status' => 'disabled',
        ]);

        DB::table('telegram_groups')->where('id', $groupId)->update(['bot_member_status' => 'kicked']);
        $this->patchJson('/api/admin/groups/'.$groupId.'/status', ['status' => 'active'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Bot 已离开或被移出此群，请先在 Telegram 中重新添加 Bot。');
        $this->assertDatabaseHas('telegram_groups', [
            'id' => $groupId,
            'status' => 'disabled',
        ]);
    }
}
