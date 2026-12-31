<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class TelegramGroupController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $walletCounts = DB::table('user_wallets')
            ->select('tenant_id', 'chat_id', DB::raw('COUNT(*) AS wallet_users'))
            ->groupBy('tenant_id', 'chat_id');

        $memberCounts = DB::table('telegram_group_members')
            ->select('group_id', DB::raw('COUNT(*) AS observed_members'), DB::raw('SUM(CASE WHEN is_member = 1 THEN 1 ELSE 0 END) AS active_members'))
            ->groupBy('group_id');

        $query = DB::table('telegram_groups as groups')
            ->join('telegram_bots as bots', 'bots.id', '=', 'groups.bot_id')
            ->leftJoinSub($walletCounts, 'wallet_counts', function ($join): void {
                $join->on('wallet_counts.tenant_id', '=', 'groups.tenant_id')
                    ->on('wallet_counts.chat_id', '=', 'groups.chat_id');
            })
            ->leftJoinSub($memberCounts, 'member_counts', function ($join): void {
                $join->on('member_counts.group_id', '=', 'groups.id');
            })
            ->select([
                'groups.id',
                'groups.tenant_id',
                'groups.bot_id',
                'groups.chat_id',
                'groups.title',
                'groups.status',
                'groups.bot_member_status',
                'groups.bot_status_updated_at',
                'groups.bound_at',
                'bots.bot_username',
            ])
            ->selectRaw('COALESCE(wallet_counts.wallet_users, 0) AS wallet_users')
            ->selectRaw('COALESCE(member_counts.observed_members, 0) AS observed_members')
            ->selectRaw('COALESCE(member_counts.active_members, 0) AS active_members')
            ->orderByDesc('groups.bound_at');

        if (!$request->user()->is_super_admin) {
            $query->where('groups.tenant_id', (int) $request->attributes->get('tenant_id'));
        } elseif ($request->filled('tenant_id')) {
            $query->where('groups.tenant_id', (int) $request->input('tenant_id'));
        }

        return response()->json(['data' => $query->paginate(25)]);
    }

    public function updateStatus(Request $request, int $groupId): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'status' => ['required', 'in:active,disabled'],
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => '群组状态无效。', 'errors' => $validator->errors()], 422);
        }

        $query = DB::table('telegram_groups')->where('id', $groupId);
        if (!$request->user()->is_super_admin) {
            $query->where('tenant_id', (int) $request->attributes->get('tenant_id'));
        }

        $updated = $query->update(['status' => $request->string('status')->toString()]);
        abort_if($updated === 0, 404, '群组不存在或状态未变化。');

        return response()->json(['message' => '群组状态已更新。']);
    }
}
