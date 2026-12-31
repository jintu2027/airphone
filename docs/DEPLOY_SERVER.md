# Production deployment guide (Ubuntu 24.04 + Docker Compose)

> **Current release boundary:** Caddy serves the Vue admin console and routes `/api/admin/*` to Laravel 12 on the same origin when the `laravel` Compose profile is running. The Pilot PHP/PDO API remains the default service for other `/api/*` endpoints. Admin endpoints require HttpOnly-cookie authentication and mandatory MFA enrollment. The routing implementation still requires staging browser acceptance, production monitoring and live third-party acceptance. Do not use the platform to custody real funds.

## 1. Prepare the server

Use Ubuntu 24.04 LTS, at least 2 vCPU, 4 GB RAM and 40 GB SSD for a small pilot. Point DNS to the server. Allow inbound TCP 80/443 and restrict SSH to trusted IPs. Install Docker Engine and the Compose plugin from Docker's official Ubuntu repository.

## 2. Get the code and configure secrets

```bash
git clone --depth 1 --branch bootstrap/minimal https://github.com/jintu2027/airphone.git
cd airphone
cp .env.example .env
```

Set `DOMAIN`, database passwords, and an independent `APP_ENCRYPTION_KEY`. Use different random values for the application encryption key, database user password and MySQL root password. Generate separate secrets:

```bash
openssl rand -hex 32
```

Keep `.env` private (`chmod 600 .env`). Never commit Bot tokens, database passwords, application keys or payment credentials. Before starting services, run the deployment preflight checks:

```bash
chmod 600 .env
bash deploy/preflight.sh
# Also validate the Laravel preview profile if it will be enabled:
bash deploy/preflight.sh --with-laravel
```

The preflight rejects placeholder/weak secrets, reused DB passwords, unsafe `.env` permissions, incomplete Stripe key pairs and missing Laravel keys when `--with-laravel` is selected. It runs `docker compose config --quiet` only; it does not start containers, migrate the database or contact Telegram/Stripe.

## 3. Start the Pilot stack

```bash
docker compose config
docker compose up -d --build
docker compose ps
docker compose logs -f --tail=100 api caddy mysql
```

On first boot MySQL initializes from `backend/database/schema.sql`. The SQL init script runs only when the MySQL data volume is empty. For an existing Pilot installation, take and verify a backup, then apply all outstanding Laravel migrations (currently `000001`–`000014`) with `php artisan migrate --force` after starting the Laravel preview service. The migrations detect and reuse existing Pilot tables where applicable. Do not rerun migrations manually and never run `docker compose down -v` on a server with data.

Caddy obtains and renews HTTPS certificates automatically. DNS must resolve to the server and ports 80/443 must be reachable. The edge proxy rejects request bodies larger than 2 MiB and HTTP request headers larger than 16 KiB, and adds HSTS, nosniff, referrer, frame and permissions-policy headers. These are payload/header bounds, not a per-IP rate limiter or connection-flood defense; upstream firewall/provider protections and application-level throttling remain necessary.

## 4. Provision a Telegram Bot

Create a bot with BotFather. Run the provisioning command inside the API container:

```bash
docker compose exec -e BOT_TOKEN='YOUR_BOT_TOKEN' -e TENANT_NAME='Pilot tenant' -e WEBHOOK_BASE_URL='https://bot.example.com' api php /var/www/html/bin/provision_bot.php
```

The command validates the token with Telegram, encrypts it in MySQL, creates a random webhook URL path and secret header, then calls setWebhook with message, callback_query, chat_member and my_chat_member subscriptions. Keep the printed webhook URL private.


### Update existing Bot Webhooks

Existing Bots must be synchronized once to receive Telegram membership lifecycle updates. In the Bot management page, choose 更新 Webhook and re-enter the current BotFather token. The API verifies getMe, rotates the Webhook header secret, registers chat_member / my_chat_member updates and reactivates the Bot only after Telegram confirms setWebhook. If the Telegram result is ambiguous, the Bot remains disabled; verify the webhook state and retry the operation. Never paste Bot Tokens into support chats or logs.

