<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Integration;
use App\Services\PromotionsHubService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class PromotionsHubController extends Controller
{
    public function __construct(
        private readonly PromotionsHubService $promotions,
    ) {}

    /**
     * GET /api/promotions?integration_id=...&search=...&only_discounted=0
     */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'integration_id' => 'required|integer|min:1',
            'search' => 'nullable|string|max:120',
            'only_discounted' => 'nullable|boolean',
        ]);

        $integration = Integration::query()->find((int) $data['integration_id']);
        if (! $integration) {
            return response()->json(['message' => 'Интеграция не найдена в текущем рабочем пространстве.'], 404);
        }

        return response()->json([
            'data' => $this->promotions->overview($integration, [
                'search' => $data['search'] ?? null,
                'only_discounted' => filter_var($data['only_discounted'] ?? false, FILTER_VALIDATE_BOOLEAN),
            ]),
        ]);
    }

    /**
     * POST /api/promotions/discount-preview
     */
    public function preview(Request $request): JsonResponse
    {
        $data = $request->validate([
            'integration_id' => 'required|integer|min:1',
            'sku' => 'required|string|max:120',
            'target_price' => 'required|numeric|min:1|max:999999999',
            'min_margin_percent' => 'nullable|numeric|min:0|max:95',
        ]);

        $integration = Integration::query()->find((int) $data['integration_id']);
        if (! $integration) {
            return response()->json(['message' => 'Интеграция не найдена в текущем рабочем пространстве.'], 404);
        }

        return response()->json([
            'data' => $this->promotions->simulateDiscount(
                $integration,
                (string) $data['sku'],
                (float) $data['target_price'],
                isset($data['min_margin_percent'])
                    ? (float) $data['min_margin_percent']
                    : PromotionsHubService::DEFAULT_MIN_MARGIN_PERCENT,
            ),
        ]);
    }

    /**
     * POST /api/promotions/uzum/apply-price
     */
    public function applyUzumPrice(Request $request): JsonResponse
    {
        $data = $request->validate([
            'integration_id' => 'required|integer|min:1',
            'sku' => 'required|string|max:120',
            'sell_price' => 'required|numeric|min:1|max:999999999',
            'full_price' => 'nullable|numeric|min:1|max:999999999',
            'min_margin_percent' => 'nullable|numeric|min:0|max:95',
            'force' => 'nullable|boolean',
        ]);

        $integration = Integration::query()->find((int) $data['integration_id']);
        if (! $integration) {
            return response()->json(['message' => 'Интеграция не найдена в текущем рабочем пространстве.'], 404);
        }

        $result = $this->promotions->applyUzumPrice(
            $integration,
            (string) $data['sku'],
            (float) $data['sell_price'],
            isset($data['full_price']) ? (float) $data['full_price'] : null,
            isset($data['min_margin_percent'])
                ? (float) $data['min_margin_percent']
                : PromotionsHubService::DEFAULT_MIN_MARGIN_PERCENT,
            (bool) ($data['force'] ?? false),
        );

        return response()->json([
            'success' => $result['ok'],
            'message' => $result['message'],
            'simulation' => $result['simulation'] ?? null,
            'data' => $result['data'] ?? null,
        ], $result['status']);
    }
}
