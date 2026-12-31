<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The legacy Pilot schema owns tenants. Create a compatible table only
        // for fresh Laravel-only installations and never alter an existing one.
        if (!Schema::hasTable('tenants')) {
            Schema::create('tenants', function (Blueprint $table): void {
                $table->id();
                $table->string('name', 120);
                $table->enum('status', ['active', 'suspended'])->default('active');
                $table->dateTime('created_at');
            });
        }

        Schema::create('admin_users', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->constrained('tenants')->nullOnDelete();
            $table->string('name', 120);
            $table->string('email', 190)->unique();
            $table->string('password');
            $table->boolean('is_super_admin')->default(false);
            $table->boolean('is_active')->default(true);
            $table->boolean('mfa_enabled')->default(false);
            $table->text('mfa_secret')->nullable();
            $table->text('mfa_recovery_codes')->nullable();
            $table->timestamp('email_verified_at')->nullable();
            $table->timestamp('last_login_at')->nullable();
            $table->rememberToken();
            $table->timestamps();
            $table->index(['tenant_id', 'is_active']);
        });

        Schema::create('admin_roles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->constrained('tenants')->cascadeOnDelete();
            $table->string('code', 80);
            $table->string('name', 120);
            $table->text('description')->nullable();
            $table->boolean('is_system')->default(false);
            $table->timestamps();
            $table->unique(['tenant_id', 'code']);
        });

        Schema::create('admin_permissions', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 100)->unique();
            $table->string('name', 120);
            $table->string('group_name', 80);
            $table->timestamps();
        });

        Schema::create('admin_role_permissions', function (Blueprint $table): void {
            $table->foreignId('role_id')->constrained('admin_roles')->cascadeOnDelete();
            $table->foreignId('permission_id')->constrained('admin_permissions')->cascadeOnDelete();
            $table->primary(['role_id', 'permission_id']);
        });

        Schema::create('admin_user_roles', function (Blueprint $table): void {
            $table->foreignId('admin_user_id')->constrained('admin_users')->cascadeOnDelete();
            $table->foreignId('role_id')->constrained('admin_roles')->cascadeOnDelete();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->primary(['admin_user_id', 'role_id', 'tenant_id']);
            $table->index(['tenant_id', 'admin_user_id']);
        });

        Schema::create('personal_access_tokens', function (Blueprint $table): void {
            $table->id();
            $table->morphs('tokenable');
            $table->string('name');
            $table->string('token', 64)->unique();
            $table->text('abilities')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });

        $now = now();
        $permissions = [
            ['code' => 'dashboard.view', 'name' => '查看平台总览', 'group_name' => 'dashboard'],
            ['code' => 'tenants.view', 'name' => '查看租户', 'group_name' => 'tenants'],
            ['code' => 'tenants.manage', 'name' => '管理租户', 'group_name' => 'tenants'],
            ['code' => 'admins.manage', 'name' => '管理管理员', 'group_name' => 'admins'],
            ['code' => 'bots.view', 'name' => '查看机器人', 'group_name' => 'bots'],
            ['code' => 'bots.manage', 'name' => '管理机器人', 'group_name' => 'bots'],
            ['code' => 'groups.view', 'name' => '查看群组', 'group_name' => 'groups'],
            ['code' => 'groups.manage', 'name' => '管理群组', 'group_name' => 'groups'],
            ['code' => 'billing.view', 'name' => '查看账单', 'group_name' => 'billing'],
            ['code' => 'billing.manage', 'name' => '管理计费', 'group_name' => 'billing'],
            ['code' => 'red-packets.view', 'name' => '查看红包', 'group_name' => 'red-packets'],
            ['code' => 'red-packets.manage', 'name' => '管理红包', 'group_name' => 'red-packets'],
            ['code' => 'audit.view', 'name' => '查看审计日志', 'group_name' => 'audit'],
        ];

        foreach ($permissions as $permission) {
            DB::table('admin_permissions')->insertOrIgnore($permission + [
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        foreach ([
            ['code' => 'platform-super-admin', 'name' => '平台超级管理员'],
            ['code' => 'tenant-admin', 'name' => '租户管理员'],
            ['code' => 'tenant-operator', 'name' => '租户运营'],
            ['code' => 'tenant-viewer', 'name' => '租户只读'],
        ] as $role) {
            DB::table('admin_roles')->insertOrIgnore($role + [
                'tenant_id' => null,
                'description' => 'Airphone system role',
                'is_system' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $allPermissionIds = DB::table('admin_permissions')->pluck('id')->all();
        $tenantAdminCodes = [
            'dashboard.view', 'tenants.view', 'bots.view', 'bots.manage', 'groups.view',
            'groups.manage', 'billing.view', 'red-packets.view',
            'red-packets.manage', 'audit.view', 'admins.manage',
        ];
        $operatorCodes = [
            'dashboard.view', 'bots.view', 'groups.view', 'groups.manage',
            'red-packets.view', 'red-packets.manage',
        ];
        $viewerCodes = ['dashboard.view', 'bots.view', 'groups.view', 'red-packets.view'];

        $rolePermissions = [
            'platform-super-admin' => $allPermissionIds,
            'tenant-admin' => DB::table('admin_permissions')->whereIn('code', $tenantAdminCodes)->pluck('id')->all(),
            'tenant-operator' => DB::table('admin_permissions')->whereIn('code', $operatorCodes)->pluck('id')->all(),
            'tenant-viewer' => DB::table('admin_permissions')->whereIn('code', $viewerCodes)->pluck('id')->all(),
        ];

        foreach ($rolePermissions as $roleCode => $permissionIds) {
            $roleId = DB::table('admin_roles')->whereNull('tenant_id')->where('code', $roleCode)->value('id');
            foreach ($permissionIds as $permissionId) {
                DB::table('admin_role_permissions')->insertOrIgnore([
                    'role_id' => $roleId,
                    'permission_id' => $permissionId,
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('personal_access_tokens');
        Schema::dropIfExists('admin_user_roles');
        Schema::dropIfExists('admin_role_permissions');
        Schema::dropIfExists('admin_permissions');
        Schema::dropIfExists('admin_roles');
        Schema::dropIfExists('admin_users');
        // The tenants table may belong to the pre-existing Pilot application.
    }
};
