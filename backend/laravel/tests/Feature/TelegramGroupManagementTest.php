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

    public function test_super_admin_tenant_filter_does_not_leak_other_tenants_groups(): void
    {
        $tenantIds = [];
        foreach (['Tenant Alpha', 'Tenant Beta'] as $index => $name) {
            $tenantIds[] = DB::table('tenants')->insertGetId([
                'name' => $name,
                'status' => 'active',
                'created_at' => now(),
            ]);
        }

        $adminId = DB::table('admin_users')->insertGetId([
            'name' => 'Platform Admin',
            'email' => 'group-scope-admin@example.test',
            'password' => Hash::make('a-long-test-password'),
            'is_super_admin' => true,
            'is_active' => true,
            'mfa_enabled' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        Sanctum::actingAs(AdminUser::query()->findOrFail($adminId));

        foreach ($tenantIds as $index => $tenantId) {
            $botId = DB::table('telegram_bots')->insertGetId([
                'tenant_id' => $tenantId,
                'bot_username' => 'scope_test_bot_'.$index,
                'bot_token_encrypted' => 'encrypted-placeholder',
                'webhook_path_secret' => str_repeat((string) ($index + 1), 48),
                'webhook_secret_hash' => hash('sha256', str_repeat((string) ($index + 3), 48)),
                'status' => 'active',
                'created_at' => now(),
            ]);
            DB::table('telegram_groups')->insert([
                'tenant_id' => $tenantId,
                'bot_id' => $botId,
                'chat_id' => '-100987654321'.$index,
                'title' => 'Scoped Group '.$index,
                'status' => 'active',
                'bound_by_telegram_user_id' => '123456789',
                'bound_at' => now(),
            ]);
        }

        $this->getJson('/api/admin/groups?tenant_id='.$tenantIds[0])
            ->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.title', 'Scoped Group 0')
            ->assertJsonPath('data.data.0.tenant_id', $tenantIds[0]);

        $this->getJson('/api/admin/groups?tenant_id='.$tenantIds[1])
            ->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.title', 'Scoped Group 1')
            ->assertJsonPath('data.data.0.tenant_id', $tenantIds[1]);
    }


    public function test_tenant_admin_cannot_change_another_tenants_group_status(): void
    {
        $tenantA = DB::table('tenants')->insertGetId([
            'name' => 'Group Tenant A', 'status' => 'active', 'created_at' => now(),
        ]);
        $tenantB = DB::table('tenants')->insertGetId([
            'name' => 'Group Tenant B', 'status' => 'active', 'created_at' => now(),
        ]);
        $adminId = DB::table('admin_users')->insertGetId([
            'tenant_id' => $tenantA,
            'name' => 'Tenant A Admin',
            'email' => 'tenant-a-group-admin@example.test',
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

        $groupIds = [];
        foreach ([$tenantA, $tenantB] as $index => $tenantId) {
            $botId = DB::table('telegram_bots')->insertGetId([
                'tenant_id' => $tenantId,
                'bot_username' => 'tenant_group_bot_'.$index,
                'bot_token_encrypted' => 'encrypted-placeholder',
                'webhook_path_secret' => str_repeat((string) ($index + 5), 48),
                'webhook_secret_hash' => hash('sha256', str_repeat((string) ($index + 7), 48)),
                'status' => 'active',
                'created_at' => now(),
            ]);
            $groupIds[] = DB::table('telegram_groups')->insertGetId([
                'tenant_id' => $tenantId,
                'bot_id' => $botId,
                'chat_id' => '-100111222333'.$index,
                'title' => 'Tenant Group '.$index,
                'status' => 'active',
                'bound_by_telegram_user_id' => '123456789',
                'bound_at' => now(),
            ]);
        }

        $this->withHeader('X-Tenant-ID', (string) $tenantA)
            ->patchJson('/api/admin/groups/'.$groupIds[1].'/status', ['status' => 'disabled'])
            ->assertNotFound();
        $this->assertDatabaseHas('telegram_groups', [
            'id' => $groupIds[1],
            'tenant_id' => $tenantB,
            'status' => 'active',
        ]);

        $this->withHeader('X-Tenant-ID', (string) $tenantA)
            ->patchJson('/api/admin/groups/'.$groupIds[0].'/status', ['status' => 'disabled'])
            ->assertOk();
        $this->assertDatabaseHas('telegram_groups', [
            'id' => $groupIds[0],
            'tenant_id' => $tenantA,
            'status' => 'disabled',
        ]);
    }

}
