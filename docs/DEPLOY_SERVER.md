# Production deployment (Ubuntu 24.04 + Docker Compose)

## 1. Prepare the server

Use a fresh Ubuntu 24.04 LTS server with at least 2 vCPU, 4 GB RAM and 40 GB SSD for a small pilot. Point a DNS A record (and AAAA if used) for your bot API domain to the server IP. Allow inbound TCP 80/443; restrict SSH to trusted IPs. Install Docker Engine and the Compose plugin from Docker's official Ubuntu repository.

## 2. Get the code

```bash
git clone --depth 1 --branch bootstrap/minimal https://github.com/jintu2027/airphone.git
cd airphone
cp .env.example .env
```

Edit `.env`. Set DOMAIN to the DNS name and generate three different strong secrets. For example:

```bash
openssl rand -hex 32
```

Use separate random values for DB_PASSWORD, DB_ROOT_PASSWORD and APP_ENCRYPTION_KEY. Keep .env private and never commit it.

## 3. Start the stack

```bash
docker compose config
docker compose up -d --build
docker compose ps
docker compose logs -f --tail=100 api caddy mysql
```

On first boot MySQL creates the schema from backend/database/schema.sql. The SQL init script runs only when the MySQL data volume is empty. For an existing deployment, apply migrations in order. If upgrading from the earlier pilot, apply `002_telegram_groups.sql` if group binding is not present, then apply `003_webhook_idempotency.sql`, `004_packet_expiry.sql`, `005_next_round_candidate.sql` and `006_telegram_outbox.sql` once each with a database administrator before deploying this version. The 003 migration adds Telegram update processing states and a unique idempotency key for packet creation; 004 adds the default 24-hour expiry; 005 stores the minimum-claim next-round candidate; 006 creates the durable Telegram message outbox. Take and verify a database backup first; do not rerun ALTER migrations. Back up data before changing schema or recreating volumes. Never run `docker compose down -v` on a server with real data.

Caddy automatically obtains and renews HTTPS certificates. The DNS record must already resolve to the server and ports 80/443 must be reachable.

## 4. Provision a Telegram bot

Create a bot with BotFather, then run the provisioning command inside the API container. Replace the sample values; do not paste secrets into source control.

```bash
docker compose exec -e BOT_TOKEN='YOUR_BOT_TOKEN' -e TENANT_NAME='Pilot tenant' -e WEBHOOK_BASE_URL='https://bot.example.com' api php /var/www/html/bin/provision_bot.php
```

The command validates the token with Telegram, encrypts it in MySQL, generates a random webhook URL path and Telegram secret header, and calls setWebhook. Keep the printed webhook URL private.

## 5. Add pilot U balance

The initial version has no public deposit/payment flow or tenant admin console. For controlled testing only, an operator can credit an internal U balance using the CLI. This action writes a ledger entry; it is not a payment or cash deposit.

```bash
docker compose exec api php /var/www/html/bin/credit_wallet.php TENANT_ID CHAT_ID TELEGRAM_USER_ID 100.0000 "pilot test allocation"
```

Obtain numeric Telegram chat and user IDs from a bot update/logging workflow. Do not use this operator command as a public funding endpoint.

## 6. Verify

```bash
curl -fsS https://bot.example.com/health/live
curl -fsS https://bot.example.com/health/ready
docker compose logs --tail=100 api
```

Add the bot to your target group, promote it to administrator, and grant it permission to read commands and send messages. Telegram only guarantees getChatMember results for other users when the bot is an administrator. A group owner or administrator runs `/bind` in that group. Then use `/balance` and `/redpacket 10 5`. Users claim through the inline button. The sender cannot claim their own packet; each Telegram user can claim once per packet. A sender can cancel an active packet with `/cancelpacket PACKET_ID`; only the original sender can do so, and the unclaimed frozen balance is refunded through the ledger.

## 7. Laravel 12 migration preview\n\nThe Laravel 12 application is being introduced alongside the legacy PDO pilot. Build and start its isolated preview container with:\n\n```bash\ndocker compose --profile laravel build laravel-api\ndocker compose --profile laravel up -d laravel-api\ndocker compose logs -f laravel-api\n```\n\nThe preview exposes `/up` and `/api/health` on the internal Docker network only. It does not replace the existing public API yet. Generate a dedicated Laravel key (`cd backend/laravel && php artisan key:generate --show`) and set `LARAVEL_APP_KEY` in the root `.env` before using sessions, encryption or authenticated production features. Do not reuse `APP_ENCRYPTION_KEY`; the legacy Bot-token encryption key and Laravel application key have different purposes. The public Caddy upstream remains the pilot until domain services, auth and database migrations are ported and acceptance-tested.\n\n## 8. Packet expiry worker\n\nNew packets expire after 24 hours by default. The claim path checks the expiry timestamp, and the expiry worker refunds the unclaimed frozen U to the sender through the ledger. Run the worker every minute (it is safe to run more than one instance because rows are locked with `SKIP LOCKED`):\n\n```cron\n* * * * * cd /opt/airphone && docker compose exec -T api php /var/www/html/bin/expire_packets.php >> /var/log/airphone-expiry.log 2>&1\n```\n\nFor existing installations, run migrations `004_packet_expiry.sql`, `005_next_round_candidate.sql` and `006_telegram_outbox.sql` once; 004 gives existing packets a one-day expiry based on their creation time, 005 backfills candidate data for completed packets, and 006 enables queued message delivery.\n\n## 9. Telegram message outbox\n\nWebhook replies are persisted in `telegram_outbox` and sent by the Compose `outbox-worker` service. Check `docker compose logs -f outbox-worker` and inspect outbox rows in MySQL when delivery is delayed. A definite Telegram API rejection is marked `failed`; a timeout, network failure, or worker crash after claiming a row is marked `unknown` and is **not automatically retried**, because Telegram may already have accepted the message. Reconcile unknown sends before any manual resend to avoid duplicate group messages.\n\n## 10. Backups and operations

Run a local compressed MySQL backup:

\`\`\`bash
bash deploy/backup-mysql.sh
\`\`\`

Schedule it with cron, for example at 02:15 UTC daily:

\`\`\`cron
15 2 * * * cd /opt/airphone && /bin/bash deploy/backup-mysql.sh >> /var/log/airphone-backup.log 2>&1
\`\`\`

The script creates a local compressed dump only. Encrypt it and copy it to independent off-server storage; this repository does not yet automate offsite retention or point-in-time recovery.

- Back up MySQL daily and copy encrypted backups off-server; test restoration before production.
- Protect .env and APP_ENCRYPTION_KEY separately. Losing APP_ENCRYPTION_KEY makes stored bot tokens undecryptable.
- Monitor Caddy, API and MySQL logs. Configure host-level security updates and firewall.
- Do not expose MySQL or Redis ports publicly. The Compose stack intentionally keeps them on the private Docker network.
- Before production money-like use, complete automated concurrency tests, independent security review, reconciliation, expiry/refund flows, admin audit and a tested restore procedure.

## Current limitations — not production-complete

This is an initial deployable pilot slice, not the full requested multi-tenant SaaS product. It currently lacks tenant/admin web UI, member/group authorization workflow, payment/top-up integration, SaaS billing, automatic packets, packet expiry/refund, comprehensive audit/MFA, queue workers, rate limits, alerting, automated integration tests and production backup automation. The U ledger is internal accounting only; it is not USDT, not redeemable and not withdrawable. Do not use it to custody or transfer real funds.
