<?php

declare(strict_types=1);

namespace App\Services;

use App\Domains\Uzum\Api\ProductsApi as UzumProductsApi;
use App\Domains\Uzum\Api\UzumClient;
use App\Domains\Wildberries\Api\WildberriesRequest;
use App\Models\Integration;
use App\Models\Product;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Единый кросс-маркетплейсный сервис операционной очереди заказов FBS
 * (Wildberries, Ozon, Яндекс Маркет, Uzum Market).
 */
final class FbsOrdersService
{
    /**
     * @param  array{status?: ?string, search?: ?string, days?: int, limit?: int}  $filters
     * @return array<string, mixed>
     */
    public function listOrders(Integration $integration, array $filters = []): array
    {
        $marketplace = $this->normalizeMarketplace((string) $integration->marketplace);
        $currency = $marketplace === 'uzum' ? 'UZS' : 'RUB';
        $credentials = $integration->resolveCredentials();
        $days = max(1, min(30, (int) ($filters['days'] ?? 14)));
        $limit = max(1, min(100, (int) ($filters['limit'] ?? 50)));
        $statusFilter = trim((string) ($filters['status'] ?? 'all'));
        $search = mb_strtolower(trim((string) ($filters['search'] ?? '')));

        $result = match ($marketplace) {
            'uzum' => $this->fetchUzumOrders($credentials, $days, $limit),
            'wildberries' => $this->fetchWildberriesOrders($credentials, $days, $limit),
            'ozon' => $this->fetchOzonOrders($credentials, $days, $limit),
            'yandex_market' => $this->fetchYandexOrders($credentials, $days, $limit),
            default => [
                'items' => [],
                'warning' => 'Площадка не поддерживается модулем FBS.',
                'capabilities' => $this->defaultCapabilities(),
            ],
        };

        $allItems = $this->enrichOrderImages($integration->id, $result['items']);
        $counts = [
            'all' => count($allItems),
            'new' => 0,
            'packing' => 0,
            'ready_to_ship' => 0,
            'delivering' => 0,
            'delivered' => 0,
            'cancelled' => 0,
            'overdue' => 0,
        ];

        foreach ($allItems as $order) {
            $st = (string) ($order['status'] ?? 'new');
            if (array_key_exists($st, $counts)) {
                $counts[$st]++;
            }
            if (! empty($order['is_overdue'])) {
                $counts['overdue']++;
            }
        }

        $normalizedSearch = $this->normalizeSearch($search);
        $filtered = array_values(array_filter($allItems, function (array $order) use ($statusFilter, $normalizedSearch): bool {
            if ($statusFilter !== '' && $statusFilter !== 'all') {
                if ($statusFilter === 'overdue') {
                    if (empty($order['is_overdue'])) {
                        return false;
                    }
                } elseif (($order['status'] ?? '') !== $statusFilter) {
                    return false;
                }
            }

            if ($normalizedSearch !== '') {
                $parts = [
                    (string) ($order['external_id'] ?? ''),
                    (string) ($order['warehouse_name'] ?? ''),
                ];
                foreach ($order['items'] ?? [] as $item) {
                    $parts[] = (string) ($item['sku'] ?? '');
                    $parts[] = (string) ($item['name'] ?? '');
                }
                if (! str_contains($this->normalizeSearch(implode(' ', $parts)), $normalizedSearch)) {
                    return false;
                }
            }

            return true;
        }));

        return [
            'integration_id' => $integration->id,
            'integration_name' => $integration->name,
            'marketplace' => $marketplace,
            'currency' => $currency,
            'counts' => $counts,
            'capabilities' => $result['capabilities'],
            'warning' => $result['warning'],
            'items' => array_slice($filtered, 0, $limit),
            'updated_at' => now()->utc()->toIso8601String(),
        ];
    }

