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

    /**
     * POST /api/promotions/uzum/apply-batch
     */
    public function applyUzumBatch(Request $request): JsonResponse
    {
        $data = $request->validate([
            'integration_id' => 'required|integer|min:1',
            'items' => 'required|array|min:1|max:50',
            'items.*.sku' => 'required|string|max:120',
            'items.*.sell_price' => 'required|numeric|min:1|max:999999999',
            'items.*.full_price' => 'nullable|numeric|min:1|max:999999999',
            'min_margin_percent' => 'nullable|numeric|min:0|max:95',
            'force' => 'nullable|boolean',
        ]);

        $integration = Integration::query()->find((int) $data['integration_id']);
        if (! $integration) {
            return response()->json(['message' => 'Интеграция не найдена в текущем рабочем пространстве.'], 404);
        }

        $result = $this->promotions->applyUzumBatchPrices(
            $integration,
            $data['items'],
            isset($data['min_margin_percent'])
                ? (float) $data['min_margin_percent']
                : PromotionsHubService::DEFAULT_MIN_MARGIN_PERCENT,
            (bool) ($data['force'] ?? false),
        );

        return response()->json([
            'success' => $result['ok'],
            'message' => $result['message'],
            'data' => $result['data'],
        ], $result['status']);
    }

    /**
     * GET /api/promotions/{promotionId}/products?integration_id=...&mode=candidates|participating&min_margin_percent=10
     */
    public function products(Request $request, string $promotionId): JsonResponse
    {
        $data = $request->validate([
            'integration_id' => 'required|integer|min:1',
            'mode' => 'nullable|string|in:candidates,participating',
            'min_margin_percent' => 'nullable|numeric|min:0|max:95',
        ]);

        $integration = Integration::query()->find((int) $data['integration_id']);
        if (! $integration) {
            return response()->json(['message' => 'Интеграция не найдена в текущем рабочем пространстве.'], 404);
        }

        $result = $this->promotions->listPromotionProducts(
            $integration,
            $promotionId,
            (string) ($data['mode'] ?? 'candidates'),
            isset($data['min_margin_percent'])
                ? (float) $data['min_margin_percent']
                : PromotionsHubService::DEFAULT_MIN_MARGIN_PERCENT,
        );

        return response()->json([
            'success' => $result['ok'],
            'message' => $result['message'],
            'data' => $result['data'],
        ], $result['status']);
    }

    /**
     * POST /api/promotions/{promotionId}/activate
     */
    public function activate(Request $request, string $promotionId): JsonResponse
    {
        $data = $request->validate([
            'integration_id' => 'required|integer|min:1',
            'items' => 'required|array|min:1|max:100',
            'items.*.native_id' => 'required|string|max:120',
            'items.*.sku' => 'nullable|string|max:120',
            'items.*.promo_price' => 'nullable|numeric|min:1|max:999999999',
            'items.*.old_price' => 'nullable|numeric|min:1|max:999999999',
            'items.*.stock' => 'nullable|integer|min:0',
            'min_margin_percent' => 'nullable|numeric|min:0|max:95',
            'force' => 'nullable|boolean',
        ]);

        $integration = Integration::query()->find((int) $data['integration_id']);
        if (! $integration) {
            return response()->json(['message' => 'Интеграция не найдена в текущем рабочем пространстве.'], 404);
        }

        $result = $this->promotions->activatePromotionProducts(
            $integration,
            $promotionId,
            $data['items'],
            isset($data['min_margin_percent'])
                ? (float) $data['min_margin_percent']
                : PromotionsHubService::DEFAULT_MIN_MARGIN_PERCENT,
            (bool) ($data['force'] ?? false),
        );

        return response()->json([
            'success' => $result['ok'],
            'message' => $result['message'],
            'data' => $result['data'] ?? null,
        ], $result['status']);
    }

    /**
     * POST /api/promotions/{promotionId}/deactivate
     */
    public function deactivate(Request $request, string $promotionId): JsonResponse
    {
        $data = $request->validate([
            'integration_id' => 'required|integer|min:1',
            'native_ids' => 'required|array|min:1|max:100',
            'native_ids.*' => 'required|string|max:120',
        ]);

        $integration = Integration::query()->find((int) $data['integration_id']);
        if (! $integration) {
            return response()->json(['message' => 'Интеграция не найдена в текущем рабочем пространстве.'], 404);
        }

        $result = $this->promotions->deactivatePromotionProducts($integration, $promotionId, $data['native_ids']);

        return response()->json([
            'success' => $result['ok'],
            'message' => $result['message'],
            'data' => $result['data'] ?? null,
        ], $result['status']);
    }
}
