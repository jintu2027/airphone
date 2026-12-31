<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

final class LedgerReconciliationService
{
    public function run(int $limit = 1000): array
    {
        $limit = max(1, min(10000, $limit));

        $groupLedger = DB::table('ledger_entries')
            ->select('wallet_id')
            ->selectRaw('COALESCE(SUM(available_delta), 0) AS available_total')
            ->selectRaw('COALESCE(SUM(frozen_delta), 0) AS frozen_total')
            ->groupBy('wallet_id');

        $groupWalletsScanned = 0;
        $groupWalletIssues = [];
        $groupWalletDiscrepancyCount = 0;
        DB::table('user_wallets as w')
            ->leftJoinSub($groupLedger, 'l', 'l.wallet_id', '=', 'w.id')
            ->select(['w.id as id', 'w.tenant_id', 'w.available', 'w.frozen', 'l.available_total', 'l.frozen_total'])
            ->orderBy('w.id')
            ->chunkById($limit, function ($wallets) use (&$groupWalletsScanned, &$groupWalletIssues, &$groupWalletDiscrepancyCount): void {
                $groupWalletsScanned += $wallets->count();
                foreach ($wallets as $wallet) {
                    $ledgerAvailable = (string) ($wallet->available_total ?? '0.0000');
                    $ledgerFrozen = (string) ($wallet->frozen_total ?? '0.0000');
                    if (bccomp((string) $wallet->available, $ledgerAvailable, 4) !== 0
                        || bccomp((string) $wallet->frozen, $ledgerFrozen, 4) !== 0) {
                        $groupWalletDiscrepancyCount++;
                        if (count($groupWalletIssues) < 50) $groupWalletIssues[] = [
                            'wallet_id' => (int) $wallet->id,
                            'tenant_id' => (int) $wallet->tenant_id,
                            'available' => (string) $wallet->available,
                            'ledger_available' => $ledgerAvailable,
                            'frozen' => (string) $wallet->frozen,
                            'ledger_frozen' => $ledgerFrozen,
                        ];
                    }
                }
            }, 'w.id', 'id');

        $serviceLedger = DB::table('tenant_service_ledger_entries')
            ->select('wallet_id')
            ->selectRaw('COALESCE(SUM(amount_delta), 0) AS balance_total')
            ->groupBy('wallet_id');

        $serviceWalletsScanned = 0;
        $serviceWalletIssues = [];
        $serviceWalletDiscrepancyCount = 0;
        DB::table('tenant_service_wallets as w')
            ->leftJoinSub($serviceLedger, 'l', 'l.wallet_id', '=', 'w.id')
            ->select(['w.id as id', 'w.tenant_id', 'w.balance', 'l.balance_total'])
            ->orderBy('w.id')
            ->chunkById($limit, function ($wallets) use (&$serviceWalletsScanned, &$serviceWalletIssues, &$serviceWalletDiscrepancyCount): void {
                $serviceWalletsScanned += $wallets->count();
                foreach ($wallets as $wallet) {
                    $ledgerBalance = (string) ($wallet->balance_total ?? '0.0000');
                    if (bccomp((string) $wallet->balance, $ledgerBalance, 4) !== 0) {
                        $serviceWalletDiscrepancyCount++;
                        if (count($serviceWalletIssues) < 50) $serviceWalletIssues[] = [
                            'wallet_id' => (int) $wallet->id,
                            'tenant_id' => (int) $wallet->tenant_id,
                            'balance' => (string) $wallet->balance,
                            'ledger_balance' => $ledgerBalance,
                        ];
                    }
                }
            }, 'w.id', 'id');

        $claims = DB::table('red_packet_claims')
            ->select('red_packet_id')
            ->selectRaw('COUNT(*) AS claim_count')
            ->selectRaw('COALESCE(SUM(amount), 0) AS claim_total')
            ->groupBy('red_packet_id');

        $refunds = DB::table('ledger_entries')
            ->select('reference_id')
            ->selectRaw('COALESCE(SUM(available_delta), 0) AS refund_total')
            ->where('reference_type', 'redpacket')
            ->whereIn('entry_type', ['redpacket_cancel_refund', 'redpacket_expire_refund'])
            ->groupBy('reference_id');

        $freezes = DB::table('ledger_entries')
            ->select('reference_id')
            ->selectRaw('COALESCE(SUM(0 - available_delta), 0) AS freeze_total')
            ->where('reference_type', 'redpacket')
            ->where('entry_type', 'redpacket_freeze')
            ->groupBy('reference_id');

        $packetIssues = [];
        $packetDiscrepancyCount = 0;
        $packetsScanned = 0;
        DB::table('red_packets as p')
            ->leftJoinSub($claims, 'c', 'c.red_packet_id', '=', 'p.id')
            ->leftJoinSub($refunds, 'r', 'r.reference_id', '=', 'p.id')
            ->leftJoinSub($freezes, 'f', 'f.reference_id', '=', 'p.id')
            ->select([
                'p.id as id', 'p.tenant_id', 'p.status', 'p.total_amount', 'p.remaining_amount',
                'p.total_count', 'p.remaining_count', 'c.claim_count', 'c.claim_total',
                'r.refund_total', 'f.freeze_total',
            ])
            ->orderBy('p.id')
            ->chunkById($limit, function ($packets) use (&$packetIssues, &$packetsScanned, &$packetDiscrepancyCount): void {
                $packetsScanned += $packets->count();
                foreach ($packets as $packet) {
                    $claimed = (string) ($packet->claim_total ?? '0.0000');
                    $refunded = (string) ($packet->refund_total ?? '0.0000');
                    $remaining = (string) $packet->remaining_amount;
                    $freezeTotal = (string) ($packet->freeze_total ?? '0.0000');
                    $claimCount = (int) ($packet->claim_count ?? 0);
                    $remainingCount = (int) $packet->remaining_count;
                    $expectedAccounted = bcadd($claimed, $refunded, 4);
                    $validStatus = in_array($packet->status, ['active', 'completed', 'expired', 'cancelled'], true);

                    if ($packet->status === 'active') {
                        $expectedAccounted = bcadd($expectedAccounted, $remaining, 4);
                    } elseif (bccomp($remaining, '0', 4) !== 0 || $remainingCount !== 0) {
                        $validStatus = false;
                    }

                    $countInvariant = match ($packet->status) {
                        'active' => $claimCount + $remainingCount === (int) $packet->total_count,
                        'completed' => $claimCount === (int) $packet->total_count && $remainingCount === 0,
                        'expired', 'cancelled' => $remainingCount === 0,
                        default => false,
                    };

                    if (!$validStatus
                        || !$countInvariant
                        || bccomp((string) $packet->total_amount, $expectedAccounted, 4) !== 0
                        || bccomp((string) $packet->total_amount, $freezeTotal, 4) !== 0) {
                        $packetDiscrepancyCount++;
                        if (count($packetIssues) < 50) $packetIssues[] = [
                            'packet_id' => (int) $packet->id,
                            'tenant_id' => (int) $packet->tenant_id,
                            'status' => (string) $packet->status,
                            'total_amount' => (string) $packet->total_amount,
                            'claimed_amount' => $claimed,
                            'refunded_amount' => $refunded,
                            'remaining_amount' => $remaining,
                            'freeze_ledger_total' => $freezeTotal,
                            'claim_count' => $claimCount,
                            'remaining_count' => $remainingCount,
                            'total_count' => (int) $packet->total_count,
                        ];
                    }
                }
            }, 'p.id', 'id');

        $groupLedgerTenantMismatch = DB::table('ledger_entries as l')
            ->join('user_wallets as w', 'w.id', '=', 'l.wallet_id')
            ->whereColumn('l.tenant_id', '<>', 'w.tenant_id')
            ->count();

        $serviceLedgerTenantMismatch = DB::table('tenant_service_ledger_entries as l')
            ->join('tenant_service_wallets as w', 'w.id', '=', 'l.wallet_id')
            ->whereColumn('l.tenant_id', '<>', 'w.tenant_id')
            ->count();

        $claimTenantMismatch = DB::table('red_packet_claims as c')
            ->join('red_packets as p', 'p.id', '=', 'c.red_packet_id')
            ->whereColumn('c.tenant_id', '<>', 'p.tenant_id')
            ->count();

        $usageMissingLedger = [];
        $usageMissingLedgerCount = 0;
        DB::table('service_usage_events as e')
            ->leftJoin('tenant_service_ledger_entries as l', function ($join): void {
                $join->on('l.tenant_id', '=', 'e.tenant_id')
                    ->where('l.reference_type', '=', 'usage_event')
                    ->where('l.entry_type', '=', 'usage')
                    ->whereRaw('l.reference_id = CAST(e.id AS CHAR)');
            })
            ->where('e.status', 'charged')
            ->where('e.amount', '>', 0)
            ->whereNull('l.id')
            ->select(['e.id as id', 'e.tenant_id', 'e.amount', 'e.meter_code'])
            ->orderBy('e.id')
            ->chunkById($limit, function ($events) use (&$usageMissingLedger, &$usageMissingLedgerCount): void {
                foreach ($events as $event) {
                    $usageMissingLedgerCount++;
                    if (count($usageMissingLedger) < 50) {
                        $usageMissingLedger[] = [
                            'usage_event_id' => (int) $event->id,
                            'tenant_id' => (int) $event->tenant_id,
                            'amount' => (string) $event->amount,
                            'meter_code' => (string) $event->meter_code,
                        ];
                    }
                }
            }, 'e.id', 'id');

        $paidOrdersMissingLedger = [];
        $paidOrdersMissingLedgerCount = 0;
        DB::table('payment_orders as p')
            ->leftJoin('tenant_service_ledger_entries as l', function ($join): void {
                $join->on('l.tenant_id', '=', 'p.tenant_id')
                    ->where('l.reference_type', '=', 'payment_order')
                    ->where('l.entry_type', '=', 'topup')
                    ->whereRaw('l.reference_id = CAST(p.id AS CHAR)');
            })
            ->where('p.status', 'paid')
            ->whereNull('l.id')
            ->select(['p.id as id', 'p.tenant_id', 'p.amount', 'p.currency'])
            ->orderBy('p.id')
            ->chunkById($limit, function ($orders) use (&$paidOrdersMissingLedger, &$paidOrdersMissingLedgerCount): void {
                foreach ($orders as $order) {
                    $paidOrdersMissingLedgerCount++;
                    if (count($paidOrdersMissingLedger) < 50) {
                        $paidOrdersMissingLedger[] = [
                            'payment_order_id' => (int) $order->id,
                            'tenant_id' => (int) $order->tenant_id,
                            'amount' => (string) $order->amount,
                            'currency' => (string) $order->currency,
                        ];
                    }
                }
            }, 'p.id', 'id');


        $paidTopupAmountIssues = [];
        $paidTopupAmountDiscrepancyCount = 0;
        DB::table('payment_orders as p')
            ->join('tenant_service_ledger_entries as l', function ($join): void {
                $join->on('l.tenant_id', '=', 'p.tenant_id')
                    ->where('l.reference_type', '=', 'payment_order')
                    ->where('l.entry_type', '=', 'topup')
                    ->whereRaw('l.reference_id = CAST(p.id AS CHAR)');
            })
            ->where('p.status', 'paid')
            ->where(function ($query): void {
                $query->whereRaw('ABS(l.amount_delta - p.amount) > 0.00005')
                    ->orWhereRaw('ABS(l.amount_delta - l.amount_delta) > 0.00005');
            })
            ->select(['p.id as id', 'p.tenant_id', 'p.amount as order_amount', 'l.amount_delta as ledger_amount'])
            ->orderBy('p.id')
            ->chunkById($limit, function ($orders) use (&$paidTopupAmountIssues, &$paidTopupAmountDiscrepancyCount): void {
                foreach ($orders as $order) {
                    $paidTopupAmountDiscrepancyCount++;
                    if (count($paidTopupAmountIssues) < 50) {
                        $paidTopupAmountIssues[] = [
                            'payment_order_id' => (int) $order->id,
                            'tenant_id' => (int) $order->tenant_id,
                            'order_amount' => (string) $order->order_amount,
                            'ledger_amount' => (string) $order->ledger_amount,
                        ];
                    }
                }
            }, 'p.id', 'id');

        $orphanedTopupLedger = [];
        $orphanedTopupLedgerCount = 0;
        DB::table('tenant_service_ledger_entries as l')
            ->leftJoin('payment_orders as p', function ($join): void {
                $join->on('p.tenant_id', '=', 'l.tenant_id')
                    ->whereRaw('l.reference_id = CAST(p.id AS CHAR)');
            })
            ->where('l.entry_type', 'topup')
            ->where('l.reference_type', 'payment_order')
            ->whereNull('p.id')
            ->select(['l.id', 'l.tenant_id', 'l.reference_id', 'l.amount_delta'])
            ->orderBy('l.id')
            ->chunkById($limit, function ($entries) use (&$orphanedTopupLedger, &$orphanedTopupLedgerCount): void {
                foreach ($entries as $entry) {
                    $orphanedTopupLedgerCount++;
                    if (count($orphanedTopupLedger) < 50) {
                        $orphanedTopupLedger[] = [
                            'ledger_entry_id' => (int) $entry->id,
                            'tenant_id' => (int) $entry->tenant_id,
                            'payment_order_id' => (string) $entry->reference_id,
                            'amount' => (string) $entry->amount_delta,
                        ];
                    }
                }
            }, 'l.id', 'id');

        $checks = [
            'group_wallets' => [
                'scanned' => $groupWalletsScanned,
                'discrepancies' => $groupWalletDiscrepancyCount,
                'samples' => $groupWalletIssues,
            ],
            'service_wallets' => [
                'scanned' => $serviceWalletsScanned,
                'discrepancies' => $serviceWalletDiscrepancyCount,
                'samples' => $serviceWalletIssues,
            ],
            'red_packets' => [
                'scanned' => $packetsScanned,
                'discrepancies' => $packetDiscrepancyCount,
                'samples' => $packetIssues,
            ],
            'group_ledger_tenant_mismatch' => [
                'discrepancies' => (int) $groupLedgerTenantMismatch,
                'samples' => [],
            ],
            'service_ledger_tenant_mismatch' => [
                'discrepancies' => (int) $serviceLedgerTenantMismatch,
                'samples' => [],
            ],
            'packet_claim_tenant_mismatch' => [
                'discrepancies' => (int) $claimTenantMismatch,
                'samples' => [],
            ],
            'charged_usage_missing_ledger' => [
                'discrepancies' => $usageMissingLedgerCount,
                'samples' => array_slice($usageMissingLedger, 0, 50),
            ],
            'paid_orders_missing_ledger' => [
                'discrepancies' => $paidOrdersMissingLedgerCount,
                'samples' => array_slice($paidOrdersMissingLedger, 0, 50),
            ],
            'paid_topup_amount_mismatch' => [
                'discrepancies' => $paidTopupAmountDiscrepancyCount,
                'samples' => array_slice($paidTopupAmountIssues, 0, 50),
            ],
            'orphaned_topup_ledger_entries' => [
                'discrepancies' => $orphanedTopupLedgerCount,
                'samples' => array_slice($orphanedTopupLedger, 0, 50),
            ],
        ];

        $alerts = [
            'telegram_updates_failed' => DB::table('telegram_updates')->where('status', 'failed')->count(),
            'telegram_updates_stale_processing' => DB::table('telegram_updates')
                ->where('status', 'processing')
                ->where('updated_at', '<', now()->subMinutes(5))
                ->count(),
            'telegram_outbox_unknown' => DB::table('telegram_outbox')->where('status', 'unknown')->count(),
            'telegram_outbox_failed' => DB::table('telegram_outbox')->where('status', 'failed')->count(),
            'automatic_packet_schedules_paused' => DB::table('auto_red_packet_schedules')->where('status', 'paused')->count(),
            'automatic_packet_runs_failed' => DB::table('auto_red_packet_runs')->where('status', 'failed')->count(),
            'payment_webhook_events_failed' => DB::table('payment_webhook_events')->where('status', 'failed')->count(),
        ];

        $discrepancyCount = array_sum(array_map(
            static fn (array $check): int => (int) $check['discrepancies'],
            $checks,
        ));
        $alertCount = array_sum($alerts);

        return [
            'status' => $discrepancyCount === 0 && $alertCount === 0 ? 'clean' : 'attention',
            'generated_at' => now()->toISOString(),
            'batch_size' => $limit,
            'discrepancy_count' => $discrepancyCount,
            'alert_count' => $alertCount,
            'checks' => $checks,
            'alerts' => $alerts,
        ];
    }
}
