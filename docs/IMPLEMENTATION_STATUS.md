# Implementation status

This branch contains only the minimal project bootstrap layer. It is not a completed SaaS application.

- [x] Repository bootstrap documentation and ignore rules
- [x] Local MySQL and Redis Compose services
- [x] Windows and Unix bootstrap scripts for Laravel 12 and Vue 3 + TypeScript
- [ ] Laravel tenant authentication and authorization
- [ ] Telegram bot registration and webhook verification
- [ ] Group and member binding
- [ ] Internal U ledger
- [ ] Red packet creation, claim, settlement, expiry and refund
- [ ] SaaS subscription, top-up and usage billing
- [ ] Admin and tenant web consoles
- [ ] Automated tests, CI and production deployment

## Accounting boundary

The in-product U balance is an internal ledger unit only. It is not USDT, does not represent a withdrawable asset, and must never be mixed with SaaS service-credit balances.

All monetary values must use fixed-precision decimal arithmetic. Balance changes must be recorded through an immutable ledger with idempotency and database transaction/locking controls.

## Bootstrap

Run scripts/bootstrap.ps1 on Windows PowerShell, or bash scripts/bootstrap.sh on macOS/Linux. Requirements: PHP 8.3+, Composer 2, Node.js 20+, npm. Docker Compose provides local MySQL and Redis.

Never commit .env, real Telegram tokens, payment credentials, private keys, or production secrets.
