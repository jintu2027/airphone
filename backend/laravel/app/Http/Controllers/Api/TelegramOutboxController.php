<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\LedgerAdjustmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Throwable;

final class TelegramOutboxController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validator = Validator::make($request->query(), [
            'status' => ['sometimes', 'in:pending,sending,sent,unknown,failed'],
            'tenant_id' => ['sometimes', 'integer', 'min:1'],
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => 'Outbox 筛选条件不正确。', 'errors' => $validator->errors()], 422);
        }

        $query = DB::table('telegram_outbox as outbox')
            ->join('telegram_bots as bots', 'bots.id', '=', 'outbox.bot_id')
            ->join('tenants', 'tenants.id', '=', 'bots.tenant_id')
            ->leftJoin('telegram_outbox_manual_resends as resends', 'resends.source_outbox_id', '=', 'outbox.id')
            ->select([
                'outbox.id',
                'outbox.bot_id',
                'bots.tenant_id',
                'tenants.name as tenant_name',
                'bots.bot_username',
                'outbox.idempotency_key',
                'outbox.method',
                'outbox.payload',
                'outbox.status',
                'outbox.attempts',
                'outbox.available_at',
                'outbox.sent_at',
                'outbox.last_error',
                'outbox.created_at',
                'resends.new_outbox_id as manually_resent_as',
                'resends.requested_by as resend_requested_by',
                'resends.created_at as resent_at',
            ])
            ->orderByDesc('outbox.id');

        if (!$request->user()->is_super_admin) {
            $query->where('bots.tenant_id', (int) $request->attributes->get('tenant_id'));
        } elseif ($request->filled('tenant_id')) {
            $query->where('bots.tenant_id', (int) $request->query('tenant_id'));
        }
        if ($request->filled('status')) {
            $query->where('outbox.status', (string) $request->query('status'));
        }

        $rows = $query->paginate(50);
        $rows->getCollection()->transform(function ($row): object {
            $payload = is_array($row->payload)
                ? $row->payload
                : (json_decode((string) $row->payload, true) ?: []);
            $row->chat_id = isset($payload['chat_id']) ? (string) $payload['chat_id'] : null;
            $row->text_preview = isset($payload['text']) ? mb_substr((string) $payload['text'], 0, 180) : '';
            unset($row->payload);

            return $row;
        });

        return response()->json(['data' => $rows]);
    }

    public function resend(
        Request $request,
        int $outboxId,
        LedgerAdjustmentService $audit,
    ): JsonResponse {
        $validator = Validator::make($request->all(), [
            'confirmed_not_delivered' => ['required', 'accepted'],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
        ]);
        if ($validator->fails()) {
            return response()->json([
                'message' => '人工重发必须明确确认原消息未送达，并填写至少 10 个字符的核实原因。',
                'errors' => $validator->errors(),
            ], 422);
        }

        try {
            $result = DB::transaction(function () use ($request, $outboxId, $audit): array {
                $query = DB::table('telegram_outbox as outbox')
                    ->join('telegram_bots as bots', 'bots.id', '=', 'outbox.bot_id')
                    ->join('tenants', 'tenants.id', '=', 'bots.tenant_id')
                    ->where('outbox.id', $outboxId)
                    ->lockForUpdate();

                if (!$request->user()->is_super_admin) {
                    $query->where('bots.tenant_id', (int) $request->attributes->get('tenant_id'));
                }

                $source = $query->first([
                    'outbox.*',
                    'bots.tenant_id',
                    'bots.status as bot_status',
                    'tenants.status as tenant_status',
                ]);
                abort_unless($source, 404, 'Outbox 记录不存在。');
                abort_unless(in_array($source->status, ['unknown', 'failed'], true), 409, '只有发送结果未知或明确失败的消息可以申请人工重发。');
                abort_unless($source->bot_status === 'active' && $source->tenant_status === 'active', 422, 'Bot 或租户已停用，不能重发。');

                $existing = DB::table('telegram_outbox_manual_resends')
                    ->where('source_outbox_id', $outboxId)
                    ->first();
                abort_if($existing, 409, '此 Outbox 记录已经申请过人工重发，请检查对应的新 Outbox 记录。');

                $payload = is_array($source->payload)
                    ? json_encode($source->payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
                    : (string) $source->payload;
                $newOutboxId = DB::table('telegram_outbox')->insertGetId([
                    'bot_id' => (int) $source->bot_id,
                    'idempotency_key' => 'manual-resend:'.$outboxId.':'.bin2hex(random_bytes(12)),
                    'method' => (string) $source->method,
                    'payload' => $payload,
                    'status' => 'pending',
                    'attempts' => 0,
                    'available_at' => now(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                DB::table('telegram_outbox_manual_resends')->insert([
                    'tenant_id' => (int) $source->tenant_id,
                    'source_outbox_id' => $outboxId,
                    'new_outbox_id' => $newOutboxId,
                    'requested_by' => (int) $request->user()->id,
                    'reason' => trim((string) $request->input('reason')),
                    'confirmed_not_delivered' => true,
                    'created_at' => now(),
                ]);

                $audit->recordAuditEvent(
                    (int) $source->tenant_id,
                    (int) $request->user()->id,
                    'telegram.outbox_manual_resend_queued',
                    'telegram_outbox',
                    (string) $outboxId,
                    [
                        'source_status' => $source->status,
                        'new_outbox_id' => $newOutboxId,
                        'confirmed_not_delivered' => true,
                        'reason' => trim((string) $request->input('reason')),
                    ],
                );

                return ['source_outbox_id' => $outboxId, 'new_outbox_id' => $newOutboxId, 'status' => 'pending'];
            }, 3);
        } catch (Throwable $exception) {
            if (method_exists($exception, 'getStatusCode')) {
                throw $exception;
            }

            report($exception);
            return response()->json(['message' => '创建人工重发任务失败，请检查 Outbox 状态后重试。'], 409);
        }

        return response()->json([
            'message' => '人工重发任务已加入 Outbox 队列。原始记录保持不变。',
            'data' => $result,
        ], 201);
    }
}
