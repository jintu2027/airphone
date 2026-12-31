# Implementation status

Last updated: 2026-12-31

## Implemented in bootstrap/minimal

- [x] PHP 8.3 Pilot API, MySQL 8.4 schema, Redis, Docker Compose and Caddy HTTPS
- [x] Telegram webhook path/header secret authentication and encrypted Bot tokens
- [x] Telegram update processing state machine and idempotent packet creation/claims
- [x] Group binding restricted to Telegram group owners/admins
- [x] U wallet freeze, claim settlement, refunds, cancellation and ledger entries
- [x] Packet expiry worker and smallest-claimant next-round candidate
- [x] Durable Telegram Outbox with unknown delivery state and no blind retries
- [x] Operator-only U credit CLI with ledger entries
- [x] Laravel 12 application, runtime config, health route and isolated Docker preview
- [x] Laravel bridge to existing RedPacketService through the active Laravel PDO handle
- [x] Laravel Sanctum administrator Bearer login/logout/profile; 8-hour token expiry
- [x] Login and MFA challenge rate limits
- [x] TOTP MFA setup/confirm/disable and encrypted MFA secret storage
- [x] One-time hashed recovery codes and expiring MFA challenge tokens
- [x] CLI-only administrator provisioning; no public registration endpoint
- [x] Tenant and administrator identity tables, seeded RBAC permissions and roles
- [x] Tenant context middleware and super-admin authorization middleware
- [x] Tenant list/create API; tenant admins are scoped to their own tenant
- [x] Vue 3 + TypeScript + Element Plus console, login/MFA pages, protected routes
- [x] Tenant page wired to authenticated tenant API
- [x] Account security page wired to MFA setup and recovery endpoints

## Still required before complete SaaS / production

- [ ] Latest all-jobs CI run green, including Laravel production image and frontend build
- [ ] Production-grade HttpOnly cookie/session auth or equivalent XSS-resistant token handling
- [ ] Enforce MFA enrollment policy for all privileged accounts before production
- [ ] Admin user/role management UI, custom roles, role assignment and permission matrix
- [ ] Tenant suspension/restore, tenant detail, quotas and audit trail
- [ ] Telegram Bot provisioning/management APIs and frontend integration
- [ ] Group/member management APIs, Telegram membership sync and permission checks
- [ ] Tenant subscription, payment integration, separate SaaS service-credit ledger and metered billing
- [ ] Automated red packets, explicit user consent, budget caps and scheduler
- [ ] Admin adjustment/refund dual control and ledger reconciliation
- [ ] Outbox unknown/failed reconciliation UI and safe manual resend workflow
- [ ] Rate limits and abuse controls for Telegram user commands and callbacks
- [ ] MySQL integration/concurrency tests against MySQL 8 (SQLite tests do not prove row-lock behavior)
- [ ] Ledger invariant/reconciliation tests, backup restore test, offsite encryption and PITR
- [ ] Security review, secrets rotation, production deployment/rollback and live Telegram acceptance

## Accounting invariants

- U is an internal group ledger unit only; it is not USDT, not redeemable and not withdrawable.
- Group U balances and SaaS service credits are separate ledgers and must never be transferred between one another.
- Amounts use DECIMAL(20,4); do not use floating-point arithmetic.
- Wallet mutations are transactional and ledgered.
- Never commit .env, Bot tokens, payment credentials or private keys.
- A Telegram API timeout is an unknown delivery outcome, not permission to blindly repeat a non-idempotent send.

## Verification status

The Laravel 12 and Vue CI pipelines have been exercised. A previous complete run passed Laravel feature tests, PHP lint, Pilot unit tests, Pilot Docker build and frontend typecheck/build. Subsequent UI/security refinements are still awaiting the latest branch run. The Laravel production image build was cancelled in an earlier run when a newer commit superseded it, so a full latest green run is still required. No live server deployment, MySQL row-lock concurrency test, real Telegram acceptance test or production cutover is claimed.
