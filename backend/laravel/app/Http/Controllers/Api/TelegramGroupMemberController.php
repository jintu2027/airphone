<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class TelegramGroupMemberController extends Controller
{
    public function index(Request $request, int $groupId): JsonResponse
    {
        $validator = Validator::make($request->query(), [
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => '搜索条件不正确。', 'errors' => $validator->errors()], 422);
        }

        $groupQuery = DB::table('telegram_groups')->where('id', $groupId);
        if (!$request->user()->is_super_admin) {
            $groupQuery->where('tenant_id', (int) $request->attributes->get('tenant_id'));
        } elseif ($request->filled('tenant_id')) {
            $groupQuery->where('tenant_id', (int) $request->query('tenant_id'));
        }

        $group = $groupQuery->first(['id', 'tenant_id', 'chat_id', 'title', 'status']);
        abort_unless($group, 404, '群组不存在。');

        $query = DB::table('telegram_group_members as members')
            ->leftJoin('user_wallets as wallets', function ($join): void {
                $join->on('wallets.tenant_id', '=', 'members.tenant_id')
                    ->on('wallets.chat_id', '=', 'members.chat_id')
                    ->on('wallets.telegram_user_id', '=', 'members.telegram_user_id');
            })
            ->where('members.group_id', $groupId)
            ->where('members.tenant_id', $group->tenant_id)
            ->select([
                'members.telegram_user_id',
                'members.username',
                'members.first_name',
                'members.last_name',
                'members.is_bot',
                'members.member_status',
                'members.is_member',
                'members.is_admin',
                'members.membership_verified',
                'members.joined_at',
                'members.left_at',
                'members.membership_updated_at',
                'members.first_seen_at',
                'members.last_seen_at',
                'members.last_update_id',
                'wallets.available',
                'wallets.frozen',
            ])
            ->orderByDesc('members.last_seen_at');

        $search = trim((string) $request->query('q', ''));
        if ($search !== '') {
            $escaped = addcslashes($search, '%_\\');
            $query->where(function ($builder) use ($escaped): void {
                $builder->where('members.telegram_user_id', 'like', '%'.$escaped.'%')
                    ->orWhere('members.username', 'like', '%'.$escaped.'%')
                    ->orWhere('members.first_name', 'like', '%'.$escaped.'%')
                    ->orWhere('members.last_name', 'like', '%'.$escaped.'%');
            });
        }

        $members = $query->paginate(50);

        return response()->json([
            'group' => [
                'id' => $group->id,
                'tenant_id' => $group->tenant_id,
                'chat_id' => $group->chat_id,
                'title' => $group->title,
                'status' => $group->status,
            ],
            'data' => $members,
            'directory_note' => '此目录结合群消息观察和 Telegram chat_member 更新；只有机器人具备管理员权限并订阅成员更新时，成员状态和管理员身份才会被验证。',
        ]);
    }
}
