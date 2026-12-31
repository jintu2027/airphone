<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\LedgerReconciliationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

final class OperationsController extends Controller
{
    public function reconciliation(Request $request, LedgerReconciliationService $reconciliation): JsonResponse
    {
        abort_unless($request->user()->is_super_admin, 403, '只有平台超级管理员可以执行全平台账务对账。');

        $validator = Validator::make($request->query(), [
            'limit' => ['sometimes', 'integer', 'min:1', 'max:10000'],
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => '对账扫描范围不正确。', 'errors' => $validator->errors()], 422);
        }

        return response()->json(['data' => $reconciliation->run((int) $request->query('limit', 1000))]);
    }
}