## 5. Pilot U allocation and Telegram verification

There is no public deposit/payment flow. For controlled testing only, an operator may allocate internal U through the ledger-writing CLI:

```bash
docker compose exec api php /var/www/html/bin/credit_wallet.php TENANT_ID CHAT_ID TELEGRAM_USER_ID 100.0000 "pilot test allocation"
```

This is not a payment or cash deposit. Add the Bot to the target group, promote it to administrator, and grant it permission to read commands and send messages. A group owner or administrator runs `/bind`; then test `/balance` and `/redpacket 10 5`. Users claim through the inline button. The sender cannot claim their own packet, and each Telegram user can claim once per packet. The sender can cancel an active packet using `/cancelpacket PACKET_ID`.

## 6. Laravel 12 admin/API and webhook services

The Laravel app shares the existing Pilot MySQL database. Caddy routes Telegram and Stripe webhooks plus the authenticated admin API to Laravel. The frontend static Nginx service is served by Caddy on `/`; `/api/admin/*` and `/api/health` are forwarded to Laravel on the same origin. The Laravel service remains optional under the `laravel` Compose profile; start that profile and complete migrations before operators use the admin console. Before starting it, create a dedicated Laravel key; do not reuse `APP_ENCRYPTION_KEY`:

```bash
php -r 'echo "base64:".base64_encode(random_bytes(32)).PHP_EOL;'
```

Set the output as `LARAVEL_APP_KEY` in the root `.env`. Then build and start the preview:

```bash
docker compose --profile laravel build laravel-api
docker compose --profile laravel up -d laravel-api laravel-scheduler
docker compose logs -f laravel-api
```

The Laravel service exposes `/up` and `/api/health`; Caddy routes `/api/telegram/webhook/*`, `/api/payments/stripe/webhook`, `/api/admin/*` and `/api/health` to Laravel. Other `/api/*` requests go to the Pilot API, while browser paths go to the Vue SPA with history fallback. Its Bot provisioning API is deliberately disabled by default (`TELEGRAM_WEBHOOKS_ENABLED=false`) so it cannot register webhook URLs until the Laravel route is ready. Enable the flag only after starting the Laravel profile, applying migrations, verifying the health endpoint and confirming Caddy can reach `laravel-api`; then restart Laravel. Admin routes remain protected by HttpOnly-cookie authentication, Origin checks and mandatory MFA enrollment. Do not treat successful routing as staging or production acceptance.

### Apply the administrator/RBAC migrations

Take and verify a MySQL backup first. Confirm the Pilot `tenants` table exists, then run:

```bash
docker compose --profile laravel exec laravel-api php artisan migrate --force
```

The migrations add `admin_users`, RBAC roles/permissions, Sanctum personal access tokens, MFA challenges, Telegram groups, wallets, red packets, claims, ledger entries, Telegram update state, Outbox, observed/verified Telegram group member state and Bot presence, SaaS service wallets/ledger, plans/rates, subscriptions, usage events, payment order records and consent/budget/schedule tables for automatic red packets, and guarded/audited Telegram Outbox manual-resend records. Bot updates populate that directory from messages, inline buttons and chat_member events. Verified join/leave/admin status requires the Bot to be an administrator and its Webhook to subscribe to chat_member updates. Existing Bots must be synchronized once through the Bot page. The system does not backfill a complete historical Telegram roster. If Telegram removes the Bot, the group is automatically disabled; re-add the Bot before re-enabling the group. Existing Pilot tables are detected and reused; the migration reuses the existing `tenants` and `telegram_bots` tables without recreating them. It does not migrate existing records or alter legacy columns. Do not run `migrate:fresh` against the shared Pilot database.

### Create the first platform administrator

There is no public admin registration endpoint. Create the initial super administrator from the server:

