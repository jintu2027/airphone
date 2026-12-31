<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TelegramGroupMemberDirectoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_super_admin_can_view_only_observed_members_for_a_group(): void
    {
        $tenantId = DB::table('tenants')->insertGetId([
            'name' => 'Member Directory Tenant',
            'status' => 'active',
            'created_at' => now(),
        ]);
        $adminId = DB::table('admin_users')->insertGetId([
            'name' => 'Platform Admin',
            'email' => 'member-directory@example.test',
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
            'bot_username' => 'member_directory_bot',
            'bot_token_encrypted' => 'encrypted-placeholder',
            'webhook_path_secret' => str_repeat('a', 48),
            'webhook_secret_hash' => hash('sha256', str_repeat('b', 48)),
            'status' => 'active',
            'created_at' => now(),
        ]);
        $groupId = DB::table('telegram_groups')->insertGetId([
            'tenant_id' => $tenantId,
            'bot_id' => $botId,
            'chat_id' => '-1001234500001',
            'title' => 'Member Directory Group',
            'status' => 'active',
            'bound_by_telegram_user_id' => '123456789',
            'bound_at' => now(),
        ]);

        DB::table('telegram_group_members')->insert([
            'tenant_id' => $tenantId,
            'group_id' => $groupId,
            'chat_id' => '-1001234500001',
            'telegram_user_id' => '20001',
            'username' => 'alice_example',
            'first_name' => 'Alice',
            'last_name' => 'Example',
            'is_bot' => false,
            'first_seen_at' => now()->subDay(),
            'last_seen_at' => now(),
            'last_update_id' => 101,
        ]);
        DB::table('user_wallets')->insert([
            'tenant_id' => $tenantId,
            'chat_id' => '-1001234500001',
            'telegram_user_id' => '20001',
            'available' => '12.5000',
            'frozen' => '1.0000',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->getJson('/api/admin/groups/'.$groupId.'/members?q=alice')
            ->assertOk()
            ->assertJsonPath('group.title', 'Member Directory Group')
            ->assertJsonPath('data.data.0.telegram_user_id', '20001')
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('directory_note', '此目录结合群消息观察和 Telegram chat_member 更新；只有机器人具备管理员权限并订阅成员更新时，成员状态和管理员身份才会被验证。');
    }

    public function test_tenant_admin_cannot_read_another_tenants_group_member_directory(): void
    {
        $tenantA = DB::table('tenants')->insertGetId([
            'name' => 'Tenant A', 'status' => 'active', 'created_at' => now(),
        ]);
        $tenantB = DB::table('tenants')->insertGetId([
            'name' => 'Tenant B', 'status' => 'active', 'created_at' => now(),
        ]);
        $adminId = DB::table('admin_users')->insertGetId([
            'tenant_id' => $tenantA,
            'name' => 'Tenant A Admin',
            'email' => 'tenant-a-member-admin@example.test',
            'password' => Hash::make('a-long-test-password'),
            'is_super_admin' => false,
            'is_active' => true,
            'mfa_enabled' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $roleId = (int) DB::table('admin_roles')->whereNull('tenant_id')->where('code', 'tenant-admin')->value('id');
        DB::table('admin_user_roles')->insert([
            'admin_user_id' => $adminId, 'role_id' => $roleId, 'tenant_id' => $tenantA,
        ]);
        Sanctum::actingAs(AdminUser::query()->findOrFail($adminId));

        $botA = DB::table('telegram_bots')->insertGetId([
            'tenant_id' => $tenantA, 'bot_username' => 'tenant_a_member_bot',
            'bot_token_encrypted' => 'encrypted-placeholder', 'webhook_path_secret' => str_repeat('1', 48),
            'webhook_secret_hash' => hash('sha256', str_repeat('2', 48)), 'status' => 'active', 'created_at' => now(),
        ]);
        $botB = DB::table('telegram_bots')->insertGetId([
            'tenant_id' => $tenantB, 'bot_username' => 'tenant_b_member_bot',
            'bot_token_encrypted' => 'encrypted-placeholder', 'webhook_path_secret' => str_repeat('3', 48),
            'webhook_secret_hash' => hash('sha256', str_repeat('4', 48)), 'status' => 'active', 'created_at' => now(),
        ]);
        $groupA = DB::table('telegram_groups')->insertGetId([
            'tenant_id' => $tenantA, 'bot_id' => $botA, 'chat_id' => '-1009876543210123',
            'title' => 'Tenant A Group', 'status' => 'active', 'bound_by_telegram_user_id' => '100', 'bound_at' => now(),
        ]);
        $groupB = DB::table('telegram_groups')->insertGetId([
            'tenant_id' => $tenantB, 'bot_id' => $botB, 'chat_id' => '-1009876543210456',
            'title' => 'Tenant B Group', 'status' => 'active', 'bound_by_telegram_user_id' => '101', 'bound_at' => now(),
        ]);
        DB::table('telegram_group_members')->insert([
            'tenant_id' => $tenantB, 'group_id' => $groupB, 'chat_id' => '-1009876543210456',
            'telegram_user_id' => '9007199254740993', 'first_seen_at' => now(), 'last_seen_at' => now(),
        ]);

        $this->withHeader('X-Tenant-ID', (string) $tenantA)
            ->getJson('/api/admin/groups/'.$groupB.'/members')
            ->assertNotFound();
        $this->withHeader('X-Tenant-ID', (string) $tenantA)
            ->getJson('/api/admin/groups/'.$groupA.'/members')
            ->assertOk()
            ->assertJsonPath('group.chat_id', '-1009876543210123');
    }

}
