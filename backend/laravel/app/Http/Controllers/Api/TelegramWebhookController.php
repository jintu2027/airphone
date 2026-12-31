<?php

namespace App\Http\Controllers\Api;

use Airphone\RedPacketService;
use Airphone\TelegramBot;
use App\Services\TenantServiceCreditService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PDO;
use Throwable;

final class TelegramWebhookController extends Controller
{
    public function __invoke(Request $request, string $pathSecret, RedPacketService $redPackets): JsonResponse
    {
        $payload = $request->json()->all();
        if (!is_array($payload) || !isset($payload['update_id'])) {
            return response()->json(['message' => 'Invalid Telegram update.'], 400);
        }

        $pdo = DB::connection()->getPdo();
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

        try {
            $bot = TelegramBot::authenticateWebhook(
                $pdo,
                $pathSecret,
                (string) $request->header('X-Telegram-Bot-Api-Secret-Token', '')
            );
        } catch (Throwable) {
            return response()->json(['message' => 'Webhook authentication failed.'], 403);
        }

        try {
            (new TelegramBot($pdo, $bot, $redPackets, (int) config('telegram.commands_per_minute', 10), (string) ($bot['tenant_status'] ?? 'active')))->handle($payload);

            // Usage accounting is deliberately best-effort: a billing outage or
            // insufficient service balance must never block packet claims/refunds.
            try {
                $updateType = isset($payload['callback_query']) ? 'callback_query'
                    : (isset($payload['chat_member']) ? 'chat_member'
                        : (isset($payload['my_chat_member']) ? 'my_chat_member' : 'message'));
                app(TenantServiceCreditService::class)->recordUsage(
                    (int) $bot['tenant_id'],
                    'telegram_update',
                    '1',
                    'telegram-update:'.$bot['id'].':'.$payload['update_id'],
                    'telegram_update',
                    (string) $payload['update_id'],
                    ['bot_id' => (int) $bot['id'], 'update_type' => $updateType],
                );
            } catch (Throwable $billingException) {
                report($billingException);
            }
        } catch (Throwable $exception) {
            report($exception);

            // Telegram retries transient failures; update handling is idempotent.
            return response()->json(['message' => 'Update processing failed.'], 500);
        }

        return response()->json(['ok' => true]);
    }
}
