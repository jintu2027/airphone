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

## Deployment gate

A release is not accepted until all CI jobs pass, secrets and HTTPS endpoints are configured on the target host, database migrations and backups are verified, and a restore/rollback drill has been completed. A successful container build alone is not a production deployment.
