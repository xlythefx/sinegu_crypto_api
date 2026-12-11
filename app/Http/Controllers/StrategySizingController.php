<?php

namespace App\Http\Controllers;

use App\Services\Admin\StrategySizing;
use App\Services\Exchanges\ExchangeSchema;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Admin → Strategies → Sizing (2026-12-11): one coin's size changes beside
 * what each size earned. Full admins only — base sizes are Trading Assets
 * material, which collaborators do not open. Read-only.
 */
class StrategySizingController extends Controller
{
    /**
     * GET /api/admin/strategy-sizing — the coins the tab can open.
     * GET /api/admin/strategy-sizing?exchange=binance&ticker=RENDERUSDT&scope=master|all — one coin.
     */
    public function show(Request $request, StrategySizing $sizing): JsonResponse
    {
        $data = $request->validate([
            'exchange' => ['nullable', 'string', Rule::in(ExchangeSchema::supported())],
            'ticker' => ['nullable', 'string', 'regex:/^[A-Za-z0-9_\-]{2,30}$/'],
            'scope' => ['nullable', 'string', Rule::in(StrategySizing::SCOPES)],
        ]);

        if (empty($data['ticker'])) {
            return response()->json(['success' => true, 'coins' => $sizing->coins()]);
        }

        return response()->json(['success' => true] + $sizing->forCoin(
            $data['exchange'] ?? 'binance',
            $data['ticker'],
            $data['scope'] ?? 'master',
        ));
    }
}
