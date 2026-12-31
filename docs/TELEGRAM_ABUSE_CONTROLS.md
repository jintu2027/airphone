# Telegram webhook and command abuse controls

## Webhook authentication

Every Bot has a random 48-character webhook path secret and a separate Telegram webhook header secret. The handler looks up only active Bots and compares the SHA-256 hash of the supplied header secret with the stored hash using a constant-time comparison. Bot tokens are stored encrypted and are never returned by the management API.

Keep `TELEGRAM_WEBHOOKS_ENABLED=false` until the Laravel webhook route is deployed and verified. Use HTTPS and do not log request headers or Bot tokens.

## Per-user command limit

The Laravel webhook handler passes `TELEGRAM_COMMANDS_PER_MINUTE` to the Telegram domain service. The default is 10 command messages per minute, scoped by Bot + chat + Telegram user. The setting is clamped to a minimum of one command per minute.

The persistent `telegram_command_rate_limits` table uses a single atomic MySQL upsert (and a SQLite equivalent for tests), so concurrent webhook workers share the same counter. Rate-limited updates are still acknowledged and marked processed; their command side effects are skipped. This avoids Telegram retry storms and prevents the same update from being repeatedly retried.

Only slash-prefixed message commands are counted. Inline callback claims are intentionally excluded: a command-abuse limit must not change the chance of a member claiming a packet or interfere with final-packet concurrency controls. Callback-query abuse still requires separate monitoring and product-level safeguards.

## Operations

Set the environment variable in the server `.env` and recreate the Laravel container when changing it:

```dotenv
TELEGRAM_COMMANDS_PER_MINUTE=10
```

The default is suitable as an initial pilot setting, not a universal production threshold. Monitor webhook volume, command rate-limit row growth and Telegram API errors. Add retention cleanup for old rate-limit rows before operating at large scale; the current table keeps one row per Bot/chat/user that has sent a command.

## Remaining protections

This control is not a substitute for:
- edge-level request size limits and connection limits;
- callback-query flood monitoring and anti-abuse policy;
- tenant-level Bot quotas and suspension controls;
- queue depth alarms, worker saturation alerts and database capacity planning;
- production load testing with realistic Telegram update bursts.
