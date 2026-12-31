# MySQL multi-process concurrency acceptance

## Run

From backend/laravel after migrations and Composer dependencies are installed:

```sh
php tests/Concurrency/mysql_concurrency.php
```

The script requires MySQL, PHP pcntl and stream_socket_pair. It refuses to run on SQLite. It creates uniquely named test tenants and records in the configured test database; use a disposable integration database, never a production database.

## Scenarios

1. Final packet claim: two independent PHP processes claim a one-part packet. Acceptance requires one successful claim, one claim row, packet status completed and the owner's frozen balance returned to zero.
2. Automatic schedule budget: two independent scheduler workers compete for the same due schedule and exact remaining total budget. Acceptance requires one packet, one completed run, one Outbox send row and total_spent equal to the budget, never above it.
3. Stripe callback replay: two independent processes submit different Stripe event IDs referencing the same paid payment order. Acceptance requires both events to be processed while the payment order receives exactly one service-wallet credit and one top-up ledger row.

Each child process opens its own PDO/MySQL connection after the fork barrier. The parent closes its PDO connection before forking and reconnects for post-race assertions; sharing an inherited PDO socket across fork is intentionally avoided.

## Limits

This is a deterministic two-worker contention/duplication acceptance test, not a throughput benchmark or a proof against every possible interleaving. It does not exercise real Telegram API delivery, Stripe's live network, multiple database regions, failover, long-duration load, or production infrastructure. Run larger load tests and live provider acceptance before public launch.