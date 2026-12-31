<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Illuminate\Database\QueryException;
use Throwable;

class TelegramBotController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = DB::table('telegram_bots')
            ->select(['id', 'tenant_id', 'bot_username', 'status', 'created_at'])
            ->orderByDesc('id');

        if (!$request->user()->is_super_admin) {
            $query->where('tenant_id', (int) $request->attributes->get('tenant_id'));
        } elseif ($request->filled('tenant_id')) {
            $query->where('tenant_id', (int) $request->input('tenant_id'));
        }

        return response()->json(['data' => $query->paginate(25)]);
    }

    public function store(Request $request): JsonResponse
    {
        if (!config('telegram.webhooks_enabled')) {
            return response()->json(['message' => 'Laravel Webhook 尚未启用。请先完成 Caddy 路由切换并启用 TELEGRAM_WEBHOOKS_ENABLED。'], 503);
        }

        $validator = Validator::make($request->all(), [
            'bot_token' => ['required', 'string', 'max:512', 'regex:/^\d{5,15}:[A-Za-z0-9_-]{20,}$/'],
            'tenant_id' => [$request->user()->is_super_admin ? 'required' : 'sometimes', 'integer', 'min:1'],
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => 'Bot 信息格式不正确。', 'errors' => $validator->errors()], 422);
        }

        $tenantId = $request->user()->is_super_admin
            ? (int) $request->input('tenant_id')
            : (int) $request->attributes->get('tenant_id');

        if (!$tenantId || !DB::table('tenants')->where('id', $tenantId)->where('status', 'active')->exists()) {
            return response()->json(['message' => '租户不存在或已暂停。'], 422);
        }

        $encryptionKey = (string) config('app.bot_token_encryption_key');
        if ($encryptionKey === '') {
            return response()->json(['message' => 'Bot Token 加密密钥未配置。'], 503);
        }

        $baseUrl = rtrim((string) config('app.url'), '/');
        if (!str_starts_with($baseUrl, 'https://')) {
            return response()->json(['message' => 'Webhook 基础地址必须使用 HTTPS。'], 503);
        }

        $token = trim((string) $request->input('bot_token'));

        try {
            $getMe = Http::timeout(10)->asJson()->post("https://api.telegram.org/bot{$token}/getMe");
        } catch (Throwable) {
            return response()->json(['message' => '暂时无法连接 Telegram API，请稍后重试。'], 502);
        }

        if (!$getMe->successful() || !$getMe->json('ok') || !is_string($getMe->json('result.username'))) {
            return response()->json(['message' => 'Telegram 未验证此 Bot Token。'], 422);
        }

        $username = (string) $getMe->json('result.username');
        if (DB::table('telegram_bots')->where('bot_username', $username)->exists()) {
            return response()->json(['message' => '此 Telegram Bot 已经绑定到平台。'], 409);
        }

        $pathSecret = bin2hex(random_bytes(24));
        $headerSecret = bin2hex(random_bytes(24));
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = sodium_crypto_secretbox($token, $nonce, hash('sha256', $encryptionKey, true));
        $encryptedToken = base64_encode($nonce.$cipher);

        $actorAdminId = (int) $request->user()->id;
        try {
            $botId = DB::transaction(function () use ($tenantId, $username, $encryptedToken, $pathSecret, $headerSecret, $actorAdminId): int {
                app(\App\Services\TenantQuotaService::class)->assertWithinLimit($tenantId, 'bots');
                $id = DB::table('telegram_bots')->insertGetId([
                    'tenant_id' => $tenantId,
                    'bot_username' => $username,
                    'bot_token_encrypted' => $encryptedToken,
                    'webhook_path_secret' => $pathSecret,
                    'webhook_secret_hash' => hash('sha256', $headerSecret),
                    'status' => 'disabled',
                    'created_at' => now(),
                ]);
                app(\App\Services\LedgerAdjustmentService::class)->recordAuditEvent(
                    $tenantId, $actorAdminId, 'bot.provisioning_started', 'telegram_bot', (string) $id,
                    ['bot_username' => $username, 'status' => 'disabled'],
                );

                return $id;
            }, 3);
        } catch (QueryException) {
            return response()->json(['message' => 'Bot 已存在或无法创建 Bot 记录。'], 409);
        }

        $webhookUrl = $baseUrl.'/api/telegram/webhook/'.$pathSecret;

        try {
            $setWebhook = Http::timeout(10)->asJson()->post("https://api.telegram.org/bot{$token}/setWebhook", [
                'url' => $webhookUrl,
                'secret_token' => $headerSecret,
                'allowed_updates' => ['message', 'callback_query', 'chat_member', 'my_chat_member'],
                'drop_pending_updates' => false,
            ]);
        } catch (Throwable) {
            return response()->json([
                'message' => 'Webhook 请求结果不确定。Bot 已保持停用，请先在 Telegram 侧核实 webhook 状态后再处理。',
                'data' => ['id' => $botId, 'bot_username' => $username, 'status' => 'disabled'],
            ], 502);
        }

        if (!$setWebhook->successful() || !$setWebhook->json('ok')) {
            return response()->json([
                'message' => 'Telegram 未确认设置 Webhook。Bot 已保持停用，请检查 Telegram 配置后再处理。',
                'data' => ['id' => $botId, 'bot_username' => $username, 'status' => 'disabled'],
            ], 502);
        }

        DB::transaction(function () use ($botId, $tenantId, $username, $actorAdminId): void {
            DB::table('telegram_bots')->where('id', $botId)->update(['status' => 'active']);
            app(\App\Services\LedgerAdjustmentService::class)->recordAuditEvent(
                $tenantId, $actorAdminId, 'bot.activated', 'telegram_bot', (string) $botId,
                ['bot_username' => $username, 'webhook_configured' => true],
            );
        }, 3);

        return response()->json([
            'data' => [
                'id' => $botId,
                'tenant_id' => $tenantId,
                'bot_username' => $username,
                'status' => 'active',
                'webhook_configured' => true,
            ],
        ], 201);
    }

    public function syncWebhook(Request $request, int $botId): JsonResponse
    {
        if (!config('telegram.webhooks_enabled')) {
            return response()->json(['message' => 'Laravel Webhook 尚未启用，不能更新 Bot Webhook。'], 503);
        }

        $validator = Validator::make($request->all(), [
            'bot_token' => ['required', 'string', 'max:512', 'regex:/^\\d{5,15}:[A-Za-z0-9_-]{20,}$/'],
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => 'Bot Token 格式不正确。', 'errors' => $validator->errors()], 422);
        }

        $query = DB::table('telegram_bots')->where('id', $botId);
        if (!$request->user()->is_super_admin) {
            $query->where('tenant_id', (int) $request->attributes->get('tenant_id'));
        }
        $bot = $query->first();
        abort_unless($bot, 404, 'Bot 不存在。');

        $baseUrl = rtrim((string) config('app.url'), '/');
        if (!str_starts_with($baseUrl, 'https://')) {
            return response()->json(['message' => 'Webhook 基础地址必须使用 HTTPS。'], 503);
        }

        $token = trim((string) $request->input('bot_token'));
        try {
            $getMe = Http::timeout(10)->asJson()->post("https://api.telegram.org/bot{$token}/getMe");
        } catch (Throwable) {
            return response()->json(['message' => '暂时无法连接 Telegram API，请稍后重试。'], 502);
        }

        if (!$getMe->successful() || !$getMe->json('ok')
            || $getMe->json('result.username') !== $bot->bot_username) {
            return response()->json(['message' => 'Bot Token 无效，或与当前 Bot 记录不匹配。'], 422);
        }

        // Disable delivery while the secret token is being rotated. If Telegram's
        // response is ambiguous, the Bot remains disabled until an operator retries.
        DB::transaction(function () use ($bot, $botId, $request): void {
            DB::table('telegram_bots')->where('id', $botId)->update(['status' => 'disabled']);
            app(\App\Services\LedgerAdjustmentService::class)->recordAuditEvent(
                (int) $bot->tenant_id, (int) $request->user()->id, 'bot.webhook_sync_started', 'telegram_bot', (string) $botId,
                ['bot_username' => $bot->bot_username, 'status' => 'disabled'],
            );
        }, 3);
        $headerSecret = bin2hex(random_bytes(24));
        $webhookUrl = $baseUrl.'/api/telegram/webhook/'.$bot->webhook_path_secret;

        try {
            $setWebhook = Http::timeout(10)->asJson()->post("https://api.telegram.org/bot{$token}/setWebhook", [
                'url' => $webhookUrl,
                'secret_token' => $headerSecret,
                'allowed_updates' => ['message', 'callback_query', 'chat_member', 'my_chat_member'],
                'drop_pending_updates' => false,
            ]);
        } catch (Throwable) {
            return response()->json([
                'message' => '更新 Webhook 的结果不确定。为避免错误鉴权，Bot 已保持停用；请核实 Telegram 状态后重试。',
                'data' => ['id' => $botId, 'status' => 'disabled'],
            ], 502);
        }

        if (!$setWebhook->successful() || !$setWebhook->json('ok')) {
            return response()->json([
                'message' => 'Telegram 未确认更新 Webhook。Bot 已保持停用，请检查配置后重试。',
                'data' => ['id' => $botId, 'status' => 'disabled'],
            ], 502);
        }

        DB::transaction(function () use ($bot, $botId, $request, $headerSecret): void {
            DB::table('telegram_bots')->where('id', $botId)->update([
                'webhook_secret_hash' => hash('sha256', $headerSecret),
                'status' => 'active',
            ]);
            app(\App\Services\LedgerAdjustmentService::class)->recordAuditEvent(
                (int) $bot->tenant_id, (int) $request->user()->id, 'bot.webhook_synced', 'telegram_bot', (string) $botId,
                ['bot_username' => $bot->bot_username, 'status' => 'active'],
            );
        }, 3);

        return response()->json([
            'message' => 'Webhook 已更新，已订阅群成员加入/离开和 Bot 群内状态事件。',
            'data' => [
                'id' => $botId,
                'status' => 'active',
                'membership_updates_enabled' => true,
            ],
        ]);
    }

    public function disable(Request $request, int $botId): JsonResponse
    {
        $query = DB::table('telegram_bots')->where('id', $botId);
        if (!$request->user()->is_super_admin) {
            $query->where('tenant_id', (int) $request->attributes->get('tenant_id'));
        }

        $bot = $query->first(['id', 'tenant_id', 'bot_username', 'status']);
        abort_unless($bot, 404, 'Bot 不存在。');
        DB::transaction(function () use ($bot, $request, $botId): void {
            DB::table('telegram_bots')->where('id', $botId)->update(['status' => 'disabled']);
            app(\App\Services\LedgerAdjustmentService::class)->recordAuditEvent(
                (int) $bot->tenant_id, (int) $request->user()->id, 'bot.disabled', 'telegram_bot', (string) $botId,
                ['bot_username' => $bot->bot_username, 'previous_status' => $bot->status, 'new_status' => 'disabled'],
            );
        }, 3);

        return response()->json(['message' => 'Bot 已在平台侧停用。Telegram webhook 可能仍会发送更新，但 Pilot 会按停用状态拒绝处理。']);
    }
}
