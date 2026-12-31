<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\LedgerAdjustmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Throwable;

final class LedgerAdjustmentController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->is_super_admin, 403, 'Only platform super administrators can view ledger adjustments.');
        $query = DB::table('ledger_adjustment_requests')->orderByDesc('id');
        if ($request->filled('status')) {
            $validator = Validator::make($request->query(), ['status' => ['required', 'in:pending,applied,rejected']]);
            if ($validator->fails()) return response()->json(['message' => 'Invalid status filter.', 'errors' => $validator->errors()], 422);
            $query->where('status', $request->query('status'));
        }
        return response()->json(['data' => $query->limit(200)->get()]);
    }

    public function store(Request $request, LedgerAdjustmentService $adjustments): JsonResponse
    {
        abort_unless($request->user()->is_super_admin, 403, 'Only platform super administrators can request ledger adjustments.');
        $validator = Validator::make($request->all(), [
            'tenant_id' => ['required', 'integer', 'min:1', 'exists:tenants,id'],
            'wallet_type' => ['required', 'in:group_u,service'],
            'wallet_id' => ['required', 'integer', 'min:1'],
            'amount_delta' => ['nullable', 'string', 'max:32'],
            'available_delta' => ['nullable', 'string', 'max:32'],
            'frozen_delta' => ['nullable', 'string', 'max:32'],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
            'evidence_ref' => ['nullable', 'string', 'max:255'],
            'idempotency_key' => ['required', 'string', 'max:160', 'regex:/^[A-Za-z0-9:._-]+$/'],
        ]);
        if ($validator->fails()) return response()->json(['message' => 'Invalid adjustment request.', 'errors' => $validator->errors()], 422);

        try {
            $data = $validator->validated();
            $result = $adjustments->createRequest(
                (int) $data['tenant_id'],
                $data['wallet_type'],
                (int) $data['wallet_id'],
                $data['amount_delta'] ?? null,
                $data['available_delta'] ?? null,
                $data['frozen_delta'] ?? null,
                $data['reason'],
                $data['evidence_ref'] ?? null,
                $data['idempotency_key'],
                (int) $request->user()->id,
            );
            return response()->json(['data' => $result], empty($result['replayed']) ? 201 : 200);
        } catch (Throwable $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    public function approve(Request $request, int $requestId, LedgerAdjustmentService $adjustments): JsonResponse
    {
        abort_unless($request->user()->is_super_admin, 403, 'Only platform super administrators can approve ledger adjustments.');
        try {
            return response()->json(['data' => $adjustments->approve($requestId, (int) $request->user()->id)]);
        } catch (Throwable $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    public function reject(Request $request, int $requestId, LedgerAdjustmentService $adjustments): JsonResponse
    {
        abort_unless($request->user()->is_super_admin, 403, 'Only platform super administrators can reject ledger adjustments.');
        $validator = Validator::make($request->all(), [
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
        ]);
        if ($validator->fails()) return response()->json(['message' => 'A rejection reason is required.', 'errors' => $validator->errors()], 422);
        try {
            return response()->json(['data' => $adjustments->reject($requestId, (int) $request->user()->id, $validator->validated()['reason'])]);
        } catch (Throwable $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    public function verifyAuditChain(Request $request, LedgerAdjustmentService $adjustments): JsonResponse
    {
        abort_unless($request->user()->is_super_admin, 403, 'Only platform super administrators can verify the audit chain.');
        return response()->json(['data' => $adjustments->verifyAuditChain()]);
    }
}
