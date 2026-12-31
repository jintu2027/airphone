<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class TenantQuotaService
{
    /**
     * Call inside the resource-creation transaction. This method locks the tenant
     * row before counting, serializing concurrent quota-consuming operations.
     */
    public function assertWithinLimit(int $tenantId, string $resource, int $additional = 1): void
    {
        $columns = [
            'bots' => 'max_bots',
            'groups' => 'max_groups',
            'admins' => 'max_admins',
            'auto_schedules' => 'max_auto_schedules',
        ];
        if (!isset($columns[$resource]) || $additional < 1) {
            throw new InvalidArgumentException('Unsupported tenant quota resource.');
        }

        $tenant = DB::table('tenants')->where('id', $tenantId)->lockForUpdate()->first();
        abort_unless($tenant && $tenant->status === 'active', 422, '租户不存在或已暂停。');

        $maximum = DB::table('tenant_quotas')
            ->where('tenant_id', $tenantId)
            ->value($columns[$resource]);
        if ($maximum === null) {
            return;
        }

        $current = match ($resource) {
            'bots' => DB::table('telegram_bots')->where('tenant_id', $tenantId)->count(),
            'groups' => DB::table('telegram_groups')->where('tenant_id', $tenantId)->where('status', 'active')->count(),
            'admins' => DB::table('admin_users')->where('tenant_id', $tenantId)->where('is_super_admin', false)->count(),
            'auto_schedules' => DB::table('auto_red_packet_schedules')
                ->where('tenant_id', $tenantId)
                ->whereIn('status', ['active', 'paused'])
                ->count(),
        };

        $labels = [
            'bots' => '机器人',
            'groups' => '群组',
            'admins' => '管理员',
            'auto_schedules' => '自动红包计划',
        ];
        abort_if(
            $current + $additional > (int) $maximum,
            429,
            '租户'.$labels[$resource].'数量已达到配额上限（'.$maximum.'）。请联系平台管理员调整配额。',
        );
    }
}
