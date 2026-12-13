<?php

namespace App\Http\Controllers;

use App\Services\Admin\ExecutionQuality;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Admin → Execution quality (2026-12-13, full admins): order speed and
 * slippage per coin, per day, per place in line and per order size.
 * Read-only; every figure is App\Services\Admin\ExecutionQuality.
 */
class AdminExecutionController extends Controller
{
    /**
     * GET /api/admin/execution?from=&to=&exchange=&coin=&type=&side=&scope=&feed=
     * Dates are UTC days (YYYY-MM-DD), at most ExecutionQuality::MAX_DAYS
     * apart; anything unreadable falls back to the default.
     */
    public function index(Request $request, ExecutionQuality $quality): JsonResponse
    {
        return response()->json(['success' => true] + $quality->report($request->query()));
    }
}
