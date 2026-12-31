# Implementation status

Last updated: 2026-12-31

## Implemented in bootstrap/minimal

### Telegram and group operations
- [x] PHP 8.3 Pilot API, MySQL 8.4 schema, Redis, Docker Compose and Caddy HTTPS
- [x] Telegram webhook path/header secret authentication and encrypted Bot tokens
- [x] Telegram update processing state machine and idempotent packet creation/claims
- [x] Group binding restricted to Telegram group owners/admins
- [x] U wallet freeze, claim settlement, refunds, cancellation and ledger entries
- [x] Packet expiry worker and smallest-claimant next-round candidate
- [x] Durable Telegram Outbox with unknown delivery state and no blind retries
- [x] Laravel Telegram webhook endpoint and gated Bot provisioning API
- [x] Tenant-scoped Bot listing/provisioning/disable APIs and Vue management page
- [x] Tenant-scoped group listing/enable/disable APIs and Vue management page
- [x] Telegram chat_member / my_chat_member join, leave, admin-role and Bot-removal tracking
- [x] Safe Webhook resync for existing Bots with secret rotation and disabled-on-ambiguous-outcome behavior
- [x] Member directory distinguishes Telegram-verified membership from message-observed users

### Platform identity and administration
- [x] Laravel 12 application, internal Docker preview and production image build
- [x] Sanctum administrator login/logout/profile via encrypted HttpOnly cookie (8-hour token expiry), admin Origin checks, Bearer-token opt-in and mandatory MFA enrollment
- [x] Login and MFA challenge rate limits
- [x] TOTP MFA setup/confirm/disable, encrypted secret storage and one-time hashed recovery codes
- [x] CLI-only administrator provisioning; no public registration endpoint
- [x] Tenant context middleware and tenant-scoped permission checks
- [x] Tenant list/create API and Vue tenant page
- [x] Administrator account creation/disable, token revocation and tenant-scoped role assignment
- [x] System roles, custom roles, permission assignment API and Vue permission matrix
- [x] Active Laravel PDO connection is shared with the existing red packet domain service

### SaaS billing and automatic packets
- [x] SaaS service wallets and ledger are isolated from group U wallets and ledger
- [x] Pay-as-you-go subscription, plan/rate management API and Vue page
- [x] Telegram Update usage metering with idempotency, precise decimal arithmetic and four-decimal half-up rounding
- [x] Stripe Checkout top-up order creation with idempotency
- [x] Stripe webhook signature/timestamp validation, order/amount/currency matching and idempotent ledger credit
- [x] Insufficient SaaS usage charge retry API and billing-page action after balance replenishment
- [x] Read-only group U/SaaS ledger reconciliation, packet accounting invariants and missing payment/usage ledger checks
- [x] Platform-only reconciliation API, CLI command and Vue operations page
- [x] Explicit Telegram-user automatic packet authorization, single/daily/lifetime budgets and timezone-aware schedules
- [x] Telegram commands for auto authorization, scheduling, revocation and owner-only resume
- [x] Laravel scheduler container dispatches due automatic packets; packet creation, budget debit and Outbox insertion share a transaction

### Frontend and deployment foundation
- [x] Vue 3 + TypeScript + Vite + Element Plus + Pinia console
- [x] Login/MFA, tenant, Bot/Webhook resync, group/member status, admin, role/permission, billing, plan, reconciliation and dual-control ledger adjustment pages
- [x] Docker Compose validation and Pilot/Laravel production image builds in CI
- [x] Server deployment guide documents secrets, migrations, scheduler and preview boundaries
- [x] Caddy edge request body cap (2 MiB), request header size cap (16 KiB), baseline security headers and same-origin CSP; Caddyfile syntax is checked in CI
- [x] Vue admin static production image, SPA fallback routing and same-origin Caddy routing for admin API/health endpoints; frontend image build is checked in CI

