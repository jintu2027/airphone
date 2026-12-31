<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $now = now();
        DB::table('admin_permissions')->insertOrIgnore([
            'code' => 'groups.members.view',
            'name' => '查看群组成员目录',
            'group_name' => 'groups',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $permissionId = DB::table('admin_permissions')->where('code', 'groups.members.view')->value('id');
        foreach (['tenant-admin', 'tenant-operator', 'tenant-viewer'] as $roleCode) {
            $roleId = DB::table('admin_roles')->whereNull('tenant_id')->where('code', $roleCode)->value('id');
            if ($roleId && $permissionId) {
                DB::table('admin_role_permissions')->insertOrIgnore([
                    'role_id' => $roleId,
                    'permission_id' => $permissionId,
                ]);
            }
        }
    }

    public function down(): void
    {
        $permissionId = DB::table('admin_permissions')->where('code', 'groups.members.view')->value('id');
        if ($permissionId) {
            DB::table('admin_role_permissions')->where('permission_id', $permissionId)->delete();
            DB::table('admin_permissions')->where('id', $permissionId)->delete();
        }
    }
};
