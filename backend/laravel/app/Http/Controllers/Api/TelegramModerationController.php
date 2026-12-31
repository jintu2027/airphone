<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\LedgerAdjustmentService;
use App\Services\TelegramBotTokenService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Throwable;

final class TelegramModerationController extends Controller
{
    private const RESTRICT_PERMISSIONS = [
        'can_send_messages',
        'can_send_audios',
        'can_send_documents',
        'can_send_photos',
        'can_send_videos',
        'can_send_video_notes',
        'can_send_voice_notes',
        'can_send_polls',
        'can_send_other_messages',
        'can_add_web_page_previews',
    ];

    private const ADMIN_PERMISSIONS = [
        'is_anonymous',
        'can_manage_chat',
        'can_delete_messages',
        'can_manage_video_chats',
        'can_restrict_members',
        'can_promote_members',
        'can_change_info',
        'can_invite_users',
        'can_post_stories',
        'can_edit_stories',
        'can_delete_stories',
        'can_pin_messages',
        'can_manage_topics',
    ];

    public function moderate(
        Request $request,
        int $groupId,
        TelegramBotTokenService $tokens,
        LedgerAdjustmentService $audit,
    ): JsonResponse {
        $validator = Validator::make($request->all(), [
            'action' => ['required', 'in:ban,unban,restrict,promote,demote'],
            'telegram_user_id' => ['required', 'string', 'regex:/^[0-9]{1,24}$/'],
            'until_date' => ['nullable', 'integer', 'min:0'],
            'permissions' => ['required_if:action,restrict,promote', 'nullable', 'array'],
            'permissions.can_send_messages' => ['sometimes', 'boolean'],
            'permissions.can_send_audios' => ['sometimes', 'boolean'],
            'permissions.can_send_documents' => ['sometimes', 'boolean'],
            'permissions.can_send_photos' => ['sometimes', 'boolean'],
            'permissions.can_send_videos' => ['sometimes', 'boolean'],
            'permissions.can_send_video_notes' => ['sometimes', 'boolean'],
            'permissions.can_send_voice_notes' => ['sometimes', 'boolean'],
            'permissions.can_send_polls' => ['sometimes', 'boolean'],
            'permissions.can_send_other_messages' => ['sometimes', 'boolean'],
            'permissions.can_add_web_page_previews' => ['sometimes', 'boolean'],
            'permissions.is_anonymous' => ['sometimes', 'boolean'],
            'permissions.can_manage_chat' => ['sometimes', 'boolean'],
            'permissions.can_delete_messages' => ['sometimes', 'boolean'],
            'permissions.can_manage_video_chats' => ['sometimes', 'boolean'],
            'permissions.can_restrict_members' => ['sometimes', 'boolean'],
            'permissions.can_promote_members' => ['sometimes', 'boolean'],
            'permissions.can_change_info' => ['sometimes', 'boolean'],
            'permissions.can_invite_users' => ['sometimes', 'boolean'],
            'permissions.can_post_stories' => ['sometimes', 'boolean'],
            'permissions.can_edit_stories' => ['sometimes', 'boolean'],
            'permissions.can_delete_stories' => ['sometimes', 'boolean'],
            'permissions.can_pin_messages' => ['sometimes', 'boolean'],
            'permissions.can_manage_topics' => ['sometimes', 'boolean'],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => '群管理操作参数不正确。', 'errors' => $validator->errors()], 422);
        }

        $group = $this->group($request, $groupId);
        $data = $validator->validated();
        $action = (string) $data['action'];
        $userId = (string) $data['telegram_user_id'];
        $method = match ($action) {
            'ban' => 'banChatMember',
            'unban' => 'unbanChatMember',
            'restrict' => 'restrictChatMember',
            'promote', 'demote' => 'promoteChatMember',
        };