    /**
     * Подтверждение сборки FBS-заказа (где поддерживается официальным API).
     *
     * @return array{ok: bool, status: int, message: string, data?: mixed}
     */
    public function confirmOrder(Integration $integration, string $orderId): array
    {
        $marketplace = $this->normalizeMarketplace((string) $integration->marketplace);
        $credentials = $integration->resolveCredentials();

        if ($marketplace === 'uzum') {
            $apiKey = trim((string) ($credentials['api_key'] ?? ''));
            if ($apiKey === '') {
                return ['ok' => false, 'status' => 422, 'message' => 'Не найден API-ключ Uzum для интеграции.'];
            }
            $client = new UzumClient($apiKey);
            $res = $client->postWithResult('/v1/fbs/order/' . rawurlencode($orderId) . '/confirm', []);

            return [
                'ok' => $res['ok'],
                'status' => $res['ok'] ? 200 : max(400, $res['status']),
                'message' => $res['ok'] ? 'Заказ Uzum подтверждён к сборке.' : ($res['message'] ?? 'Не удалось подтвердить заказ Uzum.'),
                'data' => $res['data'],
            ];
        }

        return [
            'ok' => false,
            'status' => 422,
            'message' => 'Подтверждение сборки через эту кнопку поддерживается для Uzum. Для WB/Ozon/ЯМ используйте сборку в поставке.',
        ];
    }

    /**
     * Отмена FBS-заказа (WB, Uzum).
     *
     * @return array{ok: bool, status: int, message: string, data?: mixed}
     */
    public function cancelOrder(Integration $integration, string $orderId, ?string $reason = null): array
    {
        $marketplace = $this->normalizeMarketplace((string) $integration->marketplace);
        $credentials = $integration->resolveCredentials();

        if ($marketplace === 'uzum') {
            $apiKey = trim((string) ($credentials['api_key'] ?? ''));
            if ($apiKey === '') {
                return ['ok' => false, 'status' => 422, 'message' => 'Не найден API-ключ Uzum.'];
            }
            $client = new UzumClient($apiKey);
            $res = $client->postWithResult('/v1/fbs/order/' . rawurlencode($orderId) . '/cancel', []);

            return [
                'ok' => $res['ok'],
                'status' => $res['ok'] ? 200 : max(400, $res['status']),
                'message' => $res['ok'] ? 'Заказ Uzum отменён.' : ($res['message'] ?? 'Не удалось отменить заказ Uzum.'),
                'data' => $res['data'],
            ];
        }

        if ($marketplace === 'wildberries') {
            $apiKey = trim((string) ($credentials['api_key'] ?? ''));
            if ($apiKey === '' || ! ctype_digit($orderId)) {
                return ['ok' => false, 'status' => 422, 'message' => 'Некорректный ID заказа WB или отсутствует API-ключ.'];
            }
            try {
                $response = WildberriesRequest::authorize(
                    Http::acceptJson()->connectTimeout(4)->timeout(12),
                    $apiKey
                )->patch("https://marketplace-api.wildberries.ru/api/v3/orders/{$orderId}/cancel");

                if ($response->successful()) {
                    return ['ok' => true, 'status' => 200, 'message' => 'Сборочное задание WB отменено.'];
                }

                return [
                    'ok' => false,
                    'status' => max(400, $response->status()),
                    'message' => (string) ($response->json('message') ?? 'WB отклонил отмену задания (HTTP ' . $response->status() . ').'),
                ];
            } catch (\Throwable $e) {
                return ['ok' => false, 'status' => 502, 'message' => 'Ошибка связи с WB API: ' . $e->getMessage()];
            }
        }

        return [
            'ok' => false,
            'status' => 422,
            'message' => 'Прямая отмена заказа на этой площадке требует выбора причины в кабинете МП.',
        ];
    }

