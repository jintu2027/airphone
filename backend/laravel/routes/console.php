<?php

use App\Models\AdminUser;
use App\Models\Tenant;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

Artisan::command('admin:create {email} {--name=} {--tenant=} {--super-admin}', function (string $email): int {
    $email = Str::lower(trim($email));
    $name = trim((string) $this->option('name'));
    $isSuperAdmin = (bool) $this->option('super-admin');
    $tenantId = $this->option('tenant');

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $this->error('Email address is invalid.');
        return self::FAILURE;
    }

    if (AdminUser::query()->where('email', $email)->exists()) {
        $this->error('An administrator with this email already exists.');
        return self::FAILURE;
    }

    if (!$isSuperAdmin && (!$tenantId || !Tenant::query()->whereKey($tenantId)->where('status', 'active')->exists())) {
        $this->error('A valid active --tenant is required for tenant administrators.');
        return self::FAILURE;
    }

    $password = $this->secret('Initial password (minimum 14 characters)');
    if (!is_string($password) || strlen($password) < 14) {
        $this->error('Password must contain at least 14 characters.');
        return self::FAILURE;
    }

    $confirmed = $this->secret('Confirm password');
    if (!hash_equals($password, (string) $confirmed)) {
        $this->error('Password confirmation does not match.');
        return self::FAILURE;
    }

    DB::transaction(function () use ($email, $name, $isSuperAdmin, $tenantId, $password): void {
        $user = AdminUser::query()->create([
            'name' => $name !== '' ? $name : $email,
            'email' => $email,
            'password' => Hash::make($password),
            'tenant_id' => $isSuperAdmin ? null : (int) $tenantId,
            'is_super_admin' => $isSuperAdmin,
            'is_active' => true,
        ]);

        if (!$isSuperAdmin) {
            $roleId = DB::table('admin_roles')
                ->whereNull('tenant_id')
                ->where('code', 'tenant-admin')
                ->value('id');

            DB::table('admin_user_roles')->insert([
                'admin_user_id' => $user->id,
                'role_id' => $roleId,
                'tenant_id' => (int) $tenantId,
            ]);
        }
    });

    $this->info('Administrator account created. Require MFA enrollment before production use.');
    return self::SUCCESS;
})->purpose('Create a platform or tenant administrator without public registration');

use Illuminate\Support\Facades\Schedule;

// Domain jobs are registered here as they are migrated from the pilot.
