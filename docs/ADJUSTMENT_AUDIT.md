# Ledger adjustment and audit-chain operations

## Scope

This workflow is for correcting a verified accounting discrepancy. Group U wallets and SaaS service-credit wallets remain separate. A request does not mutate a wallet; a second platform super administrator must approve it.

## API

All endpoints require an authenticated platform super administrator (is_super_admin=true).

- GET /api/admin/operations/ledger-adjustments?status=pending — list up to 200 requests; optional status is pending, applied or rejected.
- POST /api/admin/operations/ledger-adjustments — create a pending request.
- POST /api/admin/operations/ledger-adjustments/{requestId}/approve — apply a pending request as a different administrator.
- POST /api/admin/operations/ledger-adjustments/{requestId}/reject — reject a pending request with a reason.
- GET /api/admin/operations/audit-chain/verify — verify event hashes, previous-hash links and the stored chain head.

Example group U request:

```json
{
  "tenant_id": 12,
  "wallet_type": "group_u",
  "wallet_id": 301,
  "available_delta": "2.5000",
  "frozen_delta": "0.0000",
  "reason": "Correct verified opening balance after source review",
  "evidence_ref": "case://finance/2026-0042",
  "idempotency_key": "finance-case-2026-0042"
}
```

Example SaaS service-wallet request:

```json
{
  "tenant_id": 12,
  "wallet_type": "service",
  "wallet_id": 88,
  "amount_delta": "-3.0000",
  "reason": "Reverse a verified duplicate service top-up",
  "evidence_ref": "case://payments/2026-0088",
  "idempotency_key": "payment-case-2026-0088"
}
```

Amounts are signed decimal strings with at most four fractional digits. A group U request must provide at least one non-zero available_delta or frozen_delta, and must not include amount_delta. A service request must provide only a non-zero amount_delta. The request reason must contain 10–1000 characters. The idempotency key is tenant-scoped; replaying it with a different payload is rejected.

## Approval controls

1. Preserve the reconciliation report, source ledger entries, external payment/Telegram evidence and backup reference.
2. A platform super administrator creates the request and supplies an evidence reference and reason.
3. A different platform super administrator reviews the evidence and approves or rejects it.
4. Approval locks the wallet, verifies the request is still pending and the approver differs from the requester.
5. The service rejects any change that would make available, frozen or service balance negative.
6. Approval updates the wallet and inserts a ledger entry in one database transaction; it also marks the request applied and appends an audit event.
7. Rejection records the rejection reason in the audit event chain without changing the wallet.

The service writes operator_adjustment entries for group U and adjustment entries for SaaS service wallets. The ledger reference is adjustment_request and the ledger idempotency key is adjustment-request:{requestId}.

## Audit-chain verification

Each audit event stores a SHA-256 hash over the previous hash, tenant/admin IDs, action, subject, canonical JSON details and creation timestamp. A singleton chain-head row stores the most recent hash. Verification reports:

- previous_hash_mismatch when event ordering/linkage is broken;
- event_hash_mismatch when event contents no longer match the stored hash;
- chain_head_mismatch when the final event hash differs from the stored head.

The API is platform-super-admin-only. Run verification after adjustment batches and as part of operational audit checks.

## Important security limitation

The hash chain is tamper-evident, not immutable. It detects ordinary event modification/deletion/reordering and accidental chain-head corruption. A database administrator with unrestricted write access could rewrite both the events and chain head. The current migration intentionally avoids privileged MySQL triggers so it works with a least-privilege application account.

Before production, use a dedicated DB role that cannot directly update/delete audit rows, export signed chain-head checkpoints to independently controlled offsite/WORM storage, alert on verification failures, and test restoration of audit data. Do not describe the current database-only chain as immutable or non-repudiable.