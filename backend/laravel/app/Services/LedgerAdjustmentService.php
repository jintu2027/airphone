<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

final class LedgerAdjustmentService
{
    public function createRequest(
        int $tenantId,
        string $walletType,
        int $walletId,
        ?string $amountDelta,
        ?string $availableDelta,
        ?string $frozenDelta,
        string $reason,
        ?string $evidenceRef,
        string $idempotencyKey,
        int $adminId,
    ): array {
        if (!in_array($walletType, ['group_u', 'service'], true)) {
            throw new InvalidArgumentException('Unsupported wallet type.');
        }
        if (mb_strlen(trim($reason)) < 10 || mb_strlen($reason) > 1000) {
            throw new InvalidArgumentException('A reason of 10 to 1000 characters is required.');
        }
        if ($idempotencyKey === '' || strlen($idempotencyKey) > 160 || !preg_match('/^[A-Za-z0-9:._-]+$/', $idempotencyKey)) {
            throw new InvalidArgumentException('Invalid idempotency key.');
        }
        if ($evidenceRef !== null && mb_strlen($evidenceRef) > 255) {
            throw new InvalidArgumentException('Evidence reference is too long.');
        }

        if ($walletType === 'service') {
            $this->assertSignedDecimal($amountDelta);
            if ($availableDelta !== null || $frozenDelta !== null || bccomp($amountDelta, '0', 4) === 0) {
                throw new InvalidArgumentException('Service-wallet adjustment requires only a non-zero amount_delta.');
            }
        } else {
            $this->assertSignedDecimal($availableDelta);
            $this->assertSignedDecimal($frozenDelta);
            if ($amountDelta !== null
                || (bccomp($availableDelta, '0', 4) === 0 && bccomp($frozenDelta, '0', 4) === 0)) {
                throw new InvalidArgumentException('Group-wallet adjustment requires a non-zero available_delta or frozen_delta.');
            }
        }

        return DB::transaction(function () use (
            $tenantId, $walletType, $walletId, $amountDelta, $availableDelta, $frozenDelta,
            $reason, $evidenceRef, $idempotencyKey, $adminId
        ): array {
            $wallet = $this->lockWallet($tenantId, $walletType, $walletId);
            $existing = DB::table('ledger_adjustment_requests')
                ->where('tenant_id', $tenantId)
                ->where('idempotency_key', $idempotencyKey)
                ->lockForUpdate()
                ->first();
            if ($existing) {
                $same = $existing->wallet_type === $walletType
                    && (int) $existing->wallet_id === $walletId
                    && $existing->reason === trim($reason)
                    && $existing->evidence_ref === $evidenceRef
                    && $this->sameNullableDecimal($existing->amount_delta, $amountDelta)
                    && $this->sameNullableDecimal($existing->available_delta, $availableDelta)
                    && $this->sameNullableDecimal($existing->frozen_delta, $frozenDelta);
                if (!$same) {
                    throw new RuntimeException('Adjustment idempotency key was reused with a different payload.');
                }
                return ['request_id' => (int) $existing->id, 'status' => $existing->status, 'replayed' => true];
            }

            $id = DB::table('ledger_adjustment_requests')->insertGetId([
                'tenant_id' => $tenantId,
                'wallet_type' => $walletType,
                'wallet_id' => $walletId,
                'amount_delta' => $amountDelta,
                'available_delta' => $availableDelta,
                'frozen_delta' => $frozenDelta,
                'reason' => trim($reason),
                'evidence_ref' => $evidenceRef,
                'idempotency_key' => $idempotencyKey,
                'status' => 'pending',
                'requested_by' => $adminId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $this->appendAudit($tenantId, $adminId, 'ledger_adjustment.requested', 'ledger_adjustment_request', (string) $id, [
                'wallet_type' => $walletType,
                'wallet_id' => $walletId,
                'amount_delta' => $amountDelta,
                'available_delta' => $availableDelta,
                'frozen_delta' => $frozenDelta,
                'reason' => trim($reason),
                'evidence_ref' => $evidenceRef,
                'wallet_before' => $this->walletSnapshot($walletType, $wallet),
            ]);

            return ['request_id' => $id, 'status' => 'pending', 'replayed' => false];
        }, 3);
    }

    public function approve(int $requestId, int $adminId): array
    {
        return DB::transaction(function () use ($requestId, $adminId): array {
            // Use wallet -> request -> audit-head lock order everywhere to reduce deadlock risk.
            $reference = DB::table('ledger_adjustment_requests')->where('id', $requestId)->first();
            if (!$reference) {
                throw new RuntimeException('Adjustment request does not exist.');
            }
            $wallet = $this->lockWallet((int) $reference->tenant_id, $reference->wallet_type, (int) $reference->wallet_id);
            $request = DB::table('ledger_adjustment_requests')->where('id', $requestId)->lockForUpdate()->first();
            if (!$request || $request->status !== 'pending') {
                throw new RuntimeException('Only a pending adjustment request can be approved.');
            }
            if ((int) $request->requested_by === $adminId) {
                throw new RuntimeException('The requester cannot approve their own adjustment.');
            }
            $before = $this->walletSnapshot($request->wallet_type, $wallet);

            if ($request->wallet_type === 'service') {
                $newBalance = bcadd((string) $wallet->balance, (string) $request->amount_delta, 4);
                if (bccomp($newBalance, '0', 4) < 0) {
                    throw new RuntimeException('Adjustment would make the service wallet balance negative.');
                }
                DB::table('tenant_service_wallets')->where('id', $wallet->id)->update([
                    'balance' => $newBalance,
                    'updated_at' => now(),
                ]);
                DB::table('tenant_service_ledger_entries')->insert([
                    'tenant_id' => $request->tenant_id,
                    'wallet_id' => $wallet->id,
                    'entry_type' => 'adjustment',
                    'amount_delta' => $request->amount_delta,
                    'balance_after' => $newBalance,
                    'reference_type' => 'adjustment_request',
                    'reference_id' => (string) $request->id,
                    'idempotency_key' => 'adjustment-request:'.$request->id,
                    'description' => 'Approved adjustment: '.$request->reason,
                    'created_at' => now(),
                ]);
                $after = ['balance' => $newBalance, 'currency' => $wallet->currency];
            } else {
                $newAvailable = bcadd((string) $wallet->available, (string) $request->available_delta, 4);
                $newFrozen = bcadd((string) $wallet->frozen, (string) $request->frozen_delta, 4);
                if (bccomp($newAvailable, '0', 4) < 0 || bccomp($newFrozen, '0', 4) < 0) {
                    throw new RuntimeException('Adjustment would make a group wallet balance negative.');
                }
                DB::table('user_wallets')->where('id', $wallet->id)->update([
                    'available' => $newAvailable,
                    'frozen' => $newFrozen,
                    'updated_at' => now(),
                ]);
                DB::table('ledger_entries')->insert([
                    'tenant_id' => $request->tenant_id,
                    'wallet_id' => $wallet->id,
                    'entry_type' => 'operator_adjustment',
                    'available_delta' => $request->available_delta,
                    'frozen_delta' => $request->frozen_delta,
                    'reference_type' => 'adjustment_request',
                    'reference_id' => $request->id,
                    'idempotency_key' => 'adjustment-request:'.$request->id,
                    'created_at' => now(),
                ]);
                $after = ['available' => $newAvailable, 'frozen' => $newFrozen];
            }

            DB::table('ledger_adjustment_requests')->where('id', $requestId)->update([
                'status' => 'applied',
                'approved_by' => $adminId,
                'approved_at' => now(),
                'updated_at' => now(),
            ]);
            $this->appendAudit((int) $request->tenant_id, $adminId, 'ledger_adjustment.applied', 'ledger_adjustment_request', (string) $requestId, [
                'wallet_type' => $request->wallet_type,
                'wallet_id' => (int) $request->wallet_id,
                'before' => $before,
                'after' => $after,
                'reason' => $request->reason,
                'evidence_ref' => $request->evidence_ref,
                'requested_by' => (int) $request->requested_by,
            ]);

            return ['request_id' => $requestId, 'status' => 'applied', 'wallet' => $after];
        }, 3);
    }

    public function reject(int $requestId, int $adminId, string $reason): array
    {
        if (mb_strlen(trim($reason)) < 10 || mb_strlen($reason) > 1000) {
            throw new InvalidArgumentException('A rejection reason of 10 to 1000 characters is required.');
        }

        return DB::transaction(function () use ($requestId, $adminId, $reason): array {
            $request = DB::table('ledger_adjustment_requests')->where('id', $requestId)->lockForUpdate()->first();
            if (!$request || $request->status !== 'pending') {
                throw new RuntimeException('Only a pending adjustment request can be rejected.');
            }
            if ((int) $request->requested_by === $adminId) {
                throw new RuntimeException('The requester cannot reject their own adjustment.');
            }
            DB::table('ledger_adjustment_requests')->where('id', $requestId)->update([
                'status' => 'rejected',
                'approved_by' => $adminId,
                'rejected_at' => now(),
                'updated_at' => now(),
            ]);
            $this->appendAudit((int) $request->tenant_id, $adminId, 'ledger_adjustment.rejected', 'ledger_adjustment_request', (string) $requestId, [
                'reason' => trim($reason),
                'request_reason' => $request->reason,
                'requested_by' => (int) $request->requested_by,
            ]);
            return ['request_id' => $requestId, 'status' => 'rejected'];
        }, 3);
    }

    public function recordAuditEvent(?int $tenantId, ?int $adminId, string $action, string $subjectType, string $subjectId, array $details): void
    {
        DB::transaction(function () use ($tenantId, $adminId, $action, $subjectType, $subjectId, $details): void {
            $this->appendAudit($tenantId, $adminId, $action, $subjectType, $subjectId, $details);
        }, 3);
    }

    public function verifyAuditChain(): array
    {
        $previous = str_repeat('0', 64);
        $scanned = 0;
        foreach (DB::table('admin_audit_events')->orderBy('id')->cursor() as $event) {
            $decodedDetails = is_string($event->details)
                ? json_decode($event->details, true, 512, JSON_THROW_ON_ERROR)
                : (array) $event->details;
            $details = json_encode($this->canonicalize($decodedDetails), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            if (!hash_equals($previous, (string) $event->previous_hash)) {
                return ['valid' => false, 'scanned' => $scanned, 'broken_event_id' => (int) $event->id, 'reason' => 'previous_hash_mismatch'];
            }
            $expected = $this->auditHash(
                $previous,
                $event->tenant_id === null ? null : (int) $event->tenant_id,
                $event->actor_admin_id === null ? null : (int) $event->actor_admin_id,
                (string) $event->action,
                (string) $event->subject_type,
                (string) $event->subject_id,
                $details,
                (string) $event->created_at,
            );
            if (!hash_equals($expected, (string) $event->event_hash)) {
                return ['valid' => false, 'scanned' => $scanned, 'broken_event_id' => (int) $event->id, 'reason' => 'event_hash_mismatch'];
            }
            $previous = (string) $event->event_hash;
            $scanned++;
        }
        $head = DB::table('admin_audit_chain_heads')->where('id', 1)->value('last_hash');
        if (!hash_equals($previous, (string) $head)) {
            return ['valid' => false, 'scanned' => $scanned, 'broken_event_id' => null, 'reason' => 'chain_head_mismatch'];
        }
        return ['valid' => true, 'scanned' => $scanned, 'broken_event_id' => null, 'reason' => null];
    }

    private function lockWallet(int $tenantId, string $walletType, int $walletId): object
    {
        $table = $walletType === 'group_u' ? 'user_wallets' : 'tenant_service_wallets';
        $wallet = DB::table($table)->where('id', $walletId)->where('tenant_id', $tenantId)->lockForUpdate()->first();
        if (!$wallet) {
            throw new RuntimeException('Wallet does not exist in the specified tenant.');
        }
        return $wallet;
    }

    private function walletSnapshot(string $walletType, object $wallet): array
    {
        return $walletType === 'service'
            ? ['balance' => (string) $wallet->balance, 'currency' => (string) $wallet->currency]
            : ['available' => (string) $wallet->available, 'frozen' => (string) $wallet->frozen];
    }

    private function appendAudit(?int $tenantId, ?int $adminId, string $action, string $subjectType, string $subjectId, array $details): void
    {
        $head = DB::table('admin_audit_chain_heads')->where('id', 1)->lockForUpdate()->first();
        if (!$head) {
            throw new RuntimeException('Audit chain head is missing.');
        }
        $previous = (string) $head->last_hash;
        $detailsJson = json_encode($this->canonicalize($details), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $createdAt = now()->format('Y-m-d H:i:s');
        $hash = $this->auditHash($previous, $tenantId, $adminId, $action, $subjectType, $subjectId, $detailsJson, $createdAt);
        DB::table('admin_audit_events')->insert([
            'tenant_id' => $tenantId,
            'actor_admin_id' => $adminId,
            'action' => $action,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'details' => $detailsJson,
            'previous_hash' => $previous,
            'event_hash' => $hash,
            'created_at' => $createdAt,
        ]);
        DB::table('admin_audit_chain_heads')->where('id', 1)->update([
            'last_hash' => $hash,
            'updated_at' => now(),
        ]);
    }

    private function auditHash(string $previous, ?int $tenantId, ?int $adminId, string $action, string $subjectType, string $subjectId, string $detailsJson, string $createdAt): string
    {
        return hash('sha256', implode("\n", [
            $previous,
            $tenantId === null ? '' : (string) $tenantId,
            $adminId === null ? '' : (string) $adminId,
            $action,
            $subjectType,
            $subjectId,
            $detailsJson,
            $createdAt,
        ]));
    }

    private function canonicalize(array $value): array
    {
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = $this->canonicalize($item);
            }
        }
        if (!array_is_list($value)) {
            ksort($value, SORT_STRING);
        }
        return $value;
    }

    private function sameNullableDecimal(mixed $left, ?string $right): bool
    {
        if ($left === null || $right === null) {
            return $left === null && $right === null;
        }
        return bccomp((string) $left, $right, 4) === 0;
    }

    private function assertSignedDecimal(?string $value): void
    {
        if ($value === null || !preg_match('/^-?(?:0|[1-9][0-9]{0,15})(?:\.[0-9]{1,4})?$/', $value)) {
            throw new InvalidArgumentException('A signed decimal with up to four fractional digits is required.');
        }
    }
}