    /**
     * Получить бинарный файл этикетки/стикера (PDF/PNG).
     *
     * @return array{ok: bool, status: int, content_type?: string, filename?: string, body?: string, message?: string}
     */
    public function fetchLabel(Integration $integration, string $orderId): array
    {
        $marketplace = $this->normalizeMarketplace((string) $integration->marketplace);
        $credentials = $integration->resolveCredentials();

        if ($marketplace === 'uzum') {
            $apiKey = trim((string) ($credentials['api_key'] ?? ''));
            if ($apiKey === '') {
                return ['ok' => false, 'status' => 422, 'message' => 'Не найден API-ключ Uzum.'];
            }
            $client = new UzumClient($apiKey);
            $resp = $client->getRaw('/v1/fbs/order/' . rawurlencode($orderId) . '/labels/print', ['size' => 'LARGE']);
            if ($resp === null || ! $resp->successful()) {
                return [
                    'ok' => false,
                    'status' => $resp ? max(400, $resp->status()) : 502,
                    'message' => 'Uzum не вернул этикетку заказа (возможно, заказ ещё не подтверждён).',
                ];
            }

            $contentType = (string) ($resp->header('Content-Type') ?: 'application/pdf');
            $body = $resp->body();
            // Некоторые ответы Uzum отдают JSON с base64 document
            if (str_contains($contentType, 'application/json')) {
                $json = $resp->json();
                $b64 = $json['payload']['document'] ?? $json['document'] ?? null;
                if (is_string($b64) && $b64 !== '') {
                    $decoded = base64_decode($b64, true);
                    if ($decoded !== false) {
                        $body = $decoded;
                        $contentType = 'application/pdf';
                    }
                }
            }

            return [
                'ok' => true,
                'status' => 200,
                'content_type' => $contentType,
                'filename' => "uzum-label-{$orderId}.pdf",
                'body' => $body,
            ];
        }

        if ($marketplace === 'ozon') {
            $clientId = trim((string) ($credentials['client_id'] ?? ''));
            $apiKey = trim((string) ($credentials['api_key'] ?? ''));
            if ($clientId === '' || $apiKey === '') {
                return ['ok' => false, 'status' => 422, 'message' => 'Не найдены учётные данные Ozon.'];
            }
            try {
                $resp = Http::withHeaders([
                    'Client-Id' => $clientId,
                    'Api-Key' => $apiKey,
                ])->connectTimeout(4)->timeout(15)->post('https://api-seller.ozon.ru/v2/posting/fbs/package-label', [
                    'posting_number' => [$orderId],
                ]);
                if (! $resp->successful()) {
                    return [
                        'ok' => false,
                        'status' => max(400, $resp->status()),
                        'message' => (string) ($resp->json('message') ?? 'Ozon не вернул этикетку (отправление должно быть в статусе «Ожидает отгрузки»).'),
                    ];
                }

                return [
                    'ok' => true,
                    'status' => 200,
                    'content_type' => 'application/pdf',
                    'filename' => "ozon-label-{$orderId}.pdf",
                    'body' => $resp->body(),
                ];
            } catch (\Throwable $e) {
                return ['ok' => false, 'status' => 502, 'message' => 'Ошибка получения этикетки Ozon: ' . $e->getMessage()];
            }
        }

        if ($marketplace === 'wildberries') {
            $apiKey = trim((string) ($credentials['api_key'] ?? ''));
            if ($apiKey === '' || ! ctype_digit($orderId)) {
                return ['ok' => false, 'status' => 422, 'message' => 'Некорректный ID заказа WB или отсутствует API-ключ.'];
            }
            try {
                $resp = WildberriesRequest::authorize(
                    Http::acceptJson()->connectTimeout(4)->timeout(15),
                    $apiKey
                )->post('https://marketplace-api.wildberries.ru/api/v3/orders/stickers?type=png&width=58&height=40', [
                    'orders' => [(int) $orderId],
                ]);
                $file = $resp->json('stickers.0.file');
                if (! $resp->successful() || ! is_string($file) || $file === '') {
                    return [
                        'ok' => false,
                        'status' => max(400, $resp->status()),
                        'message' => 'WB не вернул стикер (задание должно находиться в поставке/сборке).',
                    ];
                }

                $binary = base64_decode($file, true);
                if ($binary === false) {
                    return ['ok' => false, 'status' => 502, 'message' => 'Не удалось декодировать стикер WB.'];
                }

                return [
                    'ok' => true,
                    'status' => 200,
                    'content_type' => 'image/png',
                    'filename' => "wb-sticker-{$orderId}.png",
                    'body' => $binary,
                ];
            } catch (\Throwable $e) {
                return ['ok' => false, 'status' => 502, 'message' => 'Ошибка получения стикера WB: ' . $e->getMessage()];
            }
        }

        if ($marketplace === 'yandex_market') {
            $token = trim((string) ($credentials['token'] ?? $credentials['api_key'] ?? ''));
            $campaignId = trim((string) ($credentials['campaign_id'] ?? ''));
            if ($token === '' || $campaignId === '') {
                return ['ok' => false, 'status' => 422, 'message' => 'Не найдены token или campaign_id Яндекс Маркета.'];
            }
            try {
                $resp = Http::withHeaders(['Api-Key' => $token])
                    ->connectTimeout(4)
                    ->timeout(15)
                    ->get("https://api.partner.market.yandex.ru/campaigns/{$campaignId}/orders/" . rawurlencode($orderId) . '/delivery/labels');
                if (! $resp->successful()) {
                    return [
                        'ok' => false,
                        'status' => max(400, $resp->status()),
                        'message' => 'Яндекс Маркет не вернул ярлык заказа.',
                    ];
                }

                return [
                    'ok' => true,
                    'status' => 200,
                    'content_type' => 'application/pdf',
                    'filename' => "ym-label-{$orderId}.pdf",
                    'body' => $resp->body(),
                ];
            } catch (\Throwable $e) {
                return ['ok' => false, 'status' => 502, 'message' => 'Ошибка получения ярлыка ЯМ: ' . $e->getMessage()];
            }
        }

        return ['ok' => false, 'status' => 422, 'message' => 'Печать этикеток не поддерживается для этой площадки.'];
    }

