<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

final class TenantServiceCreditService
{
    public function credit(
        int $tenantId,
        string $amount,
        string $idempotencyKey,
        string $entryType = 'topup',
        ?string $description = null,
        ?string $referenceType = null,
        ?string $referenceId = null,
    ): array {
        $this->assertPositiveDecimal($amount, 4, 16);
        $this->assertIdempotencyKey($idempotencyKey);
        if (!in_array($entryType, ['topup', 'refund', 'adjustment'], true)) {
            throw new InvalidArgumentException('Unsupported service credit entry type.');
        }

        return DB::transaction(function () use ($tenantId, $amount, $idempotencyKey, $entryType, $description, $referenceType, $referenceId): array {
            $wallet = DB::table('tenant_service_wallets')->where('tenant_id', $tenantId)->lockForUpdate()->first();
            if (!$wallet) {
                throw new RuntimeException('Tenant service wallet does not exist.');
            }

            $existing = DB::table('tenant_service_ledger_entries')
                ->where('tenant_id', $tenantId)
                ->where('idempotency_key', $idempotencyKey)
                ->first();
            if ($existing) {
                if ($existing->entry_type !== $entryType || bccomp((string) $existing->amount_delta, $amount, 4) !== 0) {
                    throw new RuntimeException('Idempotency key was already used with a different credit payload.');
                }
                return [
                    'ledger_entry_id' => (int) $existing->id,
                    'balance' => (string) $existing->balance_after,
                    'replayed' => true,
                ];
            }

            if ($wallet->status !== 'active') {
                throw new RuntimeException('Tenant service wallet is not active.');
            }

            $newBalance = bcadd((string) $wallet->balance, $amount, 4);
            DB::table('tenant_service_wallets')->where('id', $wallet->id)->update([
                'balance' => $newBalance,
                'updated_at' => now(),
            ]);

            $entryId = DB::table('tenant_service_ledger_entries')->insertGetId([
                'tenant_id' => $tenantId,
                'wallet_id' => $wallet->id,
                'entry_type' => $entryType,
                'amount_delta' => $amount,
                'balance_after' => $newBalance,
                'reference_type' => $referenceType,
                'reference_id' => $referenceId,
                'idempotency_key' => $idempotencyKey,
                'description' => $description,
                'created_at' => now(),
            ]);

            return [
                'ledger_entry_id' => $entryId,
                'balance' => $newBalance,
                'replayed' => false,
            ];
        }, 3);
    }

    public function recordUsage(
        int $tenantId,
        string $meterCode,
        string $quantity,
        string $idempotencyKey,
        ?string $sourceType = null,
        ?string $sourceId = null,
        array $metadata = [],
    ): array {
        if (!preg_match('/^[a-z][a-z0-9_.-]{1,79}$/', $meterCode)) {
            throw new InvalidArgumentException('Invalid service meter code.');
        }
        $this->assertPositiveDecimal($quantity, 6, 14);
        $this->assertIdempotencyKey($idempotencyKey);

        return DB::transaction(function () use ($tenantId, $meterCode, $quantity, $idempotencyKey, $sourceType, $sourceId, $metadata): array {
            $wallet = DB::table('tenant_service_wallets')->where('tenant_id', $tenantId)->lockForUpdate()->first();
            if (!$wallet) {
                throw new RuntimeException('Tenant service wallet does not exist.');
            }

            $existing = DB::table('service_usage_events')
                ->where('tenant_id', $tenantId)
                ->where('idempotency_key', $idempotencyKey)
                ->first();
            if ($existing) {
                if ($existing->meter_code !== $meterCode || bccomp((string) $existing->quantity, $quantity, 6) !== 0) {
                    throw new RuntimeException('Idempotency key was already used with a different usage payload.');
                }
                return [
                    'usage_event_id' => (int) $existing->id,
                    'status' => (string) $existing->status,
                    'amount' => (string) $existing->amount,
                    'balance' => (string) $wallet->balance,
                    'replayed' => true,
                ];
            }

            $subscription = DB::table('tenant_subscriptions')
                ->join('service_plans', 'service_plans.id', '=', 'tenant_subscriptions.plan_id')
                ->where('tenant_subscriptions.tenant_id', $tenantId)
                ->where('tenant_subscriptions.status', 'active')
                ->where('service_plans.status', 'active')
                ->select(['service_plans.id as plan_id', 'service_plans.currency'])
                ->first();

            $rate = $subscription
                ? DB::table('service_plan_rates')
                    ->where('plan_id', $subscription->plan_id)
                    ->where('meter_code', $meterCode)
                    ->where('is_active', true)
                    ->first()
                : null;

            $rateIsUsable = $rate
                && bccomp((string) $rate->billing_unit, '0', 6) > 0
                && bccomp((string) $rate->unit_price, '0', 8) >= 0
                && $subscription->currency === $wallet->currency;

            $amount = '0.0000';
            $status = 'unpriced';
            $rateId = null;
            $unitPrice = null;
            $billingUnit = null;

            if ($rateIsUsable) {
                $rateId = (int) $rate->id;
                $unitPrice = (string) $rate->unit_price;
                $billingUnit = (string) $rate->billing_unit;
                $raw = bcdiv(bcmul($quantity, $unitPrice, 14), $billingUnit, 10);
                $rounded = bcadd($raw, '0.00005', 10);
                $amount = bcadd($rounded, '0', 4);
                $status = 'insufficient_balance';
                if ($wallet->status === 'active' && bccomp((string) $wallet->balance, $amount, 4) >= 0) {
                    $status = 'charged';
                }
            }

            $eventId = DB::table('service_usage_events')->insertGetId([
                'tenant_id' => $tenantId,
                'wallet_id' => $wallet->id,
                'plan_rate_id' => $rateId,
                'meter_code' => $meterCode,
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'billing_unit' => $billingUnit,
                'amount' => $amount,
                'status' => $status,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'idempotency_key' => $idempotencyKey,
                'metadata' => $metadata === [] ? null : json_encode($metadata, JSON_THROW_ON_ERROR),
                'created_at' => now(),
                'charged_at' => $status === 'charged' ? now() : null,
            ]);

            if ($status === 'charged' && bccomp($amount, '0', 4) > 0) {
                $newBalance = bcsub((string) $wallet->balance, $amount, 4);
                DB::table('tenant_service_wallets')->where('id', $wallet->id)->update([
                    'balance' => $newBalance,
                    'updated_at' => now(),
                ]);
                DB::table('tenant_service_ledger_entries')->insert([
                    'tenant_id' => $tenantId,
                    'wallet_id' => $wallet->id,
                    'entry_type' => 'usage',
                    'amount_delta' => bcsub('0', $amount, 4),
                    'balance_after' => $newBalance,
                    'reference_type' => 'usage_event',
                    'reference_id' => (string) $eventId,
                    'idempotency_key' => 'usage-event:'.$eventId,
                    'description' => 'Usage: '.$meterCode,
                    'created_at' => now(),
                ]);
                $wallet->balance = $newBalance;
            }

            return [
                'usage_event_id' => $eventId,
                'status' => $status,
                'amount' => $amount,
                'balance' => (string) $wallet->balance,
                'replayed' => false,
            ];
        }, 3);
    }

