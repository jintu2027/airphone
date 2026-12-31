# Airphone release verification

Run commands from the repository root.

## Laravel API

```bash
cd backend/laravel
composer install --no-interaction --prefer-dist
php artisan test
```

## MySQL integration and concurrency

Use the repository CI workflow as the reference environment. It validates Laravel feature tests against MySQL 8.4 and runs the multi-process red-packet claim acceptance test. Do not substitute SQLite-only results for the MySQL gate.

## Frontend and containers

```bash
cd frontend
npm ci
npm run type-check
npm run build
cd ..
docker compose config
docker compose build
```

## Admin authentication and tenant isolation

- Admin session credentials are issued only as encrypted, HttpOnly cookies; do not expose Sanctum access tokens to browser JavaScript.
- Require MFA enrollment before protected admin operations when `ADMIN_MFA_REQUIRED=true`; validate TOTP or a one-time recovery code at login.
- A challenge expires after five minutes and is invalidated after five failed attempts; verify the MFA endpoint rate limit independently.
- A disabled administrator must be rejected on every authenticated request, even if a stale personal access token remains in storage.
- Tenant administrators must supply their own `X-Tenant-ID`; a different tenant ID must not disclose data or permit mutation.
- Verify cross-tenant denial for groups, member directories, bots, Outbox records, billing events, and admin/role management.
- Removing a role or permission must take effect on the next request without requiring a new token.
- Verify admin origin restrictions, login throttling, MFA throttling, logout token revocation, and audit-chain integrity.

## Payment/webhook safety checks

- Verify Stripe signatures using the raw request body and a timestamp inside the configured tolerance.
- Confirm duplicate Stripe event delivery does not create duplicate service-credit ledger entries.
- Confirm amount, currency, order number, tenant ID, and Checkout Session ID match the persisted order before crediting.
- Never credit a top-up merely because a browser returns to the success URL; only a verified paid webhook can settle it.
- Refund webhooks are intentionally held as failed/manual-review events until a separately audited reversal policy handles credits that tenants may already have consumed; never silently mark refunds processed or debit a tenant wallet into an unexplained negative balance.
- Keep Stripe test and live credentials separate.

## Telegram delivery safety checks

- Treat network timeouts after request transmission as an unknown delivery outcome.
- Do not automatically resend an unknown Telegram send operation.
- Require an operator to verify non-delivery and provide a reason before queuing a manual resend.
- Preserve the original Outbox row and create a separately audited retry row.

## Backup and recovery

- Backup output is published only after the dump stream succeeds, the gzip file is non-empty, and `gzip -t` passes.
- CI runs a mocked backup test that verifies a successful archive can be decompressed and that a failed dump leaves no published partial archive. It also exercises restore confirmation refusal, invalid-gzip refusal, pre-restore backup creation and the mocked import stream.
- Copy encrypted backups to separate off-site storage and periodically perform a restore against a disposable database.
- Keep application writers stopped during restore; complete schema/version checks and read-only reconciliation before restarting them.

## Deployment gate

A release is not accepted until all CI jobs pass, secrets and HTTPS endpoints are configured on the target host, database migrations and backups are verified, and a restore/rollback drill has been completed. A successful container build alone is not a production deployment.
