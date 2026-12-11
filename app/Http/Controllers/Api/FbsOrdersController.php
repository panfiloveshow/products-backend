<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Integration;
use App\Services\FbsOrdersService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class FbsOrdersController extends Controller
{
    public function __construct(
        private readonly FbsOrdersService $fbsOrders,
    ) {}

    /**
     * GET /api/fbs-orders?integration_id=...&status=all&days=14&search=...
     */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'integration_id' => 'required|integer|min:1',
            'status' => 'nullable|string|in:all,new,packing,ready_to_ship,delivering,delivered,cancelled,overdue',
            'search' => 'nullable|string|max:120',
            'days' => 'nullable|integer|min:1|max:30',
            'limit' => 'nullable|integer|min:1|max:100',
        ]);

        $integration = Integration::query()->find((int) $data['integration_id']);
        if (! $integration) {
            return response()->json(['message' => 'Интеграция не найдена в текущем рабочем пространстве.'], 404);
        }

        return response()->json([
            'data' => $this->fbsOrders->listOrders($integration, $data),
        ]);
    }

    /**
     * POST /api/fbs-orders/{orderId}/confirm
     */
    public function confirm(Request $request, string $orderId): JsonResponse
    {
        $data = $request->validate([
            'integration_id' => 'required|integer|min:1',
            'supply_id' => 'nullable|string|max:120',
        ]);

        $integration = Integration::query()->find((int) $data['integration_id']);
        if (! $integration) {
            return response()->json(['message' => 'Интеграция не найдена в текущем рабочем пространстве.'], 404);
        }

        $result = $this->fbsOrders->confirmOrder($integration, $orderId, $data['supply_id'] ?? null);

        return response()->json([
            'success' => $result['ok'],
            'message' => $result['message'],
            'data' => $result['data'] ?? null,
        ], $result['status']);
    }

    /**
     * POST /api/fbs-orders/batch-confirm
     */
    public function batchConfirm(Request $request): JsonResponse
    {
        $data = $request->validate([
            'integration_id' => 'required|integer|min:1',
            'order_ids' => 'required|array|min:1|max:50',
            'order_ids.*' => 'required|string|max:120',
            'supply_id' => 'nullable|string|max:120',
        ]);

        $integration = Integration::query()->find((int) $data['integration_id']);
        if (! $integration) {
            return response()->json(['message' => 'Интеграция не найдена в текущем рабочем пространстве.'], 404);
        }

        $result = $this->fbsOrders->batchConfirmOrders($integration, $data['order_ids'], $data['supply_id'] ?? null);

        return response()->json([
            'success' => $result['ok'],
            'message' => $result['message'],
            'data' => $result['data'],
        ], $result['status']);
    }

    /**
     * GET /api/fbs-orders/cancel-reasons?integration_id=...&order_id=...
     */
    public function cancelReasons(Request $request): JsonResponse
    {
        $data = $request->validate([
            'integration_id' => 'required|integer|min:1',
            'order_id' => 'nullable|string|max:120',
        ]);

        $integration = Integration::query()->find((int) $data['integration_id']);
        if (! $integration) {
            return response()->json(['message' => 'Интеграция не найдена в текущем рабочем пространстве.'], 404);
        }

        $result = $this->fbsOrders->listCancelReasons($integration, $data['order_id'] ?? null);

        return response()->json([
            'success' => $result['ok'],
            'requires_reason' => $result['requires_reason'],
            'reasons' => $result['reasons'],
            'message' => $result['message'] ?? null,
        ], $result['status']);
    }

    /**
     * POST /api/fbs-orders/{orderId}/cancel
     */
    public function cancel(Request $request, string $orderId): JsonResponse
    {
        $data = $request->validate([
            'integration_id' => 'required|integer|min:1',
            'reason_id' => 'nullable|string|max:100',
            'reason' => 'nullable|string|max:250',
        ]);

        $integration = Integration::query()->find((int) $data['integration_id']);
        if (! $integration) {
            return response()->json(['message' => 'Интеграция не найдена в текущем рабочем пространстве.'], 404);
        }

        $result = $this->fbsOrders->cancelOrder($integration, $orderId, $data['reason'] ?? null, $data['reason_id'] ?? null);

        return response()->json([
            'success' => $result['ok'],
            'message' => $result['message'],
            'data' => $result['data'] ?? null,
        ], $result['status']);
    }

    /**
     * GET /api/fbs-orders/{orderId}/label?integration_id=...
     */
    public function label(Request $request, string $orderId): Response
    {
        $data = $request->validate([
            'integration_id' => 'required|integer|min:1',
        ]);

        $integration = Integration::query()->find((int) $data['integration_id']);
        if (! $integration) {
            return response()->json(['message' => 'Интеграция не найдена в текущем рабочем пространстве.'], 404);
        }

        $result = $this->fbsOrders->fetchLabel($integration, $orderId);
        if (! $result['ok']) {
            return response()->json([
                'message' => $result['message'] ?? 'Не удалось получить этикетку.',
            ], $result['status']);
        }

        return response($result['body'] ?? '', 200, [
            'Content-Type' => $result['content_type'] ?? 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . ($result['filename'] ?? 'label.pdf') . '"',
        ]);
    }

    /**
     * POST /api/fbs-orders/labels/batch
     */
    public function batchLabels(Request $request): Response
    {
        $data = $request->validate([
            'integration_id' => 'required|integer|min:1',
            'order_ids' => 'required|array|min:1|max:50',
            'order_ids.*' => 'required|string|max:120',
        ]);

        $integration = Integration::query()->find((int) $data['integration_id']);
        if (! $integration) {
            return response()->json(['message' => 'Интеграция не найдена в текущем рабочем пространстве.'], 404);
        }

        $result = $this->fbsOrders->fetchBatchLabels($integration, $data['order_ids']);
        if (! $result['ok']) {
            return response()->json([
                'message' => $result['message'] ?? 'Не удалось выгрузить пакет этикеток.',
            ], $result['status']);
        }

        return response($result['body'] ?? '', 200, [
            'Content-Type' => $result['content_type'] ?? 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . ($result['filename'] ?? 'labels.pdf') . '"',
        ]);
    }

    /**
     * GET /api/fbs-orders/supplies?integration_id=...
     */
    public function listSupplies(Request $request): JsonResponse
    {
        $data = $request->validate([
            'integration_id' => 'required|integer|min:1',
        ]);

        $integration = Integration::query()->find((int) $data['integration_id']);
        if (! $integration) {
            return response()->json(['message' => 'Интеграция не найдена в текущем рабочем пространстве.'], 404);
        }

        $result = $this->fbsOrders->listWbSupplies($integration);

        return response()->json([
            'success' => $result['ok'],
            'items' => $result['items'],
            'message' => $result['message'] ?? null,
        ], $result['status']);
    }

    /**
     * POST /api/fbs-orders/supplies
     */
    public function createSupply(Request $request): JsonResponse
    {
        $data = $request->validate([
            'integration_id' => 'required|integer|min:1',
            'name' => 'nullable|string|max:120',
        ]);

        $integration = Integration::query()->find((int) $data['integration_id']);
        if (! $integration) {
            return response()->json(['message' => 'Интеграция не найдена в текущем рабочем пространстве.'], 404);
        }

        $result = $this->fbsOrders->createWbSupply($integration, $data['name'] ?? null);

        return response()->json([
            'success' => $result['ok'],
            'message' => $result['message'],
            'data' => $result['data'] ?? null,
        ], $result['status']);
    }

    /**
     * POST /api/fbs-orders/supplies/{supplyId}/deliver
     */
    public function deliverSupply(Request $request, string $supplyId): JsonResponse
    {
        $data = $request->validate([
            'integration_id' => 'required|integer|min:1',
        ]);

        $integration = Integration::query()->find((int) $data['integration_id']);
        if (! $integration) {
            return response()->json(['message' => 'Интеграция не найдена в текущем рабочем пространстве.'], 404);
        }

        $result = $this->fbsOrders->deliverWbSupply($integration, $supplyId);

        return response()->json([
            'success' => $result['ok'],
            'message' => $result['message'],
        ], $result['status']);
    }
}