    public function retryInsufficientUsage(int $tenantId, int $usageEventId): array
    {
        return DB::transaction(function () use ($tenantId, $usageEventId): array {
            $wallet = DB::table('tenant_service_wallets')->where('tenant_id', $tenantId)->lockForUpdate()->first();
            if (!$wallet) {
                throw new RuntimeException('Tenant service wallet does not exist.');
            }

            $event = DB::table('service_usage_events')
                ->where('id', $usageEventId)
                ->where('tenant_id', $tenantId)
                ->lockForUpdate()
                ->first();
            if (!$event) {
                throw new RuntimeException('Usage event does not exist.');
            }
            if ($event->status === 'charged') {
                return ['status' => 'charged', 'balance' => (string) $wallet->balance, 'replayed' => true];
            }
            if ($event->status !== 'insufficient_balance') {
                throw new RuntimeException('Only insufficient-balance usage events can be retried.');
            }
            if ($wallet->status !== 'active' || bccomp((string) $wallet->balance, (string) $event->amount, 4) < 0) {
                return ['status' => 'insufficient_balance', 'balance' => (string) $wallet->balance, 'replayed' => false];
            }

            $newBalance = bcsub((string) $wallet->balance, (string) $event->amount, 4);
            DB::table('tenant_service_wallets')->where('id', $wallet->id)->update([
                'balance' => $newBalance,
                'updated_at' => now(),
            ]);
            DB::table('tenant_service_ledger_entries')->insert([
                'tenant_id' => $tenantId,
                'wallet_id' => $wallet->id,
                'entry_type' => 'usage',
                'amount_delta' => bcsub('0', (string) $event->amount, 4),
                'balance_after' => $newBalance,
                'reference_type' => 'usage_event',
                'reference_id' => (string) $event->id,
                'idempotency_key' => 'usage-event:'.$event->id,
                'description' => 'Usage: '.$event->meter_code,
                'created_at' => now(),
            ]);
            DB::table('service_usage_events')->where('id', $event->id)->update([
                'status' => 'charged',
                'charged_at' => now(),
            ]);

            return ['status' => 'charged', 'balance' => $newBalance, 'replayed' => false];
        }, 3);
    }

    private function assertPositiveDecimal(string $value, int $scale, int $integerDigits): void
    {
        $pattern = '/^(0|[1-9][0-9]{0,'.($integerDigits - 1).'})(?:\\.([0-9]{1,'.$scale.'}))?$/';
        if (!preg_match($pattern, $value) || bccomp($value, '0', $scale) <= 0) {
            throw new InvalidArgumentException('Amount or quantity must be a positive decimal with supported precision.');
        }
    }

    private function assertIdempotencyKey(string $key): void
    {
        if ($key === '' || strlen($key) > 160 || !preg_match('/^[A-Za-z0-9:._-]+$/', $key)) {
            throw new InvalidArgumentException('Invalid idempotency key.');
        }
    }
}