```bash
docker compose --profile laravel exec laravel-api php artisan admin:create admin@example.com --name="Platform Admin" --super-admin
```

The command prompts for a password and confirmation; use at least 14 characters. A tenant administrator can be created by adding `--tenant=TENANT_ID` and omitting `--super-admin`. The command assigns the default tenant-admin role. Protect shell access and audit who can run this command.

Admin login issues an 8-hour Sanctum personal access token but never returns it in JSON or stores it in browser storage. Mandatory MFA enrollment is enabled by default (`ADMIN_MFA_REQUIRED=true`): accounts without MFA can only access profile/logout and MFA setup/confirmation routes until TOTP is verified. The token is encrypted with `LARAVEL_APP_KEY` and sent only in an HttpOnly cookie (`airphone_admin_auth`, path `/api/admin`, SameSite=Lax, Secure in production). The Vue client sends cookies with credentials; unsafe admin requests are checked against `APP_URL` and optional exact `ADMIN_ALLOWED_ORIGINS`. Keep the admin frontend and API same-origin where possible. If a separate frontend origin is required, configure credentialed CORS at the reverse proxy/application and add its exact origin to `ADMIN_ALLOWED_ORIGINS`. Bearer-token authentication is disabled by default outside tests; only enable `ADMIN_ALLOW_BEARER_TOKENS=true` for a deliberately trusted internal integration. MFA setup is available through the authenticated `/api/admin/auth/mfa/setup` and `/confirm` endpoints and the Vue account-security page. MFA secrets are encrypted with Laravel `APP_KEY`; recovery codes are displayed once and stored as hashes inside encrypted model data. Back up `LARAVEL_APP_KEY` securely. Losing it makes encrypted MFA secrets unreadable.

The SaaS billing console exposes service balance, usage and ledger read views. Platform super administrators can create plans, configure per-meter rates and assign plans to tenants. Telegram Update events are metered after successful webhook processing; the billing call is best-effort and cannot block packet processing. Unpriced events are recorded without a debit; insufficient-balance events can be retried after a verified credit. Stripe Checkout is the first top-up provider. Configure `STRIPE_SECRET_KEY`, `STRIPE_WEBHOOK_SECRET`, `STRIPE_SUCCESS_URL` and `STRIPE_CANCEL_URL` in the root server `.env` before using top-ups. In the Stripe Dashboard, register `https://YOUR_DOMAIN/api/payments/stripe/webhook` and subscribe to `checkout.session.completed`, `checkout.session.expired`, `checkout.session.async_payment_succeeded` and `checkout.session.async_payment_failed`. Copy the endpoint signing secret into `STRIPE_WEBHOOK_SECRET`. The Laravel container receives these values through Compose. Checkout creation uses an idempotency key; only a valid signed Stripe event with matching order ID, currency and amount credits the SaaS service ledger. Start with Stripe test keys and complete test-mode webhook acceptance before switching to live keys. Do not manually edit service balances in SQL; use the ledger-backed service and complete Stripe test-mode webhook acceptance before live payment use.\n\n
### Consent-based automatic red packets

The automatic packet tables are migration 000009; verified member status and Bot presence fields are migration 000010. The scheduler service is included in the Laravel profile; verify it is running:

- docker compose --profile laravel ps laravel-scheduler
- docker compose --profile laravel logs -f laravel-scheduler
- docker compose --profile laravel exec laravel-api php artisan schedule:list

After the Bot is bound to a group and the Telegram user has an internal U wallet, the user—not a tenant administrator—must send these commands in that group:

- /autoauthorize 2 4 6 America/Los_Angeles
- /autostart 2 2 60 24
- /autostop
- /autoresume SCHEDULE_ID