        $payload = ['chat_id' => $group->chat_id, 'user_id' => $userId];
        if ($action === 'ban' && isset($data['until_date']) && (int) $data['until_date'] > 0) {
            $payload['until_date'] = (int) $data['until_date'];
            $payload['revoke_messages'] = false;
        } elseif ($action === 'unban') {
            $payload['only_if_banned'] = true;
        } elseif ($action === 'restrict') {
            $payload['permissions'] = array_replace(
                array_fill_keys(self::RESTRICT_PERMISSIONS, false),
                array_intersect_key($data['permissions'] ?? [], array_flip(self::RESTRICT_PERMISSIONS)),
            );
            $payload['use_independent_chat_permissions'] = true;
            if (isset($data['until_date']) && (int) $data['until_date'] > 0) {
                $payload['until_date'] = (int) $data['until_date'];
            }
        } elseif ($action === 'promote') {
            $payload = $payload + array_intersect_key($data['permissions'] ?? [], array_flip(self::ADMIN_PERMISSIONS));
        } elseif ($action === 'demote') {
            $payload = $payload + array_fill_keys(array_slice(self::ADMIN_PERMISSIONS, 0), false);
        }

        try {
            $token = $tokens->decrypt((string) $group->bot_token_encrypted);
            $response = Http::timeout(12)->asJson()->post(
                'https://api.telegram.org/bot'.$token.'/'.$method,
                $payload,
            );
        } catch (Throwable $exception) {
            report($exception);
            DB::transaction(function () use ($group, $request, $action, $userId, $data, $audit): void {
                $audit->recordAuditEvent(
                    (int) $group->tenant_id,
                    (int) $request->user()->id,
                    'telegram.moderation_unknown',
                    'telegram_group_member',
                    $group->id.':'.$userId,
                    ['action' => $action, 'reason' => $data['reason'], 'outcome' => 'unknown'],
                );
            }, 3);

            return response()->json([
                'message' => 'Telegram API 请求超时或连接中断，执行结果未知。请先检查 Telegram 群内状态，不要盲目重复操作。',
                'data' => ['outcome' => 'unknown'],
            ], 502);
        }

        if (!$response->successful() || !$response->json('ok')) {
            $description = (string) $response->json('description', 'Telegram rejected the moderation action.');
            $audit->recordAuditEvent(
                (int) $group->tenant_id,
                (int) $request->user()->id,
                'telegram.moderation_failed',
                'telegram_group_member',
                $group->id.':'.$userId,
                ['action' => $action, 'reason' => $data['reason'], 'description' => mb_substr($description, 0, 500)],
            );

            return response()->json(['message' => $description, 'data' => ['outcome' => 'failed']], 422);
        }

        DB::transaction(function () use ($group, $request, $action, $userId, $data, $audit): void {
            $memberUpdate = match ($action) {
                'ban' => ['member_status' => 'kicked', 'is_member' => false, 'is_admin' => false, 'membership_verified' => true, 'left_at' => now()],
                'unban' => ['member_status' => 'left', 'is_member' => false, 'is_admin' => false, 'membership_verified' => true, 'left_at' => now()],
                'restrict' => ['member_status' => 'restricted', 'is_member' => true, 'membership_verified' => true],
                'promote' => ['is_admin' => true, 'membership_verified' => true],
                'demote' => ['is_admin' => false, 'membership_verified' => true],
            };
            DB::table('telegram_group_members')
                ->where('tenant_id', $group->tenant_id)
                ->where('group_id', $group->id)
                ->where('telegram_user_id', $userId)
                ->update($memberUpdate + ['membership_updated_at' => now()]);

            $audit->recordAuditEvent(
                (int) $group->tenant_id,
                (int) $request->user()->id,
                'telegram.member_'.$action,
                'telegram_group_member',
                $group->id.':'.$userId,
                [
                    'chat_id' => $group->chat_id,
                    'telegram_user_id' => $userId,
                    'action' => $action,
                    'reason' => $data['reason'],
                    'permissions' => $data['permissions'] ?? [],
                    'until_date' => $data['until_date'] ?? null,
                ],
            );
        }, 3);

