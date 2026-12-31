<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class AdminAuditController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->is_super_admin, 403, '只有平台超级管理员可以查看平台审计历史。');

        $validator = Validator::make($request->all(), [
            'tenant_id' => ['sometimes', 'integer', 'min:1'],
            'actor_admin_id' => ['sometimes', 'integer', 'min:1'],
            'action' => ['sometimes', 'string', 'max:80'],
            'from_date' => ['sometimes', 'date'],
            'to_date' => ['sometimes', 'date', 'after_or_equal:from_date'],
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => '审计筛选条件不正确。', 'errors' => $validator->errors()], 422);
        }

        $query = DB::table('admin_audit_events as events')
            ->leftJoin('admin_users as actors', 'actors.id', '=', 'events.actor_admin_id')
            ->leftJoin('tenants', 'tenants.id', '=', 'events.tenant_id')
            ->select([
                'events.id',
                'events.tenant_id',
                'tenants.name as tenant_name',
                'events.actor_admin_id',
                'actors.name as actor_name',
                'actors.email as actor_email',
                'events.action',
                'events.subject_type',
                'events.subject_id',
                'events.details',
                'events.previous_hash',
                'events.event_hash',
                'events.created_at',
            ])
            ->orderByDesc('events.id');

        if ($request->filled('tenant_id')) {
            $query->where('events.tenant_id', (int) $request->input('tenant_id'));
        }
        if ($request->filled('actor_admin_id')) {
            $query->where('events.actor_admin_id', (int) $request->input('actor_admin_id'));
        }
        if ($request->filled('action')) {
            $query->where('events.action', 'like', '%'.trim((string) $request->input('action')).'%');
        }
        if ($request->filled('from_date')) {
            $query->where('events.created_at', '>=', $request->date('from_date')->startOfDay());
        }
        if ($request->filled('to_date')) {
            $query->where('events.created_at', '<=', $request->date('to_date')->endOfDay());
        }

        $events = $query->paginate(50);
        $events->getCollection()->transform(function ($event): object {
            if (is_string($event->details)) {
                $event->details = json_decode($event->details, true) ?? [];
            }

            return $event;
        });

        return response()->json(['data' => $events]);
    }
}