The example authorizes a single-packet cap of 2 U, daily budget of 4 U and lifetime budget of 6 U, then schedules 2 U / 2 shares every 60 minutes for up to 24 hours. The user's U is frozen only when each scheduled packet is actually created; the schedule pauses if the available wallet balance is insufficient. /autostop revokes that user's authorization and cancels their pending schedules. Only the original Telegram user can resume their paused schedule. SQLite and MySQL 8.4 feature suites cover the budget and authorization flows. CI also runs independent MySQL processes against simultaneous schedule workers and verifies a single budget debit, packet and Outbox row. Live Telegram group acceptance and a longer-duration load test are still required before production.


### Read-only ledger reconciliation

Run the full read-only reconciliation from the Laravel container:

- docker compose --profile laravel exec laravel-api php artisan ledger:reconcile
- docker compose --profile laravel exec laravel-api php artisan ledger:reconcile --limit=5000

The limit is a batch size; the service scans all records in bounded batches. A platform super administrator can also use the 账务对账 page or GET /api/admin/operations/reconciliation?limit=5000. The report checks group U and SaaS wallet balances against their ledgers, packet claims/refunds/freeze totals, usage debits, payment credits and operational queues. It does not automatically repair balances or resend unknown Telegram messages. See docs/RECONCILIATION.md before investigating a discrepancy.

The Vue admin app can be built locally:

```bash
cd frontend
cp .env.example .env
npm install
npm run build
```

The build output is `frontend/dist`. Docker Compose builds the Vue console as a static Nginx image; Caddy serves the SPA on `/`, routes `/api/admin/*` and `/api/health` to Laravel, routes `/api/*` to the Pilot API, and keeps Telegram/Stripe webhooks on Laravel. The SPA uses same-origin `/api` requests and HttpOnly cookie authentication; the bearer token is not exposed to JavaScript. Admin routes require the Laravel profile to be running and mandatory MFA enrollment to be completed. Caddy applies a restrictive same-origin CSP suitable for the bundled Vue app. Keep the frontend and Laravel API on the same origin; do not publish the container ports directly. Complete staging browser acceptance, cookie/CSRF/Origin checks, CSP review and live third-party acceptance before production launch.

## 7. Packet expiry and Outbox operations

Packets expire after 24 hours. The Pilot expiry worker refunds unclaimed frozen U through the ledger. Run it every minute:

```cron
* * * * * cd /opt/airphone && docker compose exec -T api php /var/www/html/bin/expire_packets.php >> /var/log/airphone-expiry.log 2>&1
```

Webhook replies are persisted in `telegram_outbox` and delivered by the Compose `outbox-worker`. Inspect `docker compose logs -f outbox-worker` and the outbox table when delivery is delayed. Definite Telegram rejection becomes `failed`; ambiguous timeout/network outcomes become `unknown` and are not automatically retried. Reconcile unknown sends before any manual resend.

## 8. Backups and operations

Run a local compressed MySQL backup:

```bash
bash deploy/backup-mysql.sh
```

Schedule it daily:

```cron
15 2 * * * cd /opt/airphone && /bin/bash deploy/backup-mysql.sh >> /var/log/airphone-backup.log 2>&1
```

The script writes the dump to a temporary file and publishes the final `.sql.gz` archive only after the dump command succeeds, the file is non-empty and `gzip -t` verifies the archive. The filename includes a process suffix to avoid same-second collisions.

For encrypted off-site upload, install `age` and `rclone`, configure an rclone remote with least-privilege write access, and run from the repository root:

```bash
AGE_RECIPIENT='age1YOUR_PUBLIC_RECIPIENT_KEY' \
RCLONE_REMOTE='s3:your-private-bucket/airphone' \
bash deploy/backup-offsite.sh
```

The helper creates and validates the local MySQL archive, encrypts it with the age public recipient key, uploads only the encrypted archive and SHA-256 sidecar, then downloads the remote archive stream to verify its checksum. Keep the matching age private identity offline and separate from the application host. The helper does not delete remote objects or configure retention; enforce versioning, lifecycle/retention, access logging and object-lock policy at the storage provider.

To restore an encrypted off-site archive, stop every application writer and use the dedicated guarded helper. Keep the age private identity outside the application host where possible:

