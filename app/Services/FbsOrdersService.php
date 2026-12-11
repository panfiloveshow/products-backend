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
     * Подтверждение / сборка FBS-заказа (Uzum, Ozon, Wildberries, Яндекс Маркет).
     *
     * @return array{ok: bool, status: int, message: string, data?: mixed}
     */
    public function confirmOrder(Integration $integration, string $orderId, ?string $supplyId = null): array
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

        if ($marketplace === 'ozon') {
            return $this->shipOzonOrder($credentials, $orderId);
        }

        if ($marketplace === 'wildberries') {
            return $this->assembleWbOrder($credentials, $orderId, $supplyId);
        }

        if ($marketplace === 'yandex_market') {
            return $this->markYandexOrderReady($credentials, $orderId);
        }

        return [
            'ok' => false,
            'status' => 422,
            'message' => 'Подтверждение сборки не поддерживается для этой площадки.',
        ];
    }

    /**
     * Массовая сборка / подтверждение выбранных FBS-заказов.
     *
     * @param  array<int, string>  $orderIds
     * @return array{ok: bool, status: int, message: string, data: array<string, mixed>}
     */
    public function batchConfirmOrders(Integration $integration, array $orderIds, ?string $supplyId = null): array
    {
        $uniqueIds = array_values(array_unique(array_filter(array_map(static fn ($id) => trim((string) $id), $orderIds))));
        if ($uniqueIds === []) {
            return [
                'ok' => false,
                'status' => 422,
                'message' => 'Не выбрано ни одного заказа для сборки.',
                'data' => ['succeeded' => [], 'failed' => []],
            ];
        }

        $marketplace = $this->normalizeMarketplace((string) $integration->marketplace);
        $credentials = $integration->resolveCredentials();

        if ($marketplace === 'wildberries') {
            $apiKey = trim((string) ($credentials['api_key'] ?? ''));
            if ($apiKey === '') {
                return [
                    'ok' => false,
                    'status' => 422,
                    'message' => 'Не найден API-ключ Wildberries.',
                    'data' => ['succeeded' => [], 'failed' => []],
                ];
            }

            $numericIds = [];
            $failed = [];
            foreach ($uniqueIds as $id) {
                if (ctype_digit($id)) {
                    $numericIds[] = (int) $id;
                } else {
                    $failed[] = ['order_id' => $id, 'message' => 'Некорректный ID задания WB.'];
                }
            }
            if ($numericIds === []) {
                return [
                    'ok' => false,
                    'status' => 422,
                    'message' => 'Нет корректных ID заданий WB для добавления в поставку.',
                    'data' => ['succeeded' => [], 'failed' => $failed],
                ];
            }

            $resolvedSupply = $this->resolveOrCreateWbSupply($apiKey, $supplyId);
            if (! $resolvedSupply['ok']) {
                return [
                    'ok' => false,
                    'status' => $resolvedSupply['status'],
                    'message' => $resolvedSupply['message'],
                    'data' => ['succeeded' => [], 'failed' => $failed],
                ];
            }

            $targetSupplyId = (string) $resolvedSupply['supply_id'];
            try {
                $resp = WildberriesRequest::authorize(
                    Http::acceptJson()->connectTimeout(4)->timeout(15),
                    $apiKey
                )->patch('https://marketplace-api.wildberries.ru/api/marketplace/v3/supplies/' . rawurlencode($targetSupplyId) . '/orders', [
                    'orders' => $numericIds,
                ]);

                if ($resp->successful()) {
                    $succeeded = array_map(static fn (int $id) => (string) $id, $numericIds);

                    return [
                        'ok' => true,
                        'status' => 200,
                        'message' => sprintf('В поставку %s добавлено заданий: %d.', $targetSupplyId, count($succeeded)),
                        'data' => [
                            'supply_id' => $targetSupplyId,
                            'succeeded' => $succeeded,
                            'failed' => $failed,
                        ],
                    ];
                }

                return [
                    'ok' => false,
                    'status' => max(400, $resp->status()),
                    'message' => (string) ($resp->json('message') ?? 'WB отклонил массовое добавление заданий в поставку.'),
                    'data' => ['supply_id' => $targetSupplyId, 'succeeded' => [], 'failed' => $failed],
                ];
            } catch (\Throwable $e) {
                return [
                    'ok' => false,
                    'status' => 502,
                    'message' => 'Ошибка связи с WB API: ' . $e->getMessage(),
                    'data' => ['supply_id' => $targetSupplyId, 'succeeded' => [], 'failed' => $failed],
                ];
            }
        }

        $succeeded = [];
        $failed = [];
        foreach ($uniqueIds as $id) {
            $res = $this->confirmOrder($integration, $id, $supplyId);
            if ($res['ok']) {
                $succeeded[] = $id;
            } else {
                $failed[] = ['order_id' => $id, 'message' => $res['message']];
            }
        }

        $ok = count($succeeded) > 0;
        $message = $ok
            ? (count($failed) > 0
                ? sprintf('Собрано заказов: %d, с ошибками: %d.', count($succeeded), count($failed))
                : sprintf('Успешно собрано заказов: %d.', count($succeeded)))
            : ($failed[0]['message'] ?? 'Не удалось собрать выбранные заказы.');

        return [
            'ok' => $ok,
            'status' => $ok ? 200 : 422,
            'message' => $message,
            'data' => ['succeeded' => $succeeded, 'failed' => $failed],
        ];
    }

    /**
     * Список допустимых причин отмены FBS-заказа (Ozon / Яндекс Маркет).
     *
     * @return array{ok: bool, status: int, requires_reason: bool, reasons: array<int, array{id: string, title: string}>, message?: string}
     */
    public function listCancelReasons(Integration $integration, ?string $orderId = null): array
    {
        $marketplace = $this->normalizeMarketplace((string) $integration->marketplace);
        $credentials = $integration->resolveCredentials();

        if ($marketplace === 'yandex_market') {
            return [
                'ok' => true,
                'status' => 200,
                'requires_reason' => true,
                'reasons' => [
                    ['id' => 'SHOP_FAILED', 'title' => 'Магазин не может выполнить заказ (нет товара / ошибка)'],
                    ['id' => 'REPLACING_ORDER', 'title' => 'Покупатель попросил заменить заказ'],
                    ['id' => 'USER_CHANGED_MIND', 'title' => 'Покупатель передумал'],
                    ['id' => 'USER_UNREACHABLE', 'title' => 'Не удалось связаться с покупателем'],
                ],
            ];
        }

        if ($marketplace !== 'ozon') {
            return [
                'ok' => true,
                'status' => 200,
                'requires_reason' => false,
                'reasons' => [],
            ];
        }

        $clientId = trim((string) ($credentials['client_id'] ?? ''));
        $apiKey = trim((string) ($credentials['api_key'] ?? ''));
        if ($clientId === '' || $apiKey === '') {
            return [
                'ok' => false,
                'status' => 422,
                'requires_reason' => true,
                'reasons' => [],
                'message' => 'Не настроены Client-Id / Api-Key Ozon.',
            ];
        }

        try {
            $client = Http::acceptJson()
                ->withHeaders(['Client-Id' => $clientId, 'Api-Key' => $apiKey])
                ->connectTimeout(4)
                ->timeout(12);

            $allowedByPosting = null;
            if ($orderId !== null && trim($orderId) !== '') {
                $specific = $client->post('https://api-seller.ozon.ru/v1/posting/fbs/cancel-reason', [
                    'related_posting_numbers' => [trim($orderId)],
                ]);
                if ($specific->successful()) {
                    $postings = $specific->json('Result') ?? $specific->json('result') ?? [];
                    if (is_array($postings) && isset($postings[0]['reasons']) && is_array($postings[0]['reasons'])) {
                        $allowedByPosting = [];
                        foreach ($postings[0]['reasons'] as $row) {
                            if (is_array($row) && isset($row['id'], $row['title'])) {
                                $allowedByPosting[(string) $row['id']] = [
                                    'id' => (string) $row['id'],
                                    'title' => (string) $row['title'],
                                ];
                            }
                        }
                    }
                }
            }

            $global = $client->withBody('{}', 'application/json')->post('https://api-seller.ozon.ru/v2/posting/fbs/cancel-reason/list');
            $reasons = [];
            if ($global->successful()) {
                foreach ((array) ($global->json('result') ?? []) as $row) {
                    if (! is_array($row) || ! isset($row['id'], $row['title'])) {
                        continue;
                    }
                    if (($row['is_available_for_cancellation'] ?? true) === false) {
                        continue;
                    }
                    $id = (string) $row['id'];
                    if ($allowedByPosting !== null && $allowedByPosting !== [] && ! isset($allowedByPosting[$id])) {
                        continue;
                    }
                    $reasons[$id] = [
                        'id' => $id,
                        'title' => (string) $row['title'],
                    ];
                }
            }

            if ($reasons === [] && $allowedByPosting !== null) {
                $reasons = $allowedByPosting;
            }

            return [
                'ok' => true,
                'status' => 200,
                'requires_reason' => true,
                'reasons' => array_values($reasons),
            ];
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'status' => 502,
                'requires_reason' => true,
                'reasons' => [],
                'message' => 'Не удалось загрузить причины отмены Ozon: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Отмена FBS-заказа (WB, Uzum, Ozon, Яндекс Маркет).
     *
     * @return array{ok: bool, status: int, message: string, data?: mixed}
     */
    public function cancelOrder(Integration $integration, string $orderId, ?string $reason = null, ?string $reasonId = null): array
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

        if ($marketplace === 'ozon') {
            $clientId = trim((string) ($credentials['client_id'] ?? ''));
            $apiKey = trim((string) ($credentials['api_key'] ?? ''));
            if ($clientId === '' || $apiKey === '') {
                return ['ok' => false, 'status' => 422, 'message' => 'Не настроены Client-Id / Api-Key Ozon.'];
            }
            $parsedReasonId = $reasonId !== null && ctype_digit(trim($reasonId)) ? (int) trim($reasonId) : 0;
            if ($parsedReasonId <= 0) {
                return ['ok' => false, 'status' => 422, 'message' => 'Выберите официальную причину отмены Ozon (cancel_reason_id).'];
            }
            try {
                $resp = Http::acceptJson()
                    ->withHeaders(['Client-Id' => $clientId, 'Api-Key' => $apiKey])
                    ->connectTimeout(4)
                    ->timeout(15)
                    ->post('https://api-seller.ozon.ru/v2/posting/fbs/cancel', [
                        'posting_number' => $orderId,
                        'cancel_reason_id' => $parsedReasonId,
                        'cancel_reason_message' => trim((string) ($reason ?? '')) !== '' ? trim((string) $reason) : 'Отмена отправления продавцом из Sellico',
                    ]);

                if ($resp->successful() && $resp->json('result') !== false) {
                    return ['ok' => true, 'status' => 200, 'message' => "Отправление Ozon {$orderId} отменено."];
                }

                return [
                    'ok' => false,
                    'status' => max(400, $resp->status() === 200 ? 422 : $resp->status()),
                    'message' => (string) ($resp->json('message') ?? 'Ozon отклонил отмену отправления.'),
                ];
            } catch (\Throwable $e) {
                return ['ok' => false, 'status' => 502, 'message' => 'Ошибка отмены отправления Ozon: ' . $e->getMessage()];
            }
        }

        if ($marketplace === 'yandex_market') {
            $token = trim((string) ($credentials['token'] ?? $credentials['api_key'] ?? ''));
            $campaignId = trim((string) ($credentials['campaign_id'] ?? ''));
            if ($token === '' || $campaignId === '') {
                return ['ok' => false, 'status' => 422, 'message' => 'Не настроены token / campaign_id Яндекс Маркета.'];
            }
            $allowedSubstatuses = ['SHOP_FAILED', 'REPLACING_ORDER', 'USER_CHANGED_MIND', 'USER_UNREACHABLE'];
            $substatus = strtoupper(trim((string) ($reasonId ?? 'SHOP_FAILED')));
            if (! in_array($substatus, $allowedSubstatuses, true)) {
                $substatus = 'SHOP_FAILED';
            }
            try {
                $resp = Http::acceptJson()
                    ->withHeaders(['Api-Key' => $token])
                    ->connectTimeout(4)
                    ->timeout(15)
                    ->put("https://api.partner.market.yandex.ru/campaigns/{$campaignId}/orders/" . rawurlencode($orderId) . '/status', [
                        'order' => [
                            'status' => 'CANCELLED',
                            'substatus' => $substatus,
                        ],
                    ]);

                if ($resp->successful()) {
                    return ['ok' => true, 'status' => 200, 'message' => "Заказ Яндекс Маркета #{$orderId} отменён."];
                }

                return [
                    'ok' => false,
                    'status' => max(400, $resp->status()),
                    'message' => (string) ($resp->json('errors.0.message') ?? $resp->json('message') ?? 'Яндекс Маркет отклонил отмену заказа.'),
                ];
            } catch (\Throwable $e) {
                return ['ok' => false, 'status' => 502, 'message' => 'Ошибка отмены заказа ЯМ: ' . $e->getMessage()];
            }
        }

        return [
            'ok' => false,
            'status' => 422,
            'message' => 'Прямая отмена заказа не поддерживается для этой площадки.',
        ];
    }

    /**
     * Массовая выгрузка этикеток (PDF для Ozon или ZIP-архив для нескольких заказов WB/Uzum/ЯМ).
     *
     * @param  array<int, string>  $orderIds
     * @return array{ok: bool, status: int, content_type?: string, filename?: string, body?: string, message?: string}
     */
    public function fetchBatchLabels(Integration $integration, array $orderIds): array
    {
        $uniqueIds = array_values(array_unique(array_filter(array_map(static fn ($id) => trim((string) $id), $orderIds))));
        if ($uniqueIds === []) {
            return ['ok' => false, 'status' => 422, 'message' => 'Не выбрано ни одного заказа для печати этикеток.'];
        }
        if (count($uniqueIds) === 1) {
            return $this->fetchLabel($integration, $uniqueIds[0]);
        }

        $marketplace = $this->normalizeMarketplace((string) $integration->marketplace);
        $credentials = $integration->resolveCredentials();

        if ($marketplace === 'ozon') {
            $clientId = trim((string) ($credentials['client_id'] ?? ''));
            $apiKey = trim((string) ($credentials['api_key'] ?? ''));
            if ($clientId === '' || $apiKey === '') {
                return ['ok' => false, 'status' => 422, 'message' => 'Не найдены учётные данные Ozon.'];
            }
            try {
                $resp = Http::withHeaders(['Client-Id' => $clientId, 'Api-Key' => $apiKey])
                    ->connectTimeout(4)
                    ->timeout(25)
                    ->post('https://api-seller.ozon.ru/v2/posting/fbs/package-label', [
                        'posting_number' => array_slice($uniqueIds, 0, 20),
                    ]);
                if (! $resp->successful()) {
                    return [
                        'ok' => false,
                        'status' => max(400, $resp->status()),
                        'message' => (string) ($resp->json('message') ?? 'Ozon не вернул пакет этикеток (отправления должны быть в статусе «К отгрузке»).'),
                    ];
                }

                return [
                    'ok' => true,
                    'status' => 200,
                    'content_type' => 'application/pdf',
                    'filename' => 'ozon-labels-' . now()->format('Ymd-His') . '.pdf',
                    'body' => $resp->body(),
                ];
            } catch (\Throwable $e) {
                return ['ok' => false, 'status' => 502, 'message' => 'Ошибка пакетной выгрузки этикеток Ozon: ' . $e->getMessage()];
            }
        }

        if (! class_exists(\ZipArchive::class)) {
            return ['ok' => false, 'status' => 500, 'message' => 'Пакетная выгрузка ZIP недоступна на сервере — скачайте этикетки по одной.'];
        }

        $files = [];
        if ($marketplace === 'wildberries') {
            $apiKey = trim((string) ($credentials['api_key'] ?? ''));
            $numericIds = array_values(array_map('intval', array_filter($uniqueIds, 'ctype_digit')));
            if ($apiKey === '' || $numericIds === []) {
                return ['ok' => false, 'status' => 422, 'message' => 'Нет корректных ID заданий WB или отсутствует API-ключ.'];
            }
            try {
                $resp = WildberriesRequest::authorize(
                    Http::acceptJson()->connectTimeout(4)->timeout(20),
                    $apiKey
                )->post('https://marketplace-api.wildberries.ru/api/v3/orders/stickers?type=png&width=58&height=40', [
                    'orders' => array_slice($numericIds, 0, 50),
                ]);
                if ($resp->successful()) {
                    foreach ((array) ($resp->json('stickers') ?? []) as $sticker) {
                        $file = $sticker['file'] ?? null;
                        $oid = (string) ($sticker['orderId'] ?? uniqid());
                        if (is_string($file) && $file !== '') {
                            $bin = base64_decode($file, true);
                            if ($bin !== false) {
                                $files["wb-sticker-{$oid}.png"] = $bin;
                            }
                        }
                    }
                }
            } catch (\Throwable $e) {
                return ['ok' => false, 'status' => 502, 'message' => 'Ошибка получения стикеров WB: ' . $e->getMessage()];
            }
        } else {
            foreach (array_slice($uniqueIds, 0, 20) as $oid) {
                $single = $this->fetchLabel($integration, $oid);
                if ($single['ok'] && ! empty($single['body'])) {
                    $files[$single['filename'] ?? "label-{$oid}.pdf"] = (string) $single['body'];
                }
            }
        }

        if ($files === []) {
            return ['ok' => false, 'status' => 422, 'message' => 'Площадка не вернула этикетки для выбранных заказов.'];
        }

        $tmpPath = tempnam(sys_get_temp_dir(), 'fbs_labels_');
        if ($tmpPath === false) {
            return ['ok' => false, 'status' => 500, 'message' => 'Не удалось подготовить архив этикеток.'];
        }
        $zip = new \ZipArchive;
        if ($zip->open($tmpPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            @unlink($tmpPath);

            return ['ok' => false, 'status' => 500, 'message' => 'Не удалось создать ZIP-архив этикеток.'];
        }
        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();
        $binary = (string) file_get_contents($tmpPath);
        @unlink($tmpPath);

        return [
            'ok' => true,
            'status' => 200,
            'content_type' => 'application/zip',
            'filename' => "{$marketplace}-labels-" . now()->format('Ymd-His') . '.zip',
            'body' => $binary,
        ];
    }

    /**
     * Список поставок Wildberries FBS (открытые и недавние).
     *
     * @return array{ok: bool, status: int, items: array<int, array<string, mixed>>, message?: string}
     */
    public function listWbSupplies(Integration $integration): array
    {
        if ($this->normalizeMarketplace((string) $integration->marketplace) !== 'wildberries') {
            return ['ok' => false, 'status' => 422, 'items' => [], 'message' => 'Управление поставками FBS доступно только для Wildberries.'];
        }
        $credentials = $integration->resolveCredentials();
        $apiKey = trim((string) ($credentials['api_key'] ?? ''));
        if ($apiKey === '') {
            return ['ok' => false, 'status' => 422, 'items' => [], 'message' => 'Не настроен API-ключ Wildberries.'];
        }

        try {
            $resp = WildberriesRequest::authorize(
                Http::acceptJson()->connectTimeout(4)->timeout(12),
                $apiKey
            )->get('https://marketplace-api.wildberries.ru/api/v3/supplies', [
                'limit' => 100,
                'next' => 0,
            ]);

            if (! $resp->successful()) {
                return ['ok' => false, 'status' => max(400, $resp->status()), 'items' => [], 'message' => 'WB API не вернул список поставок.'];
            }

            $items = [];
            foreach ((array) ($resp->json('supplies') ?? []) as $row) {
                if (! is_array($row) || empty($row['id'])) {
                    continue;
                }
                $items[] = [
                    'id' => (string) $row['id'],
                    'name' => (string) ($row['name'] ?? $row['id']),
                    'done' => (bool) ($row['done'] ?? false),
                    'created_at' => $this->parseTimestamp($row['createdAt'] ?? null),
                    'closed_at' => $this->parseTimestamp($row['closedAt'] ?? null),
                ];
            }

            usort($items, static fn (array $a, array $b) => [$a['done'] ? 1 : 0, (string) ($b['created_at'] ?? '')] <=> [$b['done'] ? 1 : 0, (string) ($a['created_at'] ?? '')]);

            return ['ok' => true, 'status' => 200, 'items' => array_slice($items, 0, 30)];
        } catch (\Throwable $e) {
            return ['ok' => false, 'status' => 502, 'items' => [], 'message' => 'Ошибка загрузки поставок WB: ' . $e->getMessage()];
        }
    }

    /**
     * Создать новую открытую поставку Wildberries FBS.
     *
     * @return array{ok: bool, status: int, message: string, data?: array<string, mixed>}
     */
    public function createWbSupply(Integration $integration, ?string $name = null): array
    {
        if ($this->normalizeMarketplace((string) $integration->marketplace) !== 'wildberries') {
            return ['ok' => false, 'status' => 422, 'message' => 'Создание поставок FBS доступно только для Wildberries.'];
        }
        $credentials = $integration->resolveCredentials();
        $apiKey = trim((string) ($credentials['api_key'] ?? ''));
        if ($apiKey === '') {
            return ['ok' => false, 'status' => 422, 'message' => 'Не настроен API-ключ Wildberries.'];
        }

        $supplyName = trim((string) ($name ?? '')) !== '' ? trim((string) $name) : ('Sellico FBS ' . now()->format('d.m H:i'));
        try {
            $resp = WildberriesRequest::authorize(
                Http::acceptJson()->connectTimeout(4)->timeout(12),
                $apiKey
            )->post('https://marketplace-api.wildberries.ru/api/v3/supplies', [
                'name' => $supplyName,
            ]);

            $id = (string) ($resp->json('id') ?? '');
            if ($resp->successful() && $id !== '') {
                return [
                    'ok' => true,
                    'status' => 201,
                    'message' => "Создана поставка {$id}.",
                    'data' => ['id' => $id, 'name' => $supplyName, 'done' => false, 'created_at' => now()->utc()->toIso8601String()],
                ];
            }

            return ['ok' => false, 'status' => max(400, $resp->status()), 'message' => (string) ($resp->json('message') ?? 'Не удалось создать поставку WB.')];
        } catch (\Throwable $e) {
            return ['ok' => false, 'status' => 502, 'message' => 'Ошибка создания поставки WB: ' . $e->getMessage()];
        }
    }

    /**
     * Передать поставку Wildberries FBS в доставку.
     *
     * @return array{ok: bool, status: int, message: string}
     */
    public function deliverWbSupply(Integration $integration, string $supplyId): array
    {
        if ($this->normalizeMarketplace((string) $integration->marketplace) !== 'wildberries') {
            return ['ok' => false, 'status' => 422, 'message' => 'Передача поставки в доставку доступна только для Wildberries.'];
        }
        $credentials = $integration->resolveCredentials();
        $apiKey = trim((string) ($credentials['api_key'] ?? ''));
        if ($apiKey === '' || trim($supplyId) === '') {
            return ['ok' => false, 'status' => 422, 'message' => 'Укажите ID поставки и API-ключ Wildberries.'];
        }

        try {
            $resp = WildberriesRequest::authorize(
                Http::acceptJson()->connectTimeout(4)->timeout(15),
                $apiKey
            )->patch('https://marketplace-api.wildberries.ru/api/v3/supplies/' . rawurlencode(trim($supplyId)) . '/deliver');

            if ($resp->successful()) {
                return ['ok' => true, 'status' => 200, 'message' => "Поставка {$supplyId} передана в доставку."];
            }

            return [
                'ok' => false,
                'status' => max(400, $resp->status()),
                'message' => (string) ($resp->json('message') ?? 'WB отклонил передачу поставки в доставку (проверьте, что в поставке есть заказы).'),
            ];
        } catch (\Throwable $e) {
            return ['ok' => false, 'status' => 502, 'message' => 'Ошибка передачи поставки WB: ' . $e->getMessage()];
        }
    }

    /**
     * Сборка отправления Ozon (POST /v4/posting/fbs/ship).
     *
     * @param  array<string, mixed>  $credentials
     * @return array{ok: bool, status: int, message: string, data?: mixed}
     */
    private function shipOzonOrder(array $credentials, string $orderId): array
    {
        $clientId = trim((string) ($credentials['client_id'] ?? ''));
        $apiKey = trim((string) ($credentials['api_key'] ?? ''));
        if ($clientId === '' || $apiKey === '') {
            return ['ok' => false, 'status' => 422, 'message' => 'Не настроены Client-Id / Api-Key Ozon.'];
        }

        try {
            $client = Http::acceptJson()
                ->withHeaders(['Client-Id' => $clientId, 'Api-Key' => $apiKey])
                ->connectTimeout(4)
                ->timeout(15);

            $getResp = $client->post('https://api-seller.ozon.ru/v3/posting/fbs/get', [
                'posting_number' => $orderId,
                'with' => ['analytics_data' => false, 'barcodes' => false, 'financial_data' => false, 'legal_info' => false, 'product_exemplars' => false, 'related_postings' => false, 'translit' => false],
            ]);

            $posting = $getResp->json('result');
            if (! $getResp->successful() || ! is_array($posting)) {
                return ['ok' => false, 'status' => max(400, $getResp->status()), 'message' => (string) ($getResp->json('message') ?? 'Не удалось получить состав отправления Ozon.')];
            }

            if (! empty($posting['is_multibox'])) {
                return ['ok' => false, 'status' => 422, 'message' => 'Отправление является мультикоробом — соберите его в кабинете Ozon.'];
            }

            $requirements = is_array($posting['requirements'] ?? null) ? $posting['requirements'] : [];
            if (! empty($requirements['products_requiring_mandatory_mark']) || ! empty($requirements['products_requiring_imei'])) {
                return ['ok' => false, 'status' => 422, 'message' => 'Для отправления требуется маркировка «Честный ЗНАК» или IMEI — соберите его в кабинете Ozon.'];
            }

            $products = [];
            foreach ((array) ($posting['products'] ?? []) as $item) {
                if (! is_array($item) || empty($item['sku'])) {
                    continue;
                }
                $products[] = [
                    'product_id' => (int) $item['sku'],
                    'quantity' => max(1, (int) ($item['quantity'] ?? 1)),
                ];
            }
            if ($products === []) {
                return ['ok' => false, 'status' => 422, 'message' => 'В отправлении Ozon не найдены товарные позиции для сборки.'];
            }

            $shipResp = $client->post('https://api-seller.ozon.ru/v4/posting/fbs/ship', [
                'posting_number' => $orderId,
                'packages' => [['products' => $products]],
                'with' => ['additional_data' => false],
            ]);

            if ($shipResp->successful()) {
                return [
                    'ok' => true,
                    'status' => 200,
                    'message' => "Отправление Ozon {$orderId} собрано и готово к отгрузке.",
                    'data' => ['posting_numbers' => $shipResp->json('result') ?? [$orderId]],
                ];
            }

            return [
                'ok' => false,
                'status' => max(400, $shipResp->status()),
                'message' => (string) ($shipResp->json('message') ?? 'Ozon отклонил сборку отправления.'),
            ];
        } catch (\Throwable $e) {
            return ['ok' => false, 'status' => 502, 'message' => 'Ошибка сборки отправления Ozon: ' . $e->getMessage()];
        }
    }

    /**
     * Добавить сборочное задание WB в открытую поставку (или создать новую).
     *
     * @param  array<string, mixed>  $credentials
     * @return array{ok: bool, status: int, message: string, data?: mixed}
     */
    private function assembleWbOrder(array $credentials, string $orderId, ?string $supplyId = null): array
    {
        $apiKey = trim((string) ($credentials['api_key'] ?? ''));
        if ($apiKey === '' || ! ctype_digit($orderId)) {
            return ['ok' => false, 'status' => 422, 'message' => 'Некорректный ID задания WB или отсутствует API-ключ.'];
        }

        $resolved = $this->resolveOrCreateWbSupply($apiKey, $supplyId);
        if (! $resolved['ok']) {
            return ['ok' => false, 'status' => $resolved['status'], 'message' => $resolved['message']];
        }

        $targetSupplyId = (string) $resolved['supply_id'];
        try {
            $resp = WildberriesRequest::authorize(
                Http::acceptJson()->connectTimeout(4)->timeout(15),
                $apiKey
            )->patch('https://marketplace-api.wildberries.ru/api/marketplace/v3/supplies/' . rawurlencode($targetSupplyId) . '/orders', [
                'orders' => [(int) $orderId],
            ]);

            if ($resp->successful()) {
                return [
                    'ok' => true,
                    'status' => 200,
                    'message' => "Задание WB #{$orderId} добавлено в поставку {$targetSupplyId}.",
                    'data' => ['supply_id' => $targetSupplyId],
                ];
            }

            return [
                'ok' => false,
                'status' => max(400, $resp->status()),
                'message' => (string) ($resp->json('message') ?? 'WB отклонил добавление задания в поставку.'),
            ];
        } catch (\Throwable $e) {
            return ['ok' => false, 'status' => 502, 'message' => 'Ошибка добавления задания WB в поставку: ' . $e->getMessage()];
        }
    }

    /**
     * @return array{ok: bool, status: int, supply_id?: string, message: string}
     */
    private function resolveOrCreateWbSupply(string $apiKey, ?string $requestedSupplyId = null): array
    {
        if ($requestedSupplyId !== null && trim($requestedSupplyId) !== '') {
            return ['ok' => true, 'status' => 200, 'supply_id' => trim($requestedSupplyId), 'message' => 'OK'];
        }

        try {
            $listResp = WildberriesRequest::authorize(
                Http::acceptJson()->connectTimeout(4)->timeout(12),
                $apiKey
            )->get('https://marketplace-api.wildberries.ru/api/v3/supplies', ['limit' => 50, 'next' => 0]);

            if ($listResp->successful()) {
                foreach ((array) ($listResp->json('supplies') ?? []) as $supply) {
                    if (is_array($supply) && empty($supply['done']) && ! empty($supply['id'])) {
                        return ['ok' => true, 'status' => 200, 'supply_id' => (string) $supply['id'], 'message' => 'OK'];
                    }
                }
            }

            $createResp = WildberriesRequest::authorize(
                Http::acceptJson()->connectTimeout(4)->timeout(12),
                $apiKey
            )->post('https://marketplace-api.wildberries.ru/api/v3/supplies', [
                'name' => 'Sellico FBS ' . now()->format('d.m H:i'),
            ]);
            $newId = (string) ($createResp->json('id') ?? '');
            if ($createResp->successful() && $newId !== '') {
                return ['ok' => true, 'status' => 200, 'supply_id' => $newId, 'message' => 'OK'];
            }

            return ['ok' => false, 'status' => max(400, $createResp->status()), 'message' => 'Не удалось найти или создать открытую поставку WB.'];
        } catch (\Throwable $e) {
            return ['ok' => false, 'status' => 502, 'message' => 'Ошибка работы с поставками WB: ' . $e->getMessage()];
        }
    }

    /**
     * Перевести заказ Яндекс Маркета в статус PROCESSING / READY_TO_SHIP.
     *
     * @param  array<string, mixed>  $credentials
     * @return array{ok: bool, status: int, message: string, data?: mixed}
     */
    private function markYandexOrderReady(array $credentials, string $orderId): array
    {
        $token = trim((string) ($credentials['token'] ?? $credentials['api_key'] ?? ''));
        $campaignId = trim((string) ($credentials['campaign_id'] ?? ''));
        if ($token === '' || $campaignId === '') {
            return ['ok' => false, 'status' => 422, 'message' => 'Не настроены token / campaign_id Яндекс Маркета.'];
        }

        try {
            $resp = Http::acceptJson()
                ->withHeaders(['Api-Key' => $token])
                ->connectTimeout(4)
                ->timeout(15)
                ->put("https://api.partner.market.yandex.ru/campaigns/{$campaignId}/orders/" . rawurlencode($orderId) . '/status', [
                    'order' => [
                        'status' => 'PROCESSING',
                        'substatus' => 'READY_TO_SHIP',
                    ],
                ]);

            if ($resp->successful()) {
                return ['ok' => true, 'status' => 200, 'message' => "Заказ Яндекс Маркета #{$orderId} переведён в «Готов к отгрузке»."];
            }

            return [
                'ok' => false,
                'status' => max(400, $resp->status()),
                'message' => (string) ($resp->json('errors.0.message') ?? $resp->json('message') ?? 'Яндекс Маркет отклонил смену статуса заказа.'),
            ];
        } catch (\Throwable $e) {
            return ['ok' => false, 'status' => 502, 'message' => 'Ошибка смены статуса заказа ЯМ: ' . $e->getMessage()];
        }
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
        $capabilities = [
            'can_confirm' => true,
            'can_cancel' => true,
            'can_print_label' => true,
            'can_batch_labels' => true,
            'can_manage_supplies' => false,
            'requires_cancel_reason' => false,
        ];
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
        $capabilities = [
            'can_confirm' => true,
            'can_cancel' => true,
            'can_print_label' => true,
            'can_batch_labels' => true,
            'can_manage_supplies' => true,
            'requires_cancel_reason' => false,
        ];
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
                'can_confirm' => $status === 'new',
                'can_cancel' => in_array($status, ['new', 'packing'], true),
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
        $capabilities = [
            'can_confirm' => true,
            'can_cancel' => true,
            'can_print_label' => true,
            'can_batch_labels' => true,
            'can_manage_supplies' => false,
            'requires_cancel_reason' => true,
        ];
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
                'can_confirm' => $status === 'packing',
                'can_cancel' => in_array($status, ['new', 'packing', 'ready_to_ship'], true),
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
        $capabilities = [
            'can_confirm' => true,
            'can_cancel' => true,
            'can_print_label' => true,
            'can_batch_labels' => true,
            'can_manage_supplies' => false,
            'requires_cancel_reason' => true,
        ];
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
                'can_confirm' => $status === 'packing',
                'can_cancel' => in_array($status, ['new', 'packing', 'ready_to_ship'], true),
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
        return [
            'can_confirm' => false,
            'can_cancel' => false,
            'can_print_label' => false,
            'can_batch_labels' => false,
            'can_manage_supplies' => false,
            'requires_cancel_reason' => false,
        ];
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