## Still required before complete SaaS / production
- [x] HttpOnly encrypted admin cookie, strict Origin validation for unsafe requests and Bearer disabled by default outside tests (see docs/ADMIN_AUTH.md)
- [x] Enforce mandatory MFA enrollment for all privileged accounts (ADMIN_MFA_REQUIRED=true by default; enrollment-only API scope until TOTP is confirmed)
- [x] Platform admin activity-history API/UI with filters and audit-chain verification for high-risk mutations (auth/MFA, tenants/quotas, admins/roles, Bots/groups, plans/subscriptions, top-ups, usage retries and ledger adjustments); [ ] extend coverage to every privileged operation and offsite immutable retention
- [x] Telegram moderation actions (ban/unban/restrict/promote/demote), audit trail and Telegram-visible group-admin roster sync; full ordinary-member roster enumeration is unavailable in the official Bot API (see TELEGRAM_MODERATION.md)
- [ ] Live Stripe test account/webhook acceptance, payment refunds/disputes and external settlement reconciliation
- [x] Reconciliation discrepancy repair requests with evidence reference, two-person approval, non-negative balance checks and ledger-backed adjustments (see ADJUSTMENT_AUDIT.md)
- [x] Admin ledger-adjustment dual control and hash-chain tamper detection; [ ] immutable/offsite-anchored audit retention and payment refund/dispute workflow
- [x] Outbox unknown/failed reconciliation UI, tenant-scoped safe manual resend and audited retry records
- [x] Telegram slash-command rate limit: default 10 per minute per Bot/chat/user, atomic persistent counter and SQLite/MySQL support (see TELEGRAM_ABUSE_CONTROLS.md); callback claims are deliberately excluded to preserve claim fairness
- [ ] Callback-query flood monitoring
- [x] Edge request/header size limits and security headers; [ ] connection-level limits and callback flood monitoring
- [x] MySQL 8.4 feature/integration suite plus independent multi-process acceptance (current test counts are reported by CI)
- [x] MySQL 8.4 multi-process concurrency acceptance: final packet claims, automatic budget reservations and distinct Stripe webhook event replays (see docs/CONCURRENCY_TESTS.md)
- [x] Automatic packet budget/concurrency acceptance against MySQL 8.4; [ ] live Telegram group acceptance with a real Bot
- [x] Local MySQL backup publishes atomically only after successful dump and gzip integrity verification; CI tests partial-failure cleanup, restore confirmation guards, invalid archives and pre-restore backup creation
- [x] Age-encrypted offsite backup upload and guarded decrypt/restore helper with remote SHA-256 verification and mocked CI coverage; [ ] provider retention policy, staging restore drill and point-in-time recovery
- [ ] Security review, secrets rotation, production deployment/rollback and live Telegram acceptance
- [ ] Staging browser acceptance of public SPA/API routing, cookie/CSRF/Origin behavior, production monitoring and connection-level flood controls

## Accounting and safety invariants
- U is an internal group ledger unit only; it is not USDT, not redeemable and not withdrawable.
- Group U balances and SaaS service credits are separate ledgers and must never be transferred between one another.
- Amounts use DECIMAL(20,4); do not use floating-point arithmetic.
- Wallet mutations are transactional and ledgered.
- Existing packet claims, settlement, cancellation and expiry refunds must not be blocked by tenant billing state.
- A Telegram API timeout is an unknown delivery outcome, not permission to blindly repeat a non-idempotent send.
- Automatic packet budgets are enforced at dispatch time; authorization must be initiated by the Telegram user, not by an administrator.
- Never commit .env, Bot tokens, payment credentials or private keys.

## Verification status
Latest verification is tracked by the GitHub Actions workflow on bootstrap/minimal; do not treat an in-progress or failed MySQL job as a completed acceptance run. The audit-chain implementation is tamper-evident, not DBA-immutable. Cookie authentication, Origin validation, tenant lifecycle and quota enforcement are covered by the SQLite/Laravel and MySQL 8.4 feature suites.

Latest fully green CI run: https://github.com/jintu2027/airphone/actions/runs/52975168971 (all six jobs passed on code head `560d2617c7179020c2a904777090a9226c1ef55d`). The subsequent off-site backup upload head passed the PHP/script test job (including mocked age/rclone upload), frontend build, API image, Compose/Caddy validation and MySQL integration; the Laravel image build was still running at last check: https://github.com/jintu2027/airphone/actions/runs/52975460928. The current guarded off-site restore head has passed PHP/script tests, frontend build and Compose/Caddy validation; API/Laravel image and MySQL jobs are still running: https://github.com/jintu2027/airphone/actions/runs/52975692389. CI validates code/build behavior only; it does not replace browser-based staging acceptance, a real restore drill or production acceptance.

Telegram slash-command throttling is configured at 10 commands per minute by default per Bot/chat/user; callback claims remain excluded to preserve fairness. Tenant suspension/restoration and configurable quotas are audited; suspended tenants cannot create new packets, bind new groups or create/resume automatic schedules, while existing claims and owner refunds remain available. Existing automatic schedules are skipped during suspension and continue after restoration.

Tenant resource quotas cover total Bot records, active groups, tenant admin accounts and active/paused automatic schedules. Quota changes are audited, and resource creation serializes on the tenant row to prevent concurrent quota overruns. All quotas default to unlimited until explicitly assigned; group-member counts, API volume and storage are not yet quota-metered.

The platform audit history now has a super-admin API and console view with tenant/actor/action filters, event details and hash-chain verification. High-risk mutation instrumentation covers authentication/MFA, tenants/quotas, admins/roles, Bots/groups, plans/subscriptions, top-ups, usage retries, Telegram moderation and ledger adjustments. It does not yet record every read-only or background action. The audit chain is tamper-evident, not immutable against a privileged database administrator; independent offsite/WORM checkpoints and restricted DB permissions remain production requirements.

Telegram moderation uses official Bot API methods and only updates local membership state after Telegram confirms the operation. Timeouts are marked as unknown and must be reconciled manually before retrying. The official Bot API cannot enumerate all ordinary group members; only observed members and the Telegram-visible administrator list can be synchronized.
