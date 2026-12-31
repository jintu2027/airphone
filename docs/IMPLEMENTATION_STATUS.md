# Implementation status

Last updated: 2026-12-31

## Implemented in bootstrap/minimal

- [x] Repository bootstrap docs and ignore rules
- [x] PHP 8.3 Apache API container and JSON front controller (pilot architecture; not yet the selected Laravel 12 production stack)
- [x] MySQL 8.4 schema for tenants, Telegram bots, per-chat U wallets, packets, claims, ledger entries and Telegram update processing
- [x] Telegram webhook path-secret and header-secret validation
- [x] Telegram update state machine: received / processing / processed / failed, attempt count, error capture and stale processing lease recovery
- [x] Red-packet create idempotency keyed by Telegram bot/update; claim retry returns the original claim amount
- [x] Telegram group binding restricted to group owner/admin via /bind
- [x] Encrypted Telegram Bot token storage (sodium secretbox)
- [x] CLI bot provisioning with Telegram getMe/setWebhook
- [x] /start, /balance and /redpacket amount count commands
- [x] Inline-button claim callback
- [x] Transactional wallet freeze and claim settlement with row locks and idempotent ledger keys
- [x] 24-hour default packet expiry, expiry check during claim, scheduled unclaimed-balance refund worker, and sender cancellation/refund
- [x] Smallest-claimant next-round candidate; equal amounts break by earliest claim timestamp, then claim row ID
- [x] Durable Telegram sendMessage outbox with unique update/sequence keys and a Compose worker
- [x] Ambiguous send outcomes become unknown and are not blindly retried; explicit Telegram rejection is marked failed
- [x] Operator-only CLI U credit tool with ledger entry
- [x] Docker Compose, private MySQL/Redis network, outbox worker and Caddy automatic HTTPS
- [x] Ubuntu deployment guide and migration instructions 002–006
- [x] Compressed MySQL backup script (offsite encryption/retention still manual)
- [x] Pilot PHP syntax checks, amount/split unit tests and Docker image build in GitHub Actions

## Migration and product UI progress

- [x] Laravel 12 application skeleton, runtime config, health route, Docker preview profile and CI job
- [x] Laravel Service Container bridge for the existing RedPacketService using Laravel's active PDO connection
- [ ] Laravel database integration, transaction and concurrency tests (not yet passed)
- [ ] Laravel production cutover and removal of duplicate Pilot entry points
- [x] Vue 3 + TypeScript + Vite + Element Plus admin console scaffold; dashboard health probe and navigation
- [ ] Admin login, API token/session lifecycle and actual protected admin routes
- [ ] Super-admin tenant management, RBAC and MFA
- [ ] Telegram Bot and group management pages wired to authenticated APIs
- [ ] Tenant subscription, payment provider integration, SaaS service-credit wallet and metered billing (kept separate from group U)
- [ ] Verified group/member binding and user identity lifecycle beyond the current /bind check
- [ ] Automated red packets, user consent, budgets, reservations and scheduler
- [ ] Admin-initiated manual adjustment/refund workflow with dual control
- [ ] Admin-facing outbox unknown/failed reconciliation and safe manual resend controls
- [ ] Rate limiting, abuse controls, monitoring and alerting
- [ ] Automated database integration, concurrency, ledger reconciliation and restore tests
- [ ] Backup automation, offsite encryption/retention, PITR and disaster recovery drill
- [ ] Production secrets rotation, independent security review and live Telegram acceptance test
- [ ] Production deployment and rollback runbook

## Accounting invariants

- U is an internal group ledger unit only; it is not USDT, not redeemable and not withdrawable.
- Group U balances and SaaS service credits are separate ledgers and must never be transferred between one another.
- Amounts use DECIMAL(20,4); do not use floating-point arithmetic.
- Wallet mutations are transactional and ledgered.
- Never commit .env, Bot tokens, payment credentials or private keys.
- A Telegram API timeout is an unknown delivery outcome, not permission to blindly repeat a non-idempotent send.

## Verification status

The Pilot PHP syntax, red-packet unit tests and Pilot Docker build have passed in earlier CI runs. The first Laravel CI attempts exposed test-runner and PHP namespace issues; these have been corrected in subsequent commits, but the latest Laravel workflow still needs to finish successfully before the bridge is considered verified. The Vue admin scaffold has been committed; its first typecheck/build workflow is pending. No successful live Compose deployment, MySQL integration/concurrency run, real Telegram webhook acceptance test or production cutover is claimed.
