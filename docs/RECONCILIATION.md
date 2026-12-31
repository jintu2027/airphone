# Ledger reconciliation and recovery

## Run the read-only audit

Inside the Laravel API container:

- docker compose --profile laravel exec laravel-api php artisan ledger:reconcile
- docker compose --profile laravel exec laravel-api php artisan ledger:reconcile --limit=5000

The limit is a batch size, not a maximum record count. The command scans all group wallets, SaaS service wallets, packets, charged usage events and paid orders in bounded batches. It retains at most 50 sample rows per category while counting every detected discrepancy.

A platform super administrator can also request the same report from:

- GET /api/admin/operations/reconciliation?limit=5000

The Vue console exposes this as 账务对账. The endpoint is restricted to platform super administrators.

## Invariants checked

- Group U wallet available/frozen balances equal the sum of their ledger deltas.
- SaaS service wallet balance equals the sum of its service-ledger deltas.
- Packet total equals claimed amount + refunded amount + remaining amount for active packets.
- Packet freeze-ledger amount equals the packet's original total.
- Packet claim counts and remaining counts match packet status.
- Ledger, wallet, packet and claim tenant identifiers remain consistent.
- Charged usage events have a matching service-ledger debit.
- Paid payment orders have a matching service-ledger credit.
- Paid top-up amounts match their corresponding service-ledger credits; orphaned top-up ledger entries without a payment order are reported.
- Operational alerts include failed/stale Telegram updates, unknown/failed Outbox deliveries, paused/failed automatic packet runs and failed payment webhooks. Stripe refund events are held as failed/manual-review events until a separately audited wallet-reversal policy is implemented.

## What the report does not do

The report is read-only. It does not edit wallet balances, fabricate ledger rows, mark payments paid, retry unknown Telegram sends, or resume automatic packet schedules. A result of attention can include operational alerts such as a deliberately paused schedule; inspect each category rather than treating every alert as a proven accounting loss.

When a discrepancy appears:

1. Preserve a database backup and the report output.
2. Identify the tenant, wallet, packet, usage event or payment order from the sample.
3. Compare the source record, all ledger entries and the external provider/Telegram evidence.
4. Do not update balances directly in SQL.
5. Create a ledger adjustment request through the platform-only dual-control API, attach the evidence reference and a detailed reason, then have a different super administrator approve or reject it. Never update balances directly in SQL.

A ledger adjustment creates a pending request first; approval is performed by a different administrator, checks that balances do not become negative, writes the appropriate ledger entry and records before/after evidence in the audit event chain. The API is documented in ADJUSTMENT_AUDIT.md.

The audit hash chain is tamper-evident and detects event edits, deletion, reordering and chain-head mismatch when verified. It is not immutable against a database administrator who can rewrite both events and the chain head. Production must restrict database write privileges, export/anchor audit-chain heads to an independently controlled offsite system, and periodically verify retained backups. Production reconciliation should be run against a consistent database snapshot or a maintenance window for high-volume systems; this first version is not a point-in-time snapshot across all tables.