        return response()->json([
            'message' => 'Telegram 已确认群成员管理操作。',
            'data' => ['action' => $action, 'telegram_user_id' => $userId, 'outcome' => 'success'],
        ]);
    }

    public function syncAdministrators(
        Request $request,
        int $groupId,
        TelegramBotTokenService $tokens,
        LedgerAdjustmentService $audit,
    ): JsonResponse {
        $group = $this->group($request, $groupId);

        try {
            $token = $tokens->decrypt((string) $group->bot_token_encrypted);
            $response = Http::timeout(12)->asJson()->post(
                'https://api.telegram.org/bot'.$token.'/getChatAdministrators',
                ['chat_id' => $group->chat_id],
            );
        } catch (Throwable $exception) {
            report($exception);
            return response()->json(['message' => '读取 Telegram 群管理员列表超时，当前同步结果未知。'], 502);
        }

        if (!$response->successful() || !$response->json('ok') || !is_array($response->json('result'))) {
            return response()->json([
                'message' => (string) $response->json('description', 'Telegram 无法返回群管理员列表。'),
            ], 422);
        }

        $synced = 0;
        DB::transaction(function () use ($group, $response, &$synced, $request, $audit): void {
            foreach ($response->json('result') as $administrator) {
                $user = $administrator['user'] ?? [];
                $userId = (string) ($user['id'] ?? '');
                if ($userId === '' || ($user['is_bot'] ?? false)) {
                    continue;
                }

                $key = [
                    'tenant_id' => (int) $group->tenant_id,
                    'chat_id' => (string) $group->chat_id,
                    'telegram_user_id' => $userId,
                ];
                $values = [
                    'group_id' => (int) $group->id,
                    'username' => isset($user['username']) ? mb_substr((string) $user['username'], 0, 64) : null,
                    'first_name' => isset($user['first_name']) ? mb_substr((string) $user['first_name'], 0, 255) : null,
                    'last_name' => isset($user['last_name']) ? mb_substr((string) $user['last_name'], 0, 255) : null,
                    'is_bot' => false,
                    'member_status' => (string) ($administrator['status'] ?? 'administrator'),
                    'is_member' => true,
                    'is_admin' => true,
                    'membership_verified' => true,
                    'left_at' => null,
                    'membership_updated_at' => now(),
                    'last_seen_at' => now(),
                ];
                $existing = DB::table('telegram_group_members')->where($key)->first();
                if ($existing) {
                    DB::table('telegram_group_members')->where($key)->update($values + [
                        'joined_at' => $existing->joined_at ?? now(),
                    ]);
                } else {
                    DB::table('telegram_group_members')->insert($key + $values + [
                        'first_seen_at' => now(),
                        'joined_at' => now(),
                    ]);
                }
                $synced++;
            }

            $audit->recordAuditEvent(
                (int) $group->tenant_id,
                (int) $request->user()->id,
                'telegram.group_admin_roster_synced',
                'telegram_group',
                (string) $group->id,
                ['chat_id' => $group->chat_id, 'admins_synced' => $synced],
            );
        }, 3);

        return response()->json([
            'message' => '已同步 Telegram 可查询到的群管理员。Telegram Bot API 不提供完整普通成员名单接口。',
            'data' => ['admins_synced' => $synced, 'full_member_roster_available' => false],
        ]);
    }

    private function group(Request $request, int $groupId): object
    {
        $query = DB::table('telegram_groups as groups')
            ->join('telegram_bots as bots', 'bots.id', '=', 'groups.bot_id')
            ->join('tenants', 'tenants.id', '=', 'groups.tenant_id')
            ->where('groups.id', $groupId)
            ->where('groups.status', 'active')
            ->where('bots.status', 'active')
            ->where('tenants.status', 'active');

        if (!$request->user()->is_super_admin) {
            $query->where('groups.tenant_id', (int) $request->attributes->get('tenant_id'));
        }

        $group = $query->first([
            'groups.id',
            'groups.tenant_id',
            'groups.chat_id',
            'groups.bot_id',
            'bots.bot_token_encrypted',
        ]);
        abort_unless($group, 404, '活跃群组或对应 Bot 不存在，或租户已暂停。');

        return $group;
    }
}
