# Implementation status

Last updated: 2026-12-31

## Implemented in bootstrap/minimal

- [x] Repository bootstrap docs and ignore rules
- [x] PHP 8.3 Apache API container and JSON front controller
- [x] MySQL 8.4 schema for tenants, Telegram bots, per-chat U wallets, packets, claims, ledger entries and Telegram update deduplication
- [x] Telegram webhook path-secret and header-secret validation
- [x] Telegram group binding restricted to group owner/admin via /bind
- [x] Encrypted Telegram Bot token storage (sodium secretbox)
- [x] CLI bot provisioning with Telegram getMe/setWebhook
- [x] /start, /balance and /redpacket amount count commands
- [x] Inline-button claim callback
- [x] Transactional wallet freeze and claim settlement with row locks and idempotent ledger keys
- [x] Operator-only CLI U credit tool with ledger entry
- [x] Docker Compose, private MySQL/Redis network and Caddy automatic HTTPS
- [x] Ubuntu deployment guide
- [x] Compressed MySQL backup script (offsite encryption/retention still manual)
- [x] PHP syntax and container build CI workflow (workflow committed; execution result pending)

## Not implemented — required before calling this a complete SaaS

- [ ] Tenant/admin web console, authentication, RBAC and MFA
- [ ] Tenant resource isolation policies and admin audit trail
- [ ] Verified group/member binding and user identity lifecycle
- [ ] Payment provider integration, SaaS service-credit wallet, subscription and metered billing
- [ ] Automated red packets, budgets, reservations and scheduler
- [ ] Expiry, cancellation and refund workflows
- [ ] Smallest-claimant next-round selection and tie-breaking
- [ ] Telegram API outbox/retry/unknown-state recovery
- [ ] Webhook update processing state machine and replay recovery
- [ ] Rate limiting, abuse controls, monitoring and alerting
- [ ] Automated integration, concurrency, reconciliation and restore tests
- [ ] Backup automation, PITR and disaster recovery drill
- [ ] Production secrets rotation and independent security review

## Accounting invariants

- U is an internal group ledger unit only; it is not USDT, not redeemable and not withdrawable.
- Group U balances and SaaS service credits are separate ledgers and must never be transferred between one another.
- Amounts use DECIMAL(20,4); do not use floating-point arithmetic.
- Wallet mutations are transactional and ledgered.
- Never commit .env, Bot tokens, payment credentials or private keys.

## Verification status

Code was committed to GitHub, but no server deployment, live Telegram webhook test, MySQL concurrency test, Docker runtime test or production security audit has been performed in this session. Do not interpret a passing PHP lint/container build as full business acceptance.
