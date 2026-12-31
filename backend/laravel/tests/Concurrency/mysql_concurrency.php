<?php

declare(strict_types=1);

use Airphone\AutoRedPacketService;
use Airphone\RedPacketService;
use App\Services\StripePaymentService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (DB::connection()->getDriverName() !== 'mysql') {
    fwrite(STDERR, "This acceptance script requires MySQL.\n");
    exit(2);
}
if (!function_exists('pcntl_fork') || !function_exists('stream_socket_pair')) {
    fwrite(STDERR, "pcntl and stream_socket_pair are required.\n");
    exit(2);
}

function freshPdo(): PDO
{
    DB::purge();
    $pdo = DB::connection()->getPdo();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    return $pdo;
}

/** @return array<int, array{ok:bool,result:mixed,error:?string}> */
function race(array $tasks): array
{
    $children = [];
    foreach ($tasks as $task) {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($pair === false) {
            throw new RuntimeException('Unable to create process barrier pipe.');
        }
        $pid = pcntl_fork();
        if ($pid === -1) {
            throw new RuntimeException('Unable to fork concurrency worker.');
        }
        if ($pid === 0) {
            fclose($pair[0]);
            fread($pair[1], 1);
            try {
                $result = $task();
                fwrite($pair[1], json_encode(['ok' => true, 'result' => $result], JSON_THROW_ON_ERROR));
                fclose($pair[1]);
                exit(0);
            } catch (Throwable $exception) {
                fwrite($pair[1], json_encode(['ok' => false, 'result' => null, 'error' => $exception->getMessage()], JSON_THROW_ON_ERROR));
                fclose($pair[1]);
                exit(1);
            }
        }
        fclose($pair[1]);
        $children[] = ['pid' => $pid, 'pipe' => $pair[0]];
    }

    // Release all children only after every process has reached the barrier.
    foreach ($children as $child) {
        fwrite($child['pipe'], '1');
        fflush($child['pipe']);
    }

    $results = [];
    foreach ($children as $child) {
        $payload = stream_get_contents($child['pipe']);
        fclose($child['pipe']);
        pcntl_waitpid($child['pid'], $status);
        $decoded = json_decode($payload ?: '', true);
        if (!is_array($decoded)) {
            $decoded = ['ok' => false, 'result' => null, 'error' => 'Worker returned no valid result.'];
        }
        $decoded['exit_code'] = pcntl_wifexited($status) ? pcntl_wexitstatus($status) : 255;
        $results[] = $decoded;
    }
    return $results;
}

function assertTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function createGroupScenario(string $suffix, string $available): array
{
    $tenantId = DB::table('tenants')->insertGetId([
        'name' => 'Concurrency '.$suffix,
        'status' => 'active',
        'created_at' => now(),
    ]);
    $botId = DB::table('telegram_bots')->insertGetId([
        'tenant_id' => $tenantId,
        'bot_username' => 'concurrency_'.$suffix.'_bot',
        'bot_token_encrypted' => 'encrypted-test-placeholder',
        'webhook_path_secret' => bin2hex(random_bytes(24)),
        'webhook_secret_hash' => hash('sha256', random_bytes(32)),
        'status' => 'active',
        'created_at' => now(),
    ]);
    $chatId = '-100'.(string) (8000000000 + $tenantId);
    $ownerId = (string) (9000000000 + $tenantId);
    DB::table('telegram_groups')->insert([
        'tenant_id' => $tenantId,
        'bot_id' => $botId,
        'chat_id' => $chatId,
        'title' => 'Concurrency '.$suffix,
        'status' => 'active',
        'bound_by_telegram_user_id' => $ownerId,
        'bound_at' => now(),
    ]);
    $ownerWalletId = DB::table('user_wallets')->insertGetId([
        'tenant_id' => $tenantId,
        'chat_id' => $chatId,
        'telegram_user_id' => $ownerId,
        'available' => $available,
        'frozen' => '0.0000',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    return [$tenantId, $botId, $chatId, $ownerId, $ownerWalletId];
}

$checks = [];

// 1) Two independent PHP processes race to claim the only remaining packet.
[$tenantId, $botId, $chatId, $ownerId, $ownerWalletId] = createGroupScenario('claim', '1.0000');
$pdo = freshPdo();
$redPackets = new RedPacketService($pdo);
$packetId = $redPackets->create($tenantId, $chatId, $ownerId, '1.0000', 1, 'concurrency-claim-'.$tenantId);
$claimerIds = [(string) (9100000000 + $tenantId), (string) (9200000000 + $tenantId)];
foreach ($claimerIds as $claimerId) {
    DB::table('user_wallets')->insert([
        'tenant_id' => $tenantId,
        'chat_id' => $chatId,
        'telegram_user_id' => $claimerId,
        'available' => '0.0000',
        'frozen' => '0.0000',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}
// Never fork with a live PDO socket: children must establish independent MySQL connections.
unset($redPackets, $pdo);
DB::purge();
$claimResults = race(array_map(
    static fn (string $claimerId): Closure => static function () use ($tenantId, $packetId, $chatId, $claimerId): string {
        $service = new RedPacketService(freshPdo());
        return $service->claim($tenantId, $packetId, $chatId, $claimerId);
    },
    $claimerIds,
));
$successfulClaims = count(array_filter($claimResults, static fn (array $result): bool => $result['ok']));
assertTrue($successfulClaims === 1, 'Exactly one concurrent claimant must win the final packet.');
assertTrue(DB::table('red_packet_claims')->where('red_packet_id', $packetId)->count() === 1, 'Final packet must have exactly one claim row.');
assertTrue(DB::table('red_packets')->where('id', $packetId)->value('status') === 'completed', 'Final packet must be completed.');
assertTrue(bccomp((string) DB::table('user_wallets')->where('id', $ownerWalletId)->value('frozen'), '0.0000', 4) === 0, 'Owner frozen balance must be zero after final claim.');
$checks[] = 'two-process final-claim race: one winner, one claim row, completed packet, zero owner frozen balance';

// 2) Two scheduler workers race for the same authorization budget and due schedule.
[$tenantId, $botId, $chatId, $ownerId] = createGroupScenario('budget', '10.0000');
$pdo = freshPdo();
$redPackets = new RedPacketService($pdo);
$auto = new AutoRedPacketService($pdo, $redPackets);
$auto->authorize($tenantId, $chatId, $ownerId, '5.0000', '5.0000', '5.0000', 'UTC');
$scheduleId = $auto->schedule($tenantId, $chatId, $ownerId, '5.0000', 1, 5, 1);
DB::table('auto_red_packet_schedules')->where('id', $scheduleId)->update(['next_run_at' => now()->subMinute()]);
// Close the parent connection before forking; each worker reconnects independently.
unset($auto, $redPackets, $pdo);
DB::purge();
$budgetResults = race([
    static function () use ($tenantId): int {
        $pdo = freshPdo();
        return (new AutoRedPacketService($pdo, new RedPacketService($pdo)))->runDue(10);
    },
    static function () use ($tenantId): int {
        $pdo = freshPdo();
        return (new AutoRedPacketService($pdo, new RedPacketService($pdo)))->runDue(10);
    },
]);
assertTrue(DB::table('red_packets')->where('tenant_id', $tenantId)->count() === 1, 'Concurrent scheduler workers must create one packet only.');
assertTrue(DB::table('auto_red_packet_runs')->where('schedule_id', $scheduleId)->where('status', 'completed')->count() === 1, 'Concurrent scheduler workers must complete one run only.');
assertTrue(bccomp((string) DB::table('auto_red_packet_authorizations')->where('tenant_id', $tenantId)->value('total_spent'), '5.0000', 4) === 0, 'Concurrent scheduler workers must not exceed the total budget.');
assertTrue(DB::table('telegram_outbox')->where('idempotency_key', 'like', 'auto-run:%:message')->where('bot_id', $botId)->count() === 1, 'Scheduler race must enqueue one Telegram message.');
$checks[] = 'two-process scheduler budget race: one packet/run/outbox row, total budget charged exactly once';

// 3) Two distinct Stripe event IDs race against the same paid order.
$tenantId = DB::table('tenants')->insertGetId([
    'name' => 'Concurrency Stripe',
    'status' => 'active',
    'created_at' => now(),
]);
$walletId = DB::table('tenant_service_wallets')->insertGetId([
    'tenant_id' => $tenantId,
    'currency' => 'USD',
    'balance' => '0.0000',
    'status' => 'active',
    'created_at' => now(),
    'updated_at' => now(),
]);
$orderNumber = 'CONC-'.strtoupper(bin2hex(random_bytes(5)));
$orderId = DB::table('payment_orders')->insertGetId([
    'tenant_id' => $tenantId,
    'order_number' => $orderNumber,
    'amount' => '5.0000',
    'currency' => 'USD',
    'provider' => 'stripe',
    'provider_reference' => 'cs_test_concurrency',
    'status' => 'pending',
    'idempotency_key' => 'concurrency-stripe-'.$tenantId,
    'created_at' => now(),
    'updated_at' => now(),
]);
$makePayload = static function (string $eventId) use ($orderId, $tenantId, $orderNumber): string {
    return json_encode([
        'id' => $eventId,
        'type' => 'checkout.session.completed',
        'data' => ['object' => [
            'id' => 'cs_test_concurrency',
            'mode' => 'payment',
            'payment_status' => 'paid',
            'amount_total' => 500,
            'currency' => 'usd',
            'client_reference_id' => $orderNumber,
            'metadata' => [
                'payment_order_id' => (string) $orderId,
                'tenant_id' => (string) $tenantId,
                'order_number' => $orderNumber,
            ],
        ]],
    ], JSON_THROW_ON_ERROR);
};
$payloads = [$makePayload('evt_concurrency_a_'.$tenantId), $makePayload('evt_concurrency_b_'.$tenantId)];
// Keep no inherited PDO connection open across the fork boundary.
DB::purge();
$stripeResults = race(array_map(
    static fn (string $payload): Closure => static function () use ($payload): string {
        freshPdo();
        app(StripePaymentService::class)->processWebhook($payload);
        return 'processed';
    },
    $payloads,
));
assertTrue(count(array_filter($stripeResults, static fn (array $result): bool => $result['ok'])) === 2, 'Both distinct Stripe events should process successfully.');
assertTrue(DB::table('payment_orders')->where('id', $orderId)->value('status') === 'paid', 'Stripe payment order must be paid.');
assertTrue(bccomp((string) DB::table('tenant_service_wallets')->where('id', $walletId)->value('balance'), '5.0000', 4) === 0, 'Concurrent Stripe callbacks must credit the wallet exactly once.');
assertTrue(DB::table('tenant_service_ledger_entries')->where('tenant_id', $tenantId)->where('entry_type', 'topup')->count() === 1, 'Concurrent Stripe callbacks must create exactly one top-up ledger row.');
assertTrue(DB::table('payment_webhook_events')->where('provider', 'stripe')->whereIn('provider_event_id', ['evt_concurrency_a_'.$tenantId, 'evt_concurrency_b_'.$tenantId])->where('status', 'processed')->count() === 2, 'Both Stripe event IDs must be recorded as processed.');
$checks[] = 'two-process Stripe replay race: two distinct events processed, one order credit and one top-up ledger row';

echo "MySQL multi-process concurrency acceptance passed:\n";
foreach ($checks as $check) {
    echo " - ".$check."\n";
}
