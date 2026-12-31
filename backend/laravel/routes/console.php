<?php

use Airphone\AutoRedPacketService;
use Airphone\RedPacketService;
use App\Models\AdminUser;
use App\Services\LedgerReconciliationService;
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
        return 1;
    }

    if (AdminUser::query()->where('email', $email)->exists()) {
        $this->error('An administrator with this email already exists.');
        return 1;
    }

    if (!$isSuperAdmin && (!$tenantId || !Tenant::query()->whereKey($tenantId)->where('status', 'active')->exists())) {
        $this->error('A valid active --tenant is required for tenant administrators.');
        return 1;
    }

    $password = $this->secret('Initial password (minimum 14 characters)');
    if (!is_string($password) || strlen($password) < 14) {
        $this->error('Password must contain at least 14 characters.');
        return 1;
    }

    $confirmed = $this->secret('Confirm password');
    if (!hash_equals($password, (string) $confirmed)) {
        $this->error('Password confirmation does not match.');
        return 1;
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
    return 0;
})->purpose('Create a platform or tenant administrator without public registration');

Artisan::command('red-packets:auto-run {--limit=50}', function (): int {
    $pdo = DB::connection()->getPdo();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

    $limit = max(1, min(200, (int) $this->option('limit')));
    $completed = (new AutoRedPacketService($pdo, new RedPacketService($pdo)))->runDue($limit);

    $this->info("Automatic red packet schedules completed: {$completed}");

    return 0;
})->purpose('Dispatch due, explicitly authorized automatic red packet schedules');

Schedule::command('red-packets:auto-run --limit=50')
    ->everyMinute()
    ->withoutOverlapping(2);

Artisan::command('ledger:reconcile {--limit=1000}', function (): int {
    $report = app(LedgerReconciliationService::class)->run((int) $this->option('limit'));
    $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

    return $report['status'] === 'clean' ? 0 : 2;
})->purpose('Run read-only reconciliation for group U, SaaS ledgers and operational queues');