```bash
AGE_IDENTITY=/secure/airphone-backup.agekey \
RCLONE_REMOTE_ARCHIVE='s3:your-private-bucket/airphone/airphone-mysql-YYYYMMDDTHHMMSSZ-PID.sql.gz.age' \
RESTORE_CONFIRM=YES RESTORE_WRITES_QUIESCED=YES \
bash deploy/restore-offsite.sh
```

The helper downloads the encrypted archive and checksum sidecar, verifies SHA-256, decrypts into a mode-0700 temporary directory, validates gzip integrity, creates a pre-restore safety backup and then calls the guarded MySQL importer. It removes its temporary plaintext on exit. Keep writers stopped until schema/version checks and read-only ledger reconciliation pass.

CI uses mocked age/rclone commands to test encryption/upload, remote checksum verification, decryption and restore guards; it does not prove access to your actual cloud account. Provider retention, staging restore and point-in-time recovery still require operational acceptance.
- A guarded restore helper is available at `deploy/restore-mysql.sh`. First stop every application writer (Pilot API, Outbox worker, Laravel API and scheduler), verify the selected backup and ensure a maintenance window. Then run:
  ```bash
  RESTORE_CONFIRM=YES RESTORE_WRITES_QUIESCED=YES bash deploy/restore-mysql.sh backups/airphone-mysql-YYYYMMDDTHHMMSSZ-PID.sql.gz
  ```
  The helper checks gzip integrity and creates a pre-restore safety backup before importing. It does not start application services or run migrations automatically. Keep writers stopped until schema/version checks and read-only ledger reconciliation pass. The restore procedure has not yet been exercised against a production server; complete a staging restore drill before relying on it.

- Back up MySQL daily and test restores.
- Protect `.env`, `APP_ENCRYPTION_KEY` and `LARAVEL_APP_KEY` separately.
- Do not expose MySQL or Redis ports publicly.
- Monitor Caddy, API, MySQL and worker logs.
- Complete MySQL row-lock concurrency tests, ledger reconciliation, security review, secrets rotation, offsite backups, disaster recovery and live Telegram acceptance before production.

### Application rollback and database compatibility

For every release, record the exact Git commit SHA, the database migration version before/after deployment, and a verified pre-deploy backup. Keep the previous known-good commit available.

If a release has an application-only regression and the current schema remains backward-compatible with the previous code, roll back the application containers to the recorded commit:

```bash
git fetch origin
git checkout KNOWN_GOOD_COMMIT_SHA
docker compose build api outbox-worker
docker compose up -d --no-deps api outbox-worker
```

If the Laravel profile is in use, rebuild and restart its services too:

```bash
docker compose --profile laravel build laravel-api laravel-scheduler
docker compose --profile laravel up -d --no-deps laravel-api laravel-scheduler
docker compose ps
```

This is an application rollback only. Do not assume a previous application version is compatible with a newer database schema. Laravel migrations are not automatically reversed; never run `migrate:rollback` or `migrate:fresh` as an emergency shortcut. If the schema/data must also be rolled back, quiesce all writers and restore the matching pre-deploy database backup using the guarded restore procedure above. Verify application health, migration state, audit-chain integrity and read-only ledger reconciliation before reopening traffic. This rollback procedure still requires a staging rehearsal with the exact release pair before production use.

## Current limitations

This remains a development/Pilot system, not the complete multi-tenant SaaS product. Outstanding work includes production rollout verification of mandatory MFA and RBAC, full historical Telegram member-roster backfill, live Stripe test-mode acceptance and a separately approved refund/dispute workflow, live Telegram group acceptance, live Outbox delivery reconciliation in production, immutable/offsite-anchored audit retention, encrypted offsite backup restore/PITR, security review and a tested deployment/rollback plan.

U is an internal group ledger unit only. It is not USDT, redeemable or withdrawable. Do not use this system to custody or transfer real funds.