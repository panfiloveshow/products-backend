<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Integration;
use App\Services\CatalogHealthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class CatalogHealthController extends Controller
{
    public function __construct(
        private readonly CatalogHealthService $catalogHealth,
    ) {}

    /**
     * GET /api/catalog-health?integration_id=...&issue=all&search=...&sort=severity&page=1&limit=50
     */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'integration_id' => 'required|integer|min:1',
            'issue' => 'nullable|string|in:all,healthy,out_of_stock,low_stock,dead_stock,unprofitable,low_margin,high_returns,missing_cost_price,blocked_or_hidden',
            'search' => 'nullable|string|max:120',
            'sort' => 'nullable|string|in:severity,frozen_capital,days_of_stock,margin_percent,return_rate,stock',
            'page' => 'nullable|integer|min:1|max:500',
            'limit' => 'nullable|integer|min:1|max:100',
        ]);

        $integration = Integration::query()->find((int) $data['integration_id']);
        if (! $integration) {
            return response()->json([
                'message' => 'Интеграция не найдена в текущем рабочем пространстве.',
            ], 404);
        }

        $result = $this->catalogHealth->analyze($integration, $data);

        return response()->json([
            'data' => $result,
        ]);
    }
}