    /**
     * @param  array<string, mixed>  $credentials
     * @return array{items: array<int, array<string, mixed>>, warning: ?string, capabilities: array<string, bool>}
     */
    private function fetchUzumOrders(array $credentials, int $days, int $limit): array
    {
        $capabilities = ['can_confirm' => true, 'can_cancel' => true, 'can_print_label' => true];
        $apiKey = trim((string) ($credentials['api_key'] ?? ''));
        if ($apiKey === '') {
            return ['items' => [], 'warning' => 'Не настроен API-ключ Uzum для интеграции.', 'capabilities' => $capabilities];
        }

        $client = new UzumClient($apiKey);
        $shopId = (int) ($credentials['shop_id'] ?? 0);
        if ($shopId <= 0) {
            $shops = (new UzumProductsApi($client))->getShops();
            $shopId = (int) ($shops[0]['id'] ?? 0);
        }
        if ($shopId <= 0) {
            return ['items' => [], 'warning' => 'Не удалось определить shopId магазина Uzum.', 'capabilities' => $capabilities];
        }

        $dateFromMs = now()->subDays($days)->startOfDay()->getTimestampMs();
        $dateToMs = now()->endOfDay()->getTimestampMs();

        $statuses = ['CREATED', 'PACKING', 'PENDING_HANDOVER', 'DELIVERING', 'DELIVERED', 'CANCELED'];
        $items = [];
        $anySuccess = false;

        foreach ($statuses as $uzumStatus) {
            $response = $client->get('/v2/fbs/orders', [
                'shopIds' => $shopId,
                'status' => $uzumStatus,
                'dateFrom' => $dateFromMs,
                'dateTo' => $dateToMs,
                'size' => min(50, $limit),
                'page' => 0,
            ]);
            if ($response === null) {
                continue;
            }
            $anySuccess = true;
            $orders = $response['payload']['orders'] ?? $response['orders'] ?? $response['data'] ?? [];
            if (! is_array($orders)) {
                continue;
            }
            foreach ($orders as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $items[] = $this->mapUzumOrder($row, $uzumStatus);
            }
        }

        usort($items, static fn (array $a, array $b) => strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? '')));

        $warning = null;
        if (! $anySuccess) {
            $warning = 'Не удалось загрузить FBS-заказы из Uzum API. Проверьте, включена ли схема FBS/DBS в кабинете Uzum и права ключа.';
        } elseif ($items === []) {
            $warning = "За последние {$days} дн. нет FBS-заказов (если магазин работает только по FBO — очередь FBS пуста).";
        }

        return ['items' => $items, 'warning' => $warning, 'capabilities' => $capabilities];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function mapUzumOrder(array $row, string $fallbackStatus): array
    {
        $vendorStatus = strtoupper((string) ($row['status'] ?? $fallbackStatus));
        $status = match ($vendorStatus) {
            'CREATED' => 'new',
            'PACKING' => 'packing',
            'PENDING_HANDOVER', 'ACCEPTED_AT_DP' => 'ready_to_ship',
            'DELIVERING', 'DELIVERING_TO_CUSTOMER_PUDO' => 'delivering',
            'DELIVERED', 'COMPLETED' => 'delivered',
            'CANCELED', 'CANCELLED', 'RETURNED' => 'cancelled',
            default => 'new',
        };

        $createdAt = $this->parseTimestamp($row['dateCreated'] ?? $row['createdAt'] ?? null);
        $deadline = $this->parseTimestamp($row['acceptUntil'] ?? $row['deliverToPudoUntil'] ?? $row['deliveryDate'] ?? null);
        $isOverdue = $deadline !== null
            && in_array($status, ['new', 'packing', 'ready_to_ship'], true)
            && Carbon::parse($deadline)->isPast();

        $orderItems = [];
        $totalAmount = 0.0;
        $rawItems = is_array($row['orderItems'] ?? null) ? $row['orderItems'] : [];
        foreach ($rawItems as $item) {
            if (! is_array($item)) {
                continue;
            }
            $qty = max(1, (int) ($item['amount'] ?? $item['quantity'] ?? 1));
            $unitPrice = $this->extractMoney($item['price'] ?? 0);
            $totalAmount += $unitPrice * $qty;
            $orderItems[] = [
                'sku' => (string) ($item['skuTitle'] ?? $item['barcode'] ?? $item['skuId'] ?? $item['id'] ?? ''),
                'name' => (string) ($item['productTitle'] ?? $item['skuTitle'] ?? 'Товар Uzum'),
                'quantity' => $qty,
                'price' => round($unitPrice, 2),
                'image_url' => is_string($item['photoUrl'] ?? null) ? $item['photoUrl'] : null,
            ];
        }

        if ($totalAmount <= 0 && isset($row['price']) && is_numeric($row['price'])) {
            $totalAmount = (float) $row['price'];
        }

        return [
            'external_id' => (string) ($row['id'] ?? ''),
            'status' => $status,
            'vendor_status' => $vendorStatus,
            'created_at' => $createdAt,
            'shipment_deadline' => $deadline,
            'is_overdue' => $isOverdue,
            'warehouse_name' => (string) ($row['stock']['title'] ?? $row['scheme'] ?? 'FBS Uzum'),
            'total_amount' => round($totalAmount, 2),
            'currency' => 'UZS',
            'items' => $orderItems,
            'actions' => [
                'can_confirm' => $status === 'new',
                'can_cancel' => in_array($status, ['new', 'packing'], true),
                'can_print_label' => in_array($status, ['packing', 'ready_to_ship'], true),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $credentials
     * @return array{items: array<int, array<string, mixed>>, warning: ?string, capabilities: array<string, bool>}
     */
    private function fetchWildberriesOrders(array $credentials, int $days, int $limit): array
    {
        $capabilities = ['can_confirm' => false, 'can_cancel' => true, 'can_print_label' => true];
        $apiKey = trim((string) ($credentials['api_key'] ?? ''));
        if ($apiKey === '') {
            return ['items' => [], 'warning' => 'Не настроен API-ключ Wildberries.', 'capabilities' => $capabilities];
        }

        try {
            $client = Http::acceptJson()->connectTimeout(4)->timeout(12);
            $newResp = WildberriesRequest::authorize($client, $apiKey)
                ->get('https://marketplace-api.wildberries.ru/api/v3/orders/new');

            $dateFrom = now()->subDays($days)->timestamp;
            $recentResp = WildberriesRequest::authorize($client, $apiKey)
                ->get('https://marketplace-api.wildberries.ru/api/v3/orders', [
                    'limit' => min(100, $limit),
                    'next' => 0,
                    'dateFrom' => $dateFrom,
                ]);

            if (! $newResp->successful() && ! $recentResp->successful()) {
                return [
                    'items' => [],
                    'warning' => 'WB API не подтвердил доступ к FBS-заданиям. Проверьте права токена «Маркетплейс».',
                    'capabilities' => $capabilities,
                ];
            }

            $byId = [];
            foreach ((array) ($newResp->json('orders') ?? []) as $row) {
                if (is_array($row) && isset($row['id'])) {
                    $byId[(string) $row['id']] = $this->mapWbOrder($row, 'new');
                }
            }
            foreach ((array) ($recentResp->json('orders') ?? []) as $row) {
                if (is_array($row) && isset($row['id'])) {
                    $id = (string) $row['id'];
                    if (! isset($byId[$id])) {
                        $byId[$id] = $this->mapWbOrder($row, 'packing');
                    }
                }
            }

            $items = array_values($byId);
            usort($items, static fn (array $a, array $b) => strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? '')));

            return [
                'items' => $items,
                'warning' => $items === [] ? "За последние {$days} дн. нет FBS-заданий Wildberries." : null,
                'capabilities' => $capabilities,
            ];
        } catch (\Throwable $e) {
            Log::warning('FbsOrdersService WB error', ['error' => $e->getMessage()]);

            return [
                'items' => [],
                'warning' => 'Очередь FBS Wildberries временно недоступна.',
                'capabilities' => $capabilities,
            ];
        }
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function mapWbOrder(array $row, string $status): array
    {
        $priceKopecks = (float) ($row['convertedPrice'] ?? $row['price'] ?? 0);
        $priceRub = $priceKopecks > 0 ? round($priceKopecks / 100.0, 2) : 0.0;
        $createdAt = $this->parseTimestamp($row['createdAt'] ?? null);
        $sku = (string) ($row['article'] ?? $row['nmId'] ?? '');

        return [
            'external_id' => (string) ($row['id'] ?? ''),
            'status' => $status,
            'vendor_status' => $status === 'new' ? 'NEW' : 'CONFIRM',
            'created_at' => $createdAt,
            'shipment_deadline' => $this->parseTimestamp($row['sellerDate'] ?? null),
            'is_overdue' => false,
            'warehouse_name' => isset($row['warehouseId']) ? 'Склад WB #' . $row['warehouseId'] : 'FBS WB',
            'total_amount' => $priceRub,
            'currency' => 'RUB',
            'items' => [[
                'sku' => $sku,
                'name' => $sku !== '' ? "Артикул {$sku}" : 'Товар WB',
                'quantity' => 1,
                'price' => $priceRub,
                'image_url' => null,
            ]],
            'actions' => [
                'can_confirm' => false,
                'can_cancel' => $status === 'new',
                'can_print_label' => true,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $credentials
     * @return array{items: array<int, array<string, mixed>>, warning: ?string, capabilities: array<string, bool>}
     */
    private function fetchOzonOrders(array $credentials, int $days, int $limit): array
    {
        $capabilities = ['can_confirm' => false, 'can_cancel' => false, 'can_print_label' => true];
        $clientId = trim((string) ($credentials['client_id'] ?? ''));
        $apiKey = trim((string) ($credentials['api_key'] ?? ''));
        if ($clientId === '' || $apiKey === '') {
            return ['items' => [], 'warning' => 'Не настроены Client-Id / Api-Key Ozon.', 'capabilities' => $capabilities];
        }

        try {
            $resp = Http::acceptJson()
                ->withHeaders(['Client-Id' => $clientId, 'Api-Key' => $apiKey])
                ->connectTimeout(4)
                ->timeout(12)
                ->post('https://api-seller.ozon.ru/v4/posting/fbs/list', [
                    'dir' => 'DESC',
                    'filter' => [
                        'since' => now()->subDays($days)->utc()->toIso8601String(),
                        'to' => now()->utc()->toIso8601String(),
                    ],
                    'limit' => min(100, $limit),
                    'offset' => 0,
                    'with' => [
                        'analytics_data' => false,
                        'financial_data' => false,
                        'barcodes' => false,
                        'translit' => false,
                    ],
                ]);

            if (! $resp->successful()) {
                return [
                    'items' => [],
                    'warning' => 'Ozon не подтвердил доступ к FBS-отправлениям. Проверьте права API-ключа.',
                    'capabilities' => $capabilities,
                ];
            }

            $postings = $resp->json('result.postings') ?? $resp->json('postings') ?? [];
            $items = [];
            if (is_array($postings)) {
                foreach ($postings as $row) {
                    if (is_array($row)) {
                        $items[] = $this->mapOzonOrder($row);
                    }
                }
            }

            return [
                'items' => $items,
                'warning' => $items === [] ? "За последние {$days} дн. нет FBS-отправлений Ozon." : null,
                'capabilities' => $capabilities,
            ];
        } catch (\Throwable $e) {
            Log::warning('FbsOrdersService Ozon error', ['error' => $e->getMessage()]);

            return [
                'items' => [],
                'warning' => 'Очередь FBS Ozon временно недоступна.',
                'capabilities' => $capabilities,
            ];
        }
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function mapOzonOrder(array $row): array
    {
        $vendorStatus = strtolower((string) ($row['status'] ?? 'awaiting_packaging'));
        $status = match ($vendorStatus) {
            'awaiting_registration', 'acceptance_in_progress', 'awaiting_approve' => 'new',
            'awaiting_packaging' => 'packing',
            'awaiting_deliver' => 'ready_to_ship',
            'delivering', 'driver_pickup', 'arbitration' => 'delivering',
            'delivered' => 'delivered',
            'cancelled' => 'cancelled',
            default => 'packing',
        };

        $deadline = $this->parseTimestamp($row['shipment_date'] ?? null);
        $isOverdue = $deadline !== null
            && in_array($status, ['new', 'packing', 'ready_to_ship'], true)
            && Carbon::parse($deadline)->isPast();

        $orderItems = [];
        $totalAmount = 0.0;
        foreach ((array) ($row['products'] ?? []) as $item) {
            if (! is_array($item)) {
                continue;
            }
            $qty = max(1, (int) ($item['quantity'] ?? 1));
            $unitPrice = $this->extractMoney($item['price'] ?? 0);
            $totalAmount += $unitPrice * $qty;
            $orderItems[] = [
                'sku' => (string) ($item['offer_id'] ?? $item['sku'] ?? ''),
                'name' => (string) ($item['name'] ?? 'Товар Ozon'),
                'quantity' => $qty,
                'price' => round($unitPrice, 2),
                'image_url' => null,
            ];
        }

        return [
            'external_id' => (string) ($row['posting_number'] ?? ''),
            'status' => $status,
            'vendor_status' => $vendorStatus,
            'created_at' => $this->parseTimestamp($row['in_process_at'] ?? null),
            'shipment_deadline' => $deadline,
            'is_overdue' => $isOverdue,
            'warehouse_name' => (string) ($row['delivery_method']['warehouse'] ?? $row['delivery_method']['name'] ?? 'FBS Ozon'),
            'total_amount' => round($totalAmount, 2),
            'currency' => 'RUB',
            'items' => $orderItems,
            'actions' => [
                'can_confirm' => false,
                'can_cancel' => false,
                'can_print_label' => $status === 'ready_to_ship',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $credentials
     * @return array{items: array<int, array<string, mixed>>, warning: ?string, capabilities: array<string, bool>}
     */
    private function fetchYandexOrders(array $credentials, int $days, int $limit): array
    {
        $capabilities = ['can_confirm' => false, 'can_cancel' => false, 'can_print_label' => true];
        $token = trim((string) ($credentials['token'] ?? $credentials['api_key'] ?? ''));
        $campaignId = trim((string) ($credentials['campaign_id'] ?? ''));
        if ($token === '' || $campaignId === '') {
            return ['items' => [], 'warning' => 'Не настроены token / campaign_id Яндекс Маркета.', 'capabilities' => $capabilities];
        }

        try {
            $resp = Http::acceptJson()
                ->withHeaders(['Api-Key' => $token])
                ->connectTimeout(4)
                ->timeout(12)
                ->get("https://api.partner.market.yandex.ru/campaigns/{$campaignId}/orders", [
                    'fromDate' => now()->subDays($days)->format('d-m-Y'),
                    'toDate' => now()->format('d-m-Y'),
                    'pageSize' => min(50, $limit),
                ]);

            if (! $resp->successful()) {
                return [
                    'items' => [],
                    'warning' => 'Яндекс Маркет не подтвердил доступ к заказам кампании.',
                    'capabilities' => $capabilities,
                ];
            }

            $items = [];
            foreach ((array) ($resp->json('orders') ?? []) as $row) {
                if (is_array($row)) {
                    $items[] = $this->mapYandexOrder($row);
                }
            }

            return [
                'items' => $items,
                'warning' => $items === [] ? "За последние {$days} дн. нет заказов Яндекс Маркета." : null,
                'capabilities' => $capabilities,
            ];
        } catch (\Throwable $e) {
            Log::warning('FbsOrdersService YM error', ['error' => $e->getMessage()]);

            return [
                'items' => [],
                'warning' => 'Очередь заказов Яндекс Маркета временно недоступна.',
                'capabilities' => $capabilities,
            ];
        }
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function mapYandexOrder(array $row): array
    {
        $vendorStatus = strtoupper((string) ($row['status'] ?? 'PROCESSING'));
        $substatus = strtoupper((string) ($row['substatus'] ?? ''));
        $status = match ($vendorStatus) {
            'PROCESSING' => in_array($substatus, ['READY_TO_SHIP', 'SHIPPED'], true) ? 'ready_to_ship' : 'packing',
            'DELIVERY', 'PICKUP' => 'delivering',
            'DELIVERED' => 'delivered',
            'CANCELLED', 'RETURNED' => 'cancelled',
            default => 'new',
        };

        $orderItems = [];
        $totalAmount = 0.0;
        foreach ((array) ($row['items'] ?? []) as $item) {
            if (! is_array($item)) {
                continue;
            }
            $qty = max(1, (int) ($item['count'] ?? 1));
            $unitPrice = $this->extractMoney($item['price'] ?? 0);
            $totalAmount += $unitPrice * $qty;
            $orderItems[] = [
                'sku' => (string) ($item['offerId'] ?? $item['shopSku'] ?? ''),
                'name' => (string) ($item['offerName'] ?? 'Товар ЯМ'),
                'quantity' => $qty,
                'price' => round($unitPrice, 2),
                'image_url' => null,
            ];
        }

        return [
            'external_id' => (string) ($row['id'] ?? ''),
            'status' => $status,
            'vendor_status' => $substatus !== '' ? "{$vendorStatus}:{$substatus}" : $vendorStatus,
            'created_at' => $this->parseTimestamp($row['creationDate'] ?? null),
            'shipment_deadline' => $this->parseTimestamp($row['delivery']['shipments'][0]['shipmentDate'] ?? null),
            'is_overdue' => false,
            'warehouse_name' => 'Яндекс Маркет',
            'total_amount' => round($totalAmount > 0 ? $totalAmount : (float) ($row['buyerItemsTotal'] ?? 0), 2),
            'currency' => 'RUB',
            'items' => $orderItems,
            'actions' => [
                'can_confirm' => false,
                'can_cancel' => false,
                'can_print_label' => in_array($status, ['packing', 'ready_to_ship'], true),
            ],
        ];
    }

    private function parseTimestamp(mixed $raw): ?string
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        try {
            if (is_numeric($raw)) {
                $num = (float) $raw;
                if ($num > 1_000_000_000_000) {
                    return Carbon::createFromTimestampMs((int) $num, 'UTC')->toIso8601String();
                }

                return Carbon::createFromTimestamp((int) $num, 'UTC')->toIso8601String();
            }

            return Carbon::parse((string) $raw)->utc()->toIso8601String();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return array<string, bool>
     */
    private function defaultCapabilities(): array
    {
        return ['can_confirm' => false, 'can_cancel' => false, 'can_print_label' => false];
    }

    /**
     * Извлекает числовую сумму из скаляра, строки или Ozon v4 money-объекта {"amount": "31064", "currency": "RUB"}.
     */
    private function extractMoney(mixed $raw): float
    {
        if (is_array($raw)) {
            $raw = $raw['amount'] ?? $raw['value'] ?? $raw['price'] ?? 0;
        }
        if (is_string($raw)) {
            $raw = str_replace([' ', "\u{00A0}", ','], ['', '', '.'], trim($raw));
        }

        return is_numeric($raw) ? (float) $raw : 0.0;
    }

    /**
     * Подставляет миниатюры товаров из локальной таблицы products в позиции FBS-заказов.
     *
     * @param  array<int, array<string, mixed>>  $orders
     * @return array<int, array<string, mixed>>
     */
    private function enrichOrderImages(int $integrationId, array $orders): array
    {
        if ($orders === []) {
            return $orders;
        }

        $skus = [];
        foreach ($orders as $order) {
            foreach ((array) ($order['items'] ?? []) as $item) {
                $sku = trim((string) ($item['sku'] ?? ''));
                if ($sku !== '' && empty($item['image_url'])) {
                    $skus[$sku] = true;
                }
            }
        }

        if ($skus === []) {
            return $orders;
        }

        $skuList = array_keys($skus);
        $imageByKey = [];
        $products = Product::query()
            ->where('integration_id', $integrationId)
            ->where(static function ($q) use ($skuList): void {
                $q->whereIn('sku', $skuList)->orWhereIn('vendor_code', $skuList);
            })
            ->get(['sku', 'vendor_code', 'images']);

        foreach ($products as $product) {
            $images = is_array($product->images) ? $product->images : [];
            $first = null;
            if (isset($images[0])) {
                $first = is_string($images[0]) ? $images[0] : ($images[0]['url'] ?? $images[0]['src'] ?? null);
            }
            if (! is_string($first) || $first === '') {
                continue;
            }
            if ($product->sku) {
                $imageByKey[(string) $product->sku] = $first;
            }
            if ($product->vendor_code) {
                $imageByKey[(string) $product->vendor_code] = $first;
            }
        }

        if ($imageByKey === []) {
            return $orders;
        }

        foreach ($orders as &$order) {
            foreach ($order['items'] as &$item) {
                $sku = trim((string) ($item['sku'] ?? ''));
                if (empty($item['image_url']) && $sku !== '' && isset($imageByKey[$sku])) {
                    $item['image_url'] = $imageByKey[$sku];
                }
            }
            unset($item);
        }
        unset($order);

        return $orders;
    }

    private function normalizeSearch(string $value): string
    {
        return str_replace(['х', '×', 'ё'], ['x', 'x', 'е'], mb_strtolower(trim($value)));
    }

    private function normalizeMarketplace(string $marketplace): string
    {
        return match (strtolower(trim($marketplace))) {
            'yandex', 'yandex_market', 'ym' => 'yandex_market',
            default => strtolower(trim($marketplace)),
        };
    }
}
