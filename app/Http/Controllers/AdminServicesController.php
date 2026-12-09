<?php

namespace App\Http\Controllers;

use App\Services\Admin\ServiceBoard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Admin → Services (2026-12-09): every service on the box, grouped Pixel
 * Alpha / Pixel Pay / shared server. Full admins only (the `admin` group).
 * Read-only; `?fresh=1` skips the 15-second cache (the page's Refresh).
 */
class AdminServicesController extends Controller
{
    public function index(Request $request, ServiceBoard $board): JsonResponse
    {
        return response()->json(['success' => true] + $board->board($request->boolean('fresh')));
    }
}
