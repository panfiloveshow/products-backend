<?php

declare(strict_types=1);

namespace App\Services;

use App\Domains\Uzum\Api\ProductsApi as UzumProductsApi;
use App\Domains\Uzum\Api\UzumClient;
use App\Domains\Wildberries\Api\WildberriesRequest;
use App\Models\Integration;
use App\Models\Product;
use App\Models\UnitEconomics;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Кросс-маркетплейсный хаб акций, промо и скидок (WB, Ozon, ЯМ, Uzum).
 *
 * - Читает календарь акций площадки (где поддерживается API: WB, Ozon, ЯМ).
 * - По всем 4 МП строит таблицу активных скидок SKU с read-only контролем маржи
 *   из unit_economics (не изменяя настройки юнит-экономики).
 * - Даёт симулятор скидки (проверка минимальной маржи до входа в акцию/скидку)
 *   и прямое применение цены/скидки на Uzum через официальный POST /v1/product/{shopId}/sendPriceData.
 */
final class PromotionsHubService
{
    public const DEFAULT_MIN_MARGIN_PERCENT = 10.0;

    /**
     * @param  array{search?: ?string, only_discounted?: bool}  $filters
     * @return array<string, mixed>
     */
    public function overview(Integration $integration, array $filters = []): array
    {
        $marketplace = $this->normalizeMarketplace((string) $integration->marketplace);
        $currency = $marketplace === 'uzum' ? 'UZS' : 'RUB';
        $credentials = $integration->resolveCredentials();

        $calendar = match ($marketplace) {
            'wildberries' => $this->fetchWbPromotions($credentials),
            'ozon' => $this->fetchOzonPromotions($credentials),
            'yandex_market' => $this->fetchYandexPromotions($credentials),
            'uzum' => [
                'supported' => false,
                'items' => [],
                'note' => 'Открытый Uzum Seller OpenAPI не отдаёт календарь промо-кампаний. Ниже показаны активные скидки (зачёркнутая цена) по вашим SKU и доступно прямое управление ценой/скидкой с защитой маржи.',
            ],
            default => ['supported' => false, 'items' => [], 'note' => null],
        };

        $discountedSkus = $this->buildDiscountedSkus($integration, $marketplace, $currency, $filters);

        $inDiscountCount = 0;
        $dangerMarginCount = 0;
        $warningMarginCount = 0;
        foreach ($discountedSkus as $row) {
            if (($row['discount_percent'] ?? 0) > 0 || ! empty($row['is_in_promotion'])) {
                $inDiscountCount++;
            }
            if ($row['margin_status'] === 'danger') {
                $dangerMarginCount++;
            } elseif ($row['margin_status'] === 'warning') {
                $warningMarginCount++;
            }
        }

        return [
            'integration_id' => $integration->id,
            'integration_name' => $integration->name,
            'marketplace' => $marketplace,
            'currency' => $currency,
            'calendar' => $calendar,
            'capabilities' => [
                'calendar' => (bool) $calendar['supported'],
                'direct_price_update' => $marketplace === 'uzum',
                'can_manage_promotions' => in_array($marketplace, ['ozon', 'wildberries', 'yandex_market'], true),
                'can_deactivate_promotions' => in_array($marketplace, ['ozon', 'yandex_market'], true),
            ],
            'summary' => [
                'active_promotions_count' => count($calendar['items']),
                'total_skus' => count($discountedSkus),
                'discounted_skus_count' => $inDiscountCount,
                'danger_margin_count' => $dangerMarginCount,
                'warning_margin_count' => $warningMarginCount,
            ],
            'skus' => $discountedSkus,
            'updated_at' => now()->utc()->toIso8601String(),
        ];
    }

    /**
     * Симуляция новой цены / скидки по данным unit_economics (read-only).
     *
     * @return array<string, mixed>
     */
    public function simulateDiscount(
        Integration $integration,
        string $sku,
        float $targetPrice,
        float $minMarginPercent = self::DEFAULT_MIN_MARGIN_PERCENT,
    ): array {
        $marketplace = $this->normalizeMarketplace((string) $integration->marketplace);
        $currency = $marketplace === 'uzum' ? 'UZS' : 'RUB';

        $product = Product::query()
            ->where('integration_id', $integration->id)
            ->where('sku', $sku)
            ->firstOrFail();

        $ue = UnitEconomics::query()
            ->where('integration_id', $integration->id)
            ->where('sku', $sku)
            ->orderByDesc('is_actual_scheme')
            ->orderByDesc('sales_count')
            ->first();

        $currentPrice = (float) ($product->price ?? 0);
        $oldPrice = max((float) ($product->old_price ?? 0), $currentPrice);

        return $this->computeSimulationMetrics(
            sku: $sku,
            name: (string) ($product->name ?? $sku),
            currency: $currency,
            currentPrice: $currentPrice,
            oldPrice: $oldPrice,
            targetPrice: $targetPrice,
            minMarginPercent: $minMarginPercent,
            product: $product,
            ue: $ue,
        );
    }

    /**
     * Загрузить список товаров-кандидатов или участников конкретной акции площадки
     * с автоматическим расчётом маржинальности по unit_economics.
     *
     * @return array<string, mixed>
     */
    public function listPromotionProducts(
        Integration $integration,
        string $promotionId,
        string $mode = 'candidates',
        float $minMarginPercent = self::DEFAULT_MIN_MARGIN_PERCENT,
    ): array {
        $marketplace = $this->normalizeMarketplace((string) $integration->marketplace);
        $currency = $marketplace === 'uzum' ? 'UZS' : 'RUB';
        $credentials = $integration->resolveCredentials();
        $normalizedMode = $mode === 'participating' ? 'participating' : 'candidates';

        $fetched = match ($marketplace) {
            'ozon' => $this->fetchOzonPromotionProducts($credentials, $promotionId, $normalizedMode),
            'wildberries' => $this->fetchWbPromotionProducts($credentials, $promotionId, $normalizedMode),
            'yandex_market' => $this->fetchYandexPromotionProducts($credentials, $promotionId, $normalizedMode),
            default => [
                'ok' => false,
                'status' => 422,
                'items' => [],
                'message' => 'Просмотр товаров конкретной акции поддерживается для Ozon, Wildberries и Яндекс Маркета.',
            ],
        };

        if (! $fetched['ok']) {
            return [
                'ok' => false,
                'status' => $fetched['status'],
                'message' => $fetched['message'] ?? 'Не удалось загрузить товары акции.',
                'data' => null,
            ];
        }

        $rawItems = $fetched['items'];
        $products = Product::query()
            ->where('integration_id', $integration->id)
            ->get([
                'id',
                'marketplace_id',
                'sku',
                'vendor_code',
                'name',
                'price',
                'old_price',
                'cost_price',
                'stock',
                'images',
                'ozon_data',
                'wb_data',
                'yandex_data',
            ]);

        $byNative = [];
        $bySku = [];
        $byVendor = [];
        foreach ($products as $p) {
            $nativeCandidates = [
                $p->marketplace_id,
                is_array($p->ozon_data) ? ($p->ozon_data['product_id'] ?? $p->ozon_data['id'] ?? null) : null,
                is_array($p->wb_data) ? ($p->wb_data['nmID'] ?? $p->wb_data['nmId'] ?? null) : null,
                is_array($p->yandex_data) ? ($p->yandex_data['offerId'] ?? null) : null,
            ];
            foreach ($nativeCandidates as $cand) {
                if ($cand !== null && trim((string) $cand) !== '') {
                    $byNative[trim((string) $cand)] = $p;
                }
            }
            if (! empty($p->sku)) {
                $bySku[(string) $p->sku] = $p;
            }
            if (! empty($p->vendor_code)) {
                $byVendor[(string) $p->vendor_code] = $p;
            }
        }

        $ueBySku = UnitEconomics::query()
            ->where('integration_id', $integration->id)
            ->orderByDesc('is_actual_scheme')
            ->orderByDesc('sales_count')
            ->get()
            ->unique('sku')
            ->keyBy('sku');

        $enriched = [];
        $safeCount = 0;
        $warningCount = 0;
        $dangerCount = 0;
        $noCostCount = 0;

        foreach ($rawItems as $raw) {
            $nativeId = (string) ($raw['native_id'] ?? '');
            $rawSku = (string) ($raw['sku'] ?? '');
            $product = $byNative[$nativeId] ?? ($rawSku !== '' ? ($bySku[$rawSku] ?? $byVendor[$rawSku] ?? null) : null);
            $sku = $product ? (string) $product->sku : ($rawSku !== '' ? $rawSku : $nativeId);
            $ue = $ueBySku->get($sku);

            $currentPrice = (float) ($raw['current_price'] ?? 0);
            if ($currentPrice <= 0 && $product !== null) {
                $currentPrice = (float) ($product->price ?? 0);
            }
            $promoPrice = (float) ($raw['promo_price'] ?? 0);
            $maxPromoPrice = (float) ($raw['max_promo_price'] ?? $promoPrice);
            if ($promoPrice <= 0) {
                $promoPrice = $maxPromoPrice > 0 ? $maxPromoPrice : $currentPrice;
            }
            $oldPrice = max($currentPrice, (float) ($product?->old_price ?? 0));

            $sim = $this->computeSimulationMetrics(
                sku: $sku,
                name: (string) ($product?->name ?? ($raw['name'] ?? $sku)),
                currency: $currency,
                currentPrice: $currentPrice,
                oldPrice: $oldPrice,
                targetPrice: $promoPrice,
                minMarginPercent: $minMarginPercent,
                product: $product,
                ue: $ue,
            );

            if (! $sim['has_unit_economics']) {
                $noCostCount++;
            } elseif ($sim['policy_status'] === 'ok') {
                $safeCount++;
            } elseif ($sim['policy_status'] === 'below_min_margin') {
                $warningCount++;
            } else {
                $dangerCount++;
            }

            $images = is_array($product?->images) ? $product->images : [];
            $firstImage = null;
            if (isset($images[0])) {
                $firstImage = is_string($images[0]) ? $images[0] : ($images[0]['url'] ?? $images[0]['src'] ?? null);
            }

            $enriched[] = [
                'native_id' => $nativeId,
                'sku' => $sku,
                'vendor_code' => $product?->vendor_code ?? ($raw['vendor_code'] ?? null),
                'name' => (string) ($product?->name ?? ($raw['name'] ?? "SKU {$sku}")),
                'image_url' => $firstImage,
                'stock' => (int) ($raw['stock'] ?? $product?->stock ?? 0),
                'currency' => $currency,
                'current_price' => round($currentPrice, 2),
                'promo_price' => round($promoPrice, 2),
                'max_promo_price' => $maxPromoPrice > 0 ? round($maxPromoPrice, 2) : null,
                'discount_percent' => $sim['discount_percent'],
                'cost_price' => $sim['cost_price'],
                'current_margin_percent' => $sim['current_margin_percent'],
                'projected_margin_percent' => $sim['projected_margin_percent'],
                'projected_profit_per_unit' => $sim['projected_profit_per_unit'],
                'policy_status' => $sim['policy_status'],
                'has_unit_economics' => $sim['has_unit_economics'],
                'can_edit_price' => in_array($marketplace, ['ozon', 'yandex_market'], true),
            ];
        }

        usort($enriched, static function (array $a, array $b): int {
            $order = ['ok' => 0, 'below_min_margin' => 1, 'blocked_unprofitable' => 2];
            $rankA = $a['has_unit_economics'] ? ($order[$a['policy_status']] ?? 3) : 1;
            $rankB = $b['has_unit_economics'] ? ($order[$b['policy_status']] ?? 3) : 1;

            return [$rankA, -$a['projected_margin_percent']] <=> [$rankB, -$b['projected_margin_percent']];
        });

        return [
            'ok' => true,
            'status' => 200,
            'message' => 'OK',
            'data' => [
                'promotion_id' => $promotionId,
                'marketplace' => $marketplace,
                'currency' => $currency,
                'mode' => $normalizedMode,
                'min_margin_percent' => round($minMarginPercent, 1),
                'capabilities' => [
                    'can_activate' => in_array($marketplace, ['ozon', 'wildberries', 'yandex_market'], true),
                    'can_deactivate' => in_array($marketplace, ['ozon', 'yandex_market'], true),
                    'can_edit_price' => in_array($marketplace, ['ozon', 'yandex_market'], true),
                    'deactivate_note' => $marketplace === 'wildberries'
                        ? 'WB Calendar API не поддерживает удаление товаров из акции по API — исключить SKU можно в кабинете WB.'
                        : null,
                ],
                'summary' => [
                    'total' => count($enriched),
                    'safe_count' => $safeCount,
                    'warning_count' => $warningCount,
                    'danger_count' => $dangerCount,
                    'no_cost_count' => $noCostCount,
                ],
                'items' => $enriched,
            ],
        ];
    }

    /**
     * Добавить выбранные товары в акцию маркетплейса (Ozon, WB, ЯМ) с проверкой маржи.
     *
     * @param  array<int, array{native_id: string, sku?: ?string, promo_price?: ?float, old_price?: ?float, stock?: ?int}>  $items
     * @return array{ok: bool, status: int, message: string, data?: mixed}
     */
    public function activatePromotionProducts(
        Integration $integration,
        string $promotionId,
        array $items,
        float $minMarginPercent = self::DEFAULT_MIN_MARGIN_PERCENT,
        bool $force = false,
    ): array {
        if ($items === []) {
            return ['ok' => false, 'status' => 422, 'message' => 'Не выбрано ни одного товара для добавления в акцию.'];
        }

        $marketplace = $this->normalizeMarketplace((string) $integration->marketplace);
        $credentials = $integration->resolveCredentials();

        if (! $force) {
            $blocked = [];
            foreach ($items as $row) {
                $sku = trim((string) ($row['sku'] ?? ''));
                $promoPrice = (float) ($row['promo_price'] ?? 0);
                if ($sku === '' || $promoPrice <= 0) {
                    continue;
                }
                $product = Product::query()
                    ->where('integration_id', $integration->id)
                    ->where('sku', $sku)
                    ->first();
                if (! $product) {
                    continue;
                }
                $sim = $this->simulateDiscount($integration, $sku, $promoPrice, $minMarginPercent);
                if ($sim['has_unit_economics'] && $sim['policy_status'] !== 'ok') {
                    $blocked[] = [
                        'native_id' => (string) $row['native_id'],
                        'sku' => $sku,
                        'projected_margin_percent' => $sim['projected_margin_percent'],
                        'projected_profit_per_unit' => $sim['projected_profit_per_unit'],
                        'policy_status' => $sim['policy_status'],
                    ];
                }
            }

            if ($blocked !== []) {
                return [
                    'ok' => false,
                    'status' => 422,
                    'message' => sprintf(
                        'Защита маржи заблокировала %d SKU (маржа ниже %.1f%% или убыток). Включите «Разрешить ниже порога», чтобы подтвердить принудительно.',
                        count($blocked),
                        $minMarginPercent
                    ),
                    'data' => ['blocked_items' => $blocked],
                ];
            }
        }

        if ($marketplace === 'ozon') {
            $clientId = trim((string) ($credentials['client_id'] ?? ''));
            $apiKey = trim((string) ($credentials['api_key'] ?? ''));
            if ($clientId === '' || $apiKey === '') {
                return ['ok' => false, 'status' => 422, 'message' => 'Не настроены Client-Id / Api-Key Ozon.'];
            }
            $payloadProducts = [];
            foreach ($items as $row) {
                $pid = (int) $row['native_id'];
                $price = (float) ($row['promo_price'] ?? 0);
                if ($pid <= 0 || $price <= 0) {
                    continue;
                }
                $entry = [
                    'product_id' => $pid,
                    'action_price' => round($price, 2),
                ];
                if (isset($row['stock']) && (int) $row['stock'] > 0) {
                    $entry['stock'] = (int) $row['stock'];
                }
                $payloadProducts[] = $entry;
            }
            if ($payloadProducts === []) {
                return ['ok' => false, 'status' => 422, 'message' => 'Укажите корректные product_id и акционную цену для Ozon.'];
            }

            try {
                $resp = Http::acceptJson()
                    ->withHeaders(['Client-Id' => $clientId, 'Api-Key' => $apiKey])
                    ->connectTimeout(5)
                    ->timeout(25)
                    ->post('https://api-seller.ozon.ru/v1/actions/products/activate', [
                        'action_id' => (int) $promotionId,
                        'products' => $payloadProducts,
                    ]);

                if (! $resp->successful()) {
                    return [
                        'ok' => false,
                        'status' => max(400, $resp->status()),
                        'message' => (string) ($resp->json('message') ?? 'Ozon отклонил добавление товаров в акцию.'),
                    ];
                }

                $accepted = (array) ($resp->json('result.product_ids') ?? []);
                $rejected = (array) ($resp->json('result.rejected') ?? []);

                if ($accepted === [] && $rejected !== []) {
                    $firstReason = (string) ($rejected[0]['reason'] ?? 'товар не подходит под условия акции');

                    return [
                        'ok' => false,
                        'status' => 422,
                        'message' => "Ozon отклонил добавление в акцию: {$firstReason}.",
                        'data' => ['accepted' => [], 'rejected' => $rejected],
                    ];
                }

                return [
                    'ok' => true,
                    'status' => 200,
                    'message' => count($rejected) > 0
                        ? sprintf('В акцию Ozon добавлено %d SKU, отклонено: %d.', count($accepted), count($rejected))
                        : sprintf('В акцию Ozon успешно добавлено SKU: %d.', count($accepted)),
                    'data' => ['accepted' => $accepted, 'rejected' => $rejected],
                ];
            } catch (\Throwable $e) {
                return ['ok' => false, 'status' => 502, 'message' => 'Ошибка Ozon Actions API: ' . $e->getMessage()];
            }
        }

        if ($marketplace === 'wildberries') {
            $apiKey = trim((string) ($credentials['api_key'] ?? ''));
            if ($apiKey === '') {
                return ['ok' => false, 'status' => 422, 'message' => 'Не настроен API-ключ Wildberries.'];
            }
            $nomenclatures = array_values(array_unique(array_filter(array_map(static fn (array $r) => (int) $r['native_id'], $items), static fn (int $id) => $id > 0)));
            if ($nomenclatures === []) {
                return ['ok' => false, 'status' => 422, 'message' => 'Не найдены корректные nmId для загрузки в акцию WB.'];
            }

            try {
                $resp = WildberriesRequest::authorize(
                    Http::acceptJson()->connectTimeout(5)->timeout(25),
                    $apiKey
                )->post('https://dp-calendar-api.wildberries.ru/api/v1/calendar/promotions/upload', [
                    'data' => [
                        'promotionID' => (int) $promotionId,
                        'uploadNow' => true,
                        'nomenclatures' => $nomenclatures,
                    ],
                ]);

                if (! $resp->successful()) {
                    return [
                        'ok' => false,
                        'status' => max(400, $resp->status()),
                        'message' => (string) ($resp->json('errorText') ?? $resp->json('message') ?? 'WB Calendar API отклонил загрузку товаров в акцию.'),
                    ];
                }

                return [
                    'ok' => true,
                    'status' => 200,
                    'message' => sprintf('В акцию WB отправлено SKU: %d.', count($nomenclatures)),
                    'data' => ['upload_id' => $resp->json('data.uploadID'), 'accepted' => $nomenclatures],
                ];
            } catch (\Throwable $e) {
                return ['ok' => false, 'status' => 502, 'message' => 'Ошибка WB Calendar API: ' . $e->getMessage()];
            }
        }

        if ($marketplace === 'yandex_market') {
            $token = trim((string) ($credentials['token'] ?? $credentials['api_key'] ?? ''));
            $businessId = trim((string) ($credentials['business_id'] ?? ''));
            if ($token === '' || $businessId === '') {
                return ['ok' => false, 'status' => 422, 'message' => 'Не настроены token / business_id Яндекс Маркета.'];
            }
            $offers = [];
            foreach ($items as $row) {
                $offerId = trim((string) ($row['native_id'] ?? $row['sku'] ?? ''));
                $promoPrice = (float) ($row['promo_price'] ?? 0);
                $oldPrice = (float) ($row['old_price'] ?? 0);
                if ($offerId === '' || $promoPrice <= 0) {
                    continue;
                }
                $discountParams = ['promoPrice' => (int) round($promoPrice)];
                if ($oldPrice > $promoPrice) {
                    $discountParams['price'] = (int) round($oldPrice);
                }
                $offers[] = [
                    'offerId' => $offerId,
                    'params' => ['discountParams' => $discountParams],
                ];
            }
            if ($offers === []) {
                return ['ok' => false, 'status' => 422, 'message' => 'Не указаны корректные offerId и промо-цена для Яндекс Маркета.'];
            }

            try {
                $resp = Http::acceptJson()
                    ->withHeaders(['Api-Key' => $token])
                    ->connectTimeout(5)
                    ->timeout(25)
                    ->post("https://api.partner.market.yandex.ru/businesses/{$businessId}/promos/offers/update", [
                        'promoId' => $promotionId,
                        'offers' => $offers,
                    ]);

                if (! $resp->successful()) {
                    return [
                        'ok' => false,
                        'status' => max(400, $resp->status()),
                        'message' => (string) ($resp->json('errors.0.message') ?? $resp->json('message') ?? 'Яндекс Маркет отклонил добавление товаров в акцию.'),
                    ];
                }

                $rejected = (array) ($resp->json('result.rejectedOffers') ?? []);
                $acceptedCount = max(0, count($offers) - count($rejected));

                return [
                    'ok' => $acceptedCount > 0 || $rejected === [],
                    'status' => ($acceptedCount > 0 || $rejected === []) ? 200 : 422,
                    'message' => count($rejected) > 0
                        ? sprintf('В акцию ЯМ добавлено %d SKU, отклонено: %d.', $acceptedCount, count($rejected))
                        : sprintf('В акцию Яндекс Маркета добавлено SKU: %d.', $acceptedCount),
                    'data' => ['accepted_count' => $acceptedCount, 'rejected' => $rejected],
                ];
            } catch (\Throwable $e) {
                return ['ok' => false, 'status' => 502, 'message' => 'Ошибка Яндекс Маркет Promos API: ' . $e->getMessage()];
            }
        }

        return ['ok' => false, 'status' => 422, 'message' => 'Управление акциями не поддерживается для этой площадки.'];
    }

    /**
     * Удалить выбранные товары из акции маркетплейса (Ozon, ЯМ).
     *
     * @param  array<int, string>  $nativeIds
     * @return array{ok: bool, status: int, message: string, data?: mixed}
     */
    public function deactivatePromotionProducts(Integration $integration, string $promotionId, array $nativeIds): array
    {
        $uniqueIds = array_values(array_unique(array_filter(array_map(static fn ($id) => trim((string) $id), $nativeIds))));
        if ($uniqueIds === []) {
            return ['ok' => false, 'status' => 422, 'message' => 'Не выбрано ни одного товара для удаления из акции.'];
        }

        $marketplace = $this->normalizeMarketplace((string) $integration->marketplace);
        $credentials = $integration->resolveCredentials();

        if ($marketplace === 'wildberries') {
            return [
                'ok' => false,
                'status' => 422,
                'message' => 'WB Calendar API не предоставляет публичный метод удаления товаров из акции — исключите SKU в кабинете Wildberries.',
            ];
        }

        if ($marketplace === 'ozon') {
            $clientId = trim((string) ($credentials['client_id'] ?? ''));
            $apiKey = trim((string) ($credentials['api_key'] ?? ''));
            if ($clientId === '' || $apiKey === '') {
                return ['ok' => false, 'status' => 422, 'message' => 'Не настроены Client-Id / Api-Key Ozon.'];
            }
            $productIds = array_values(array_filter(array_map('intval', $uniqueIds), static fn (int $id) => $id > 0));
            if ($productIds === []) {
                return ['ok' => false, 'status' => 422, 'message' => 'Не найдены корректные product_id для Ozon.'];
            }

            try {
                $resp = Http::acceptJson()
                    ->withHeaders(['Client-Id' => $clientId, 'Api-Key' => $apiKey])
                    ->connectTimeout(5)
                    ->timeout(25)
                    ->post('https://api-seller.ozon.ru/v1/actions/products/deactivate', [
                        'action_id' => (int) $promotionId,
                        'product_ids' => $productIds,
                    ]);

                if (! $resp->successful()) {
                    return [
                        'ok' => false,
                        'status' => max(400, $resp->status()),
                        'message' => (string) ($resp->json('message') ?? 'Ozon отклонил удаление товаров из акции.'),
                    ];
                }

                $removed = (array) ($resp->json('result.product_ids') ?? []);
                $rejected = (array) ($resp->json('result.rejected') ?? []);

                return [
                    'ok' => true,
                    'status' => 200,
                    'message' => count($rejected) > 0
                        ? sprintf('Из акции Ozon убрано %d SKU, отклонено: %d.', count($removed), count($rejected))
                        : sprintf('Из акции Ozon убрано SKU: %d.', count($removed)),
                    'data' => ['removed' => $removed, 'rejected' => $rejected],
                ];
            } catch (\Throwable $e) {
                return ['ok' => false, 'status' => 502, 'message' => 'Ошибка Ozon Actions API: ' . $e->getMessage()];
            }
        }

        if ($marketplace === 'yandex_market') {
            $token = trim((string) ($credentials['token'] ?? $credentials['api_key'] ?? ''));
            $businessId = trim((string) ($credentials['business_id'] ?? ''));
            if ($token === '' || $businessId === '') {
                return ['ok' => false, 'status' => 422, 'message' => 'Не настроены token / business_id Яндекс Маркета.'];
            }

            try {
                $resp = Http::acceptJson()
                    ->withHeaders(['Api-Key' => $token])
                    ->connectTimeout(5)
                    ->timeout(25)
                    ->post("https://api.partner.market.yandex.ru/businesses/{$businessId}/promos/offers/delete", [
                        'promoId' => $promotionId,
                        'offerIds' => $uniqueIds,
                    ]);

                if (! $resp->successful()) {
                    return [
                        'ok' => false,
                        'status' => max(400, $resp->status()),
                        'message' => (string) ($resp->json('errors.0.message') ?? $resp->json('message') ?? 'Яндекс Маркет отклонил удаление товаров из акции.'),
                    ];
                }

                return [
                    'ok' => true,
                    'status' => 200,
                    'message' => sprintf('Из акции Яндекс Маркета удалено SKU: %d.', count($uniqueIds)),
                    'data' => ['removed' => $uniqueIds],
                ];
            } catch (\Throwable $e) {
                return ['ok' => false, 'status' => 502, 'message' => 'Ошибка Яндекс Маркет Promos API: ' . $e->getMessage()];
            }
        }

        return ['ok' => false, 'status' => 422, 'message' => 'Удаление товаров из акции не поддерживается для этой площадки.'];
    }

    /**
     * Массовое применение безопасных цен/скидок на Uzum Market.
     *
     * @param  array<int, array{sku: string, sell_price: float, full_price?: ?float}>  $items
     * @return array{ok: bool, status: int, message: string, data: array<string, mixed>}
     */
    public function applyUzumBatchPrices(
        Integration $integration,
        array $items,
        float $minMarginPercent = self::DEFAULT_MIN_MARGIN_PERCENT,
        bool $force = false,
    ): array {
        if ($this->normalizeMarketplace((string) $integration->marketplace) !== 'uzum') {
            return [
                'ok' => false,
                'status' => 422,
                'message' => 'Массовое применение цен в этом экране поддерживается для Uzum.',
                'data' => ['succeeded' => [], 'skipped' => [], 'failed' => []],
            ];
        }

        $succeeded = [];
        $skipped = [];
        $failed = [];

        foreach ($items as $row) {
            $sku = trim((string) ($row['sku'] ?? ''));
            $sellPrice = (float) ($row['sell_price'] ?? 0);
            $fullPrice = isset($row['full_price']) && (float) $row['full_price'] > 0 ? (float) $row['full_price'] : null;
            if ($sku === '' || $sellPrice <= 0) {
                continue;
            }
            $res = $this->applyUzumPrice($integration, $sku, $sellPrice, $fullPrice, $minMarginPercent, $force);
            if ($res['ok']) {
                $succeeded[] = $sku;
            } elseif ($res['status'] === 422 && isset($res['simulation'])) {
                $skipped[] = ['sku' => $sku, 'message' => $res['message']];
            } else {
                $failed[] = ['sku' => $sku, 'message' => $res['message']];
            }
        }

        $ok = count($succeeded) > 0;
        $message = $ok
            ? sprintf('Обновлено цен в Uzum: %d (пропущено защитой маржи: %d, ошибок: %d).', count($succeeded), count($skipped), count($failed))
            : ($skipped[0]['message'] ?? $failed[0]['message'] ?? 'Ни одна цена не была обновлена.');

        return [
            'ok' => $ok,
            'status' => $ok ? 200 : 422,
            'message' => $message,
            'data' => ['succeeded' => $succeeded, 'skipped' => $skipped, 'failed' => $failed],
        ];
    }

    /**
     * Единый расчёт маржинальности и прибыли для заданной целевой цены.
     *
     * @return array<string, mixed>
     */
    private function computeSimulationMetrics(
        string $sku,
        string $name,
        string $currency,
        float $currentPrice,
        float $oldPrice,
        float $targetPrice,
        float $minMarginPercent,
        ?Product $product,
        ?UnitEconomics $ue,
    ): array {
        $costPrice = (float) ($product?->cost_price ?? 0);
        if ($costPrice <= 0 && $ue !== null) {
            $costPrice = (float) ($ue->cost_price ?? 0);
        }

        $commissionPct = (float) ($ue?->commission_percent ?? 0);
        $additionalCommissionPct = (float) ($ue?->additional_commission_percent ?? 0);
        $acquiringPct = (float) ($ue?->acquiring_percent ?? 0);
        $taxPct = (float) ($ue?->tax_percent ?? 0);
        $vatPct = (float) ($ue?->vat_percent ?? 0);
        $drrPct = (float) ($ue?->drr_percent ?? 0);
        $ourSharePct = (float) ($ue?->our_share_percent ?? 0);

        $mpData = is_array($ue?->marketplace_data) ? $ue->marketplace_data : [];
        $salesCount = max(0, (int) ($ue?->sales_count ?? 0));

        $logisticsPerUnit = (float) ($ue?->logistics_per_unit ?? 0);
        if ($logisticsPerUnit <= 0 && isset($mpData['logistics_fee_per_unit']) && is_numeric($mpData['logistics_fee_per_unit'])) {
            $logisticsPerUnit = max(0.0, (float) $mpData['logistics_fee_per_unit']);
        }
        if ($logisticsPerUnit <= 0 && $salesCount > 0 && (float) ($ue?->logistics_cost ?? 0) > 0) {
            $logisticsPerUnit = (float) $ue->logistics_cost / $salesCount;
        }

        $storagePerUnit = (float) ($ue?->storage_per_unit ?? 0);
        if ($storagePerUnit <= 0 && $salesCount > 0 && (float) ($ue?->storage_cost ?? 0) > 0) {
            $storagePerUnit = (float) $ue->storage_cost / $salesCount;
        }

        $explicitFixedCosts = $logisticsPerUnit
            + $storagePerUnit
            + (float) ($ue?->packaging_cost ?? 0)
            + (float) ($ue?->expected_return_cost ?? 0);

        $variableRatePct = $commissionPct + $additionalCommissionPct + $acquiringPct + $taxPct + $vatPct + $drrPct + $ourSharePct;
        $variableRate = $variableRatePct / 100.0;

        $ueBasePrice = (float) ($ue?->price ?? $currentPrice);
        $ueTotalPerUnit = (float) ($ue?->total_costs_per_unit ?? 0);
        if ($ueTotalPerUnit <= 0 && $salesCount > 0 && (float) ($ue?->total_costs ?? 0) > 0) {
            $ueTotalPerUnit = (float) $ue->total_costs / $salesCount;
        }
        $impliedFixedCosts = ($ueTotalPerUnit > 0 && $ueBasePrice > 0)
            ? max(0.0, $ueTotalPerUnit - $costPrice - ($ueBasePrice * $variableRate))
            : 0.0;

        $fixedUnitCosts = $impliedFixedCosts > 0 ? $impliedFixedCosts : $explicitFixedCosts;

        $projectedVariable = $targetPrice * $variableRate;
        $projectedTotalCosts = $costPrice + $projectedVariable + $fixedUnitCosts;
        $projectedProfit = $targetPrice - $projectedTotalCosts;
        $projectedMargin = $targetPrice > 0 ? ($projectedProfit / $targetPrice) * 100.0 : -100.0;
        $discountFromBase = $oldPrice > 0 ? max(0.0, (($oldPrice - $targetPrice) / $oldPrice) * 100.0) : 0.0;

        $isAllowed = $projectedProfit >= 0 && $projectedMargin >= $minMarginPercent;

        return [
            'sku' => $sku,
            'name' => $name,
            'currency' => $currency,
            'current_price' => round($currentPrice, 2),
            'old_price' => round($oldPrice, 2),
            'target_price' => round($targetPrice, 2),
            'discount_percent' => round($discountFromBase, 1),
            'cost_price' => $costPrice > 0 ? round($costPrice, 2) : null,
            'variable_rate_percent' => round($variableRatePct, 2),
            'variable_costs_per_unit' => round($projectedVariable, 2),
            'fixed_costs_per_unit' => round($fixedUnitCosts, 2),
            'current_margin_percent' => $ue?->margin_percent !== null ? round((float) $ue->margin_percent, 2) : null,
            'projected_profit_per_unit' => round($projectedProfit, 2),
            'projected_margin_percent' => round($projectedMargin, 2),
            'min_margin_percent' => round($minMarginPercent, 1),
            'policy_status' => $projectedProfit < 0 ? 'blocked_unprofitable' : ($isAllowed ? 'ok' : 'below_min_margin'),
            'has_unit_economics' => $ue !== null && $costPrice > 0,
        ];
    }

    /**
     * @param  array<string, mixed>  $credentials
     * @return array{ok: bool, status: int, items: array<int, array<string, mixed>>, message?: string}
     */
    private function fetchOzonPromotionProducts(array $credentials, string $promotionId, string $mode): array
    {
        $clientId = trim((string) ($credentials['client_id'] ?? ''));
        $apiKey = trim((string) ($credentials['api_key'] ?? ''));
        if ($clientId === '' || $apiKey === '') {
            return ['ok' => false, 'status' => 422, 'items' => [], 'message' => 'Не настроены ключи Ozon.'];
        }

        $endpoint = $mode === 'participating'
            ? 'https://api-seller.ozon.ru/v1/actions/products'
            : 'https://api-seller.ozon.ru/v1/actions/candidates';

        try {
            $resp = Http::acceptJson()
                ->withHeaders(['Client-Id' => $clientId, 'Api-Key' => $apiKey])
                ->connectTimeout(5)
                ->timeout(20)
                ->post($endpoint, [
                    'action_id' => (int) $promotionId,
                    'limit' => 100,
                    'offset' => 0,
                ]);

            if (! $resp->successful()) {
                return ['ok' => false, 'status' => max(400, $resp->status()), 'items' => [], 'message' => (string) ($resp->json('message') ?? 'Ozon не вернул товары акции.')];
            }

            $items = [];
            foreach ((array) ($resp->json('result.products') ?? []) as $row) {
                if (! is_array($row) || empty($row['id'])) {
                    continue;
                }
                $maxPrice = (float) ($row['max_action_price'] ?? 0);
                $actionPrice = (float) ($row['action_price'] ?? 0);
                $items[] = [
                    'native_id' => (string) $row['id'],
                    'sku' => (string) ($row['offer_id'] ?? $row['id']),
                    'current_price' => (float) ($row['price'] ?? 0),
                    'promo_price' => $mode === 'participating' && $actionPrice > 0 ? $actionPrice : $maxPrice,
                    'max_promo_price' => $maxPrice > 0 ? $maxPrice : ($actionPrice > 0 ? $actionPrice : null),
                    'stock' => (int) ($row['stock'] ?? 0),
                ];
            }

            return ['ok' => true, 'status' => 200, 'items' => $items];
        } catch (\Throwable $e) {
            return ['ok' => false, 'status' => 502, 'items' => [], 'message' => 'Ошибка загрузки товаров акции Ozon: ' . $e->getMessage()];
        }
    }

    /**
     * @param  array<string, mixed>  $credentials
     * @return array{ok: bool, status: int, items: array<int, array<string, mixed>>, message?: string}
     */
    private function fetchWbPromotionProducts(array $credentials, string $promotionId, string $mode): array
    {
        $apiKey = trim((string) ($credentials['api_key'] ?? ''));
        if ($apiKey === '') {
            return ['ok' => false, 'status' => 422, 'items' => [], 'message' => 'Не настроен API-ключ Wildberries.'];
        }

        try {
            $resp = WildberriesRequest::authorize(
                Http::acceptJson()->connectTimeout(5)->timeout(20),
                $apiKey
            )->get('https://dp-calendar-api.wildberries.ru/api/v1/calendar/promotions/nomenclatures', [
                'promotionID' => (int) $promotionId,
                'inAction' => $mode === 'participating' ? 'true' : 'false',
                'limit' => 100,
                'offset' => 0,
            ]);

            if (! $resp->successful()) {
                return ['ok' => false, 'status' => max(400, $resp->status()), 'items' => [], 'message' => (string) ($resp->json('errorText') ?? 'WB не вернул товары акции.')];
            }

            $items = [];
            foreach ((array) ($resp->json('data.nomenclatures') ?? []) as $row) {
                if (! is_array($row) || empty($row['id'])) {
                    continue;
                }
                $planPrice = (float) ($row['planPrice'] ?? 0);
                $items[] = [
                    'native_id' => (string) $row['id'],
                    'sku' => (string) $row['id'],
                    'current_price' => (float) ($row['price'] ?? 0),
                    'promo_price' => $planPrice,
                    'max_promo_price' => $planPrice > 0 ? $planPrice : null,
                    'stock' => null,
                ];
            }

            return ['ok' => true, 'status' => 200, 'items' => $items];
        } catch (\Throwable $e) {
            return ['ok' => false, 'status' => 502, 'items' => [], 'message' => 'Ошибка загрузки товаров акции WB: ' . $e->getMessage()];
        }
    }

    /**
     * @param  array<string, mixed>  $credentials
     * @return array{ok: bool, status: int, items: array<int, array<string, mixed>>, message?: string}
     */
    private function fetchYandexPromotionProducts(array $credentials, string $promotionId, string $mode): array
    {
        $token = trim((string) ($credentials['token'] ?? $credentials['api_key'] ?? ''));
        $businessId = trim((string) ($credentials['business_id'] ?? ''));
        if ($token === '' || $businessId === '') {
            return ['ok' => false, 'status' => 422, 'items' => [], 'message' => 'Не настроены token / business_id Яндекс Маркета.'];
        }

        try {
            $resp = Http::acceptJson()
                ->withHeaders(['Api-Key' => $token])
                ->connectTimeout(5)
                ->timeout(20)
                ->post("https://api.partner.market.yandex.ru/businesses/{$businessId}/promos/offers", [
                    'promoId' => $promotionId,
                    'statuses' => $mode === 'participating' ? ['ACTIVE'] : ['READY_FOR_PARTICIPATION'],
                ]);

            if (! $resp->successful()) {
                return ['ok' => false, 'status' => max(400, $resp->status()), 'items' => [], 'message' => (string) ($resp->json('errors.0.message') ?? 'Яндекс Маркет не вернул товары акции.')];
            }

            $items = [];
            foreach ((array) ($resp->json('result.offers') ?? []) as $row) {
                if (! is_array($row) || empty($row['offerId'])) {
                    continue;
                }
                $dp = is_array($row['params']['discountParams'] ?? null) ? $row['params']['discountParams'] : [];
                $maxPromo = (float) ($dp['maxPromoPrice'] ?? $dp['promoPrice'] ?? 0);
                $promoPrice = (float) ($dp['promoPrice'] ?? $maxPromo);
                $items[] = [
                    'native_id' => (string) $row['offerId'],
                    'sku' => (string) $row['offerId'],
                    'current_price' => (float) ($dp['price'] ?? 0),
                    'promo_price' => $promoPrice,
                    'max_promo_price' => $maxPromo > 0 ? $maxPromo : null,
                    'stock' => null,
                ];
            }

            return ['ok' => true, 'status' => 200, 'items' => $items];
        } catch (\Throwable $e) {
            return ['ok' => false, 'status' => 502, 'message' => 'Ошибка загрузки товаров акции ЯМ: ' . $e->getMessage(), 'items' => []];
        }
    }

    /**
     * Обновить цену/зачёркнутую скидку на Uzum через официальный POST /v1/product/{shopId}/sendPriceData
     * с проверкой минимальной маржи.
     *
     * @return array{ok: bool, status: int, message: string, simulation?: array<string, mixed>, data?: mixed}
     */
    public function applyUzumPrice(
        Integration $integration,
        string $sku,
        float $sellPrice,
        ?float $fullPrice = null,
        float $minMarginPercent = self::DEFAULT_MIN_MARGIN_PERCENT,
        bool $force = false,
    ): array {
        if ($this->normalizeMarketplace((string) $integration->marketplace) !== 'uzum') {
            return ['ok' => false, 'status' => 422, 'message' => 'Прямое обновление цены здесь поддерживается для Uzum. Для WB/Ozon используйте раздел «Реклама и цены → Цены».'];
        }

        $simulation = $this->simulateDiscount($integration, $sku, $sellPrice, $minMarginPercent);
        if (! $force && $simulation['has_unit_economics'] && $simulation['policy_status'] !== 'ok') {
            return [
                'ok' => false,
                'status' => 422,
                'message' => sprintf(
                    'Защита маржи: при цене %s сум маржа составит %.1f%% (ниже порога %.1f%%). Скорректируйте цену или подтвердите принудительное применение.',
                    number_format($sellPrice, 0, '.', ' '),
                    $simulation['projected_margin_percent'],
                    $minMarginPercent,
                ),
                'simulation' => $simulation,
            ];
        }

        $product = Product::query()
            ->where('integration_id', $integration->id)
            ->where('sku', $sku)
            ->firstOrFail();

        $uzumData = is_array($product->uzum_data) ? $product->uzum_data : [];
        $skuId = (int) ($uzumData['sku_id'] ?? 0);
        if ($skuId <= 0) {
            return ['ok' => false, 'status' => 422, 'message' => 'У товара отсутствует sku_id Uzum — выполните синхронизацию каталога.'];
        }

        $credentials = $integration->resolveCredentials();
        $apiKey = trim((string) ($credentials['api_key'] ?? ''));
        if ($apiKey === '') {
            return ['ok' => false, 'status' => 422, 'message' => 'Не найден API-ключ Uzum.'];
        }

        $client = new UzumClient($apiKey);
        $shopId = (int) ($credentials['shop_id'] ?? 0);
        if ($shopId <= 0) {
            $shops = (new UzumProductsApi($client))->getShops();
            $shopId = (int) ($shops[0]['id'] ?? 0);
        }
        if ($shopId <= 0) {
            return ['ok' => false, 'status' => 422, 'message' => 'Не удалось определить shopId магазина Uzum.'];
        }

        $effectiveFullPrice = $fullPrice !== null && $fullPrice > $sellPrice
            ? (int) round($fullPrice)
            : max((int) round((float) ($product->old_price ?? 0)), (int) round($sellPrice));

        $payload = [
            'skuList' => [[
                'skuId' => $skuId,
                'sellPrice' => (int) round($sellPrice),
                'fullPrice' => $effectiveFullPrice,
            ]],
        ];

        $res = $client->postWithResult("/v1/product/{$shopId}/sendPriceData", $payload);
        if (! $res['ok']) {
            return [
                'ok' => false,
                'status' => max(400, $res['status']),
                'message' => $res['message'] ?? 'Uzum отклонил обновление цены.',
                'simulation' => $simulation,
            ];
        }

        $product->price = round($sellPrice, 2);
        $product->old_price = $effectiveFullPrice > $sellPrice ? round((float) $effectiveFullPrice, 2) : null;
        $product->save();

        return [
            'ok' => true,
            'status' => 200,
            'message' => 'Цена и скидка успешно отправлены в Uzum.',
            'simulation' => $simulation,
            'data' => $res['data'],
        ];
    }

    /**
     * @param  array{search?: ?string, only_discounted?: bool}  $filters
     * @return array<int, array<string, mixed>>
     */
    private function buildDiscountedSkus(
        Integration $integration,
        string $marketplace,
        string $currency,
        array $filters,
    ): array {
        $products = Product::query()
            ->where('integration_id', $integration->id)
            ->orderByDesc('stock')
            ->orderByDesc('updated_at')
            ->get()
            ->unique('sku')
            ->values();

        /** @var Collection<string, UnitEconomics> $ueBySku */
        $ueBySku = UnitEconomics::query()
            ->where('integration_id', $integration->id)
            ->orderByDesc('is_actual_scheme')
            ->orderByDesc('sales_count')
            ->get()
            ->unique('sku')
            ->keyBy('sku');

        $search = $this->normalizeSearch((string) ($filters['search'] ?? ''));
        $onlyDiscounted = ! empty($filters['only_discounted']);
        $rows = [];

        foreach ($products as $product) {
            $price = (float) ($product->price ?? 0);
            $oldPrice = (float) ($product->old_price ?? 0);
            $ue = $ueBySku->get((string) $product->sku);

            $discountPercent = ($oldPrice > $price && $oldPrice > 0)
                ? round((($oldPrice - $price) / $oldPrice) * 100.0, 1)
                : (float) ($ue?->promotion_discount ?? 0);

            $isInPromo = (bool) ($ue?->is_in_promotion ?? false) || $discountPercent > 0;
            if ($onlyDiscounted && ! $isInPromo) {
                continue;
            }

            if ($search !== '') {
                $haystack = $this->normalizeSearch(($product->name ?? '') . ' ' . $product->sku . ' ' . ($product->vendor_code ?? ''));
                if (! str_contains($haystack, $search)) {
                    continue;
                }
            }

            $costPrice = (float) ($product->cost_price ?: ($ue?->cost_price ?? 0));
            $marginPercent = ($costPrice > 0 && $ue?->margin_percent !== null) ? round((float) $ue->margin_percent, 2) : null;
            $netProfit = ($costPrice > 0 && $ue?->net_profit_per_unit !== null) ? round((float) $ue->net_profit_per_unit, 2) : null;

            $marginStatus = 'unknown';
            if ($marginPercent !== null) {
                $marginStatus = $marginPercent < 0
                    ? 'danger'
                    : ($marginPercent < self::DEFAULT_MIN_MARGIN_PERCENT ? 'warning' : 'safe');
            }

            $images = is_array($product->images) ? $product->images : [];
            $firstImage = null;
            if (isset($images[0])) {
                $firstImage = is_string($images[0]) ? $images[0] : ($images[0]['url'] ?? $images[0]['src'] ?? null);
            }

            $rows[] = [
                'id' => (string) $product->id,
                'sku' => (string) $product->sku,
                'vendor_code' => $product->vendor_code,
                'name' => (string) ($product->name ?? $product->sku),
                'image_url' => $firstImage,
                'marketplace' => $marketplace,
                'currency' => $currency,
                'price' => round($price, 2),
                'old_price' => $oldPrice > $price ? round($oldPrice, 2) : null,
                'discount_percent' => round($discountPercent, 1),
                'cost_price' => $costPrice > 0 ? round($costPrice, 2) : null,
                'stock' => (int) ($product->stock ?? 0),
                'is_in_promotion' => $isInPromo,
                'margin_percent' => $marginPercent,
                'net_profit_per_unit' => $netProfit,
                'margin_status' => $marginStatus,
            ];
        }

        usort($rows, static fn (array $a, array $b) => [$b['discount_percent'], $b['stock']] <=> [$a['discount_percent'], $a['stock']]);

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $credentials
     * @return array{supported: bool, items: array<int, array<string, mixed>>, note: ?string}
     */
    private function fetchWbPromotions(array $credentials): array
    {
        $apiKey = trim((string) ($credentials['api_key'] ?? ''));
        if ($apiKey === '') {
            return ['supported' => true, 'items' => [], 'note' => 'Не настроен API-ключ Wildberries.'];
        }

        try {
            $resp = WildberriesRequest::authorize(
                Http::acceptJson()->connectTimeout(4)->timeout(10),
                $apiKey
            )->get('https://dp-calendar-api.wildberries.ru/api/v1/calendar/promotions', [
                'startDateTime' => now()->subDays(7)->utc()->format('Y-m-d\TH:i:s\Z'),
                'endDateTime' => now()->addDays(45)->utc()->format('Y-m-d\TH:i:s\Z'),
                'allPromo' => 'false',
                'limit' => 50,
                'offset' => 0,
            ]);

            if (! $resp->successful()) {
                return [
                    'supported' => true,
                    'items' => [],
                    'note' => 'WB API календаря акций не ответил (проверьте право токена «Цены и скидки»).',
                ];
            }

            $promos = $resp->json('data.promotions') ?? [];
            $items = [];
            if (is_array($promos)) {
                foreach ($promos as $row) {
                    if (! is_array($row)) {
                        continue;
                    }
                    $items[] = [
                        'id' => (string) ($row['id'] ?? ''),
                        'name' => (string) ($row['name'] ?? 'Акция WB'),
                        'type' => (string) ($row['type'] ?? 'regular'),
                        'start_date' => $row['startDateTime'] ?? null,
                        'end_date' => $row['endDateTime'] ?? null,
                        'in_action_count' => (int) ($row['inPromoActionTotal'] ?? 0),
                        'candidates_count' => (int) ($row['notInPromoActionTotal'] ?? 0),
                    ];
                }
            }

            return ['supported' => true, 'items' => $items, 'note' => null];
        } catch (\Throwable $e) {
            Log::warning('PromotionsHubService WB error', ['error' => $e->getMessage()]);

            return ['supported' => true, 'items' => [], 'note' => 'Календарь акций WB временно недоступен.'];
        }
    }

    /**
     * @param  array<string, mixed>  $credentials
     * @return array{supported: bool, items: array<int, array<string, mixed>>, note: ?string}
     */
    private function fetchOzonPromotions(array $credentials): array
    {
        $clientId = trim((string) ($credentials['client_id'] ?? ''));
        $apiKey = trim((string) ($credentials['api_key'] ?? ''));
        if ($clientId === '' || $apiKey === '') {
            return ['supported' => true, 'items' => [], 'note' => 'Не настроены ключи Ozon.'];
        }

        try {
            $resp = Http::acceptJson()
                ->withHeaders(['Client-Id' => $clientId, 'Api-Key' => $apiKey])
                ->connectTimeout(4)
                ->timeout(10)
                ->get('https://api-seller.ozon.ru/v1/actions');

            if (! $resp->successful()) {
                return [
                    'supported' => true,
                    'items' => [],
                    'note' => 'Ozon API акций не ответил (проверьте права API-ключа).',
                ];
            }

            $items = [];
            foreach ((array) ($resp->json('result') ?? []) as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $items[] = [
                    'id' => (string) ($row['id'] ?? ''),
                    'name' => (string) ($row['title'] ?? 'Акция Ozon'),
                    'type' => (string) ($row['action_type'] ?? 'action'),
                    'start_date' => $row['date_start'] ?? null,
                    'end_date' => $row['date_end'] ?? null,
                    'in_action_count' => (int) ($row['participating_products_count'] ?? 0),
                    'candidates_count' => (int) ($row['potential_products_count'] ?? 0),
                ];
            }

            return ['supported' => true, 'items' => $items, 'note' => null];
        } catch (\Throwable $e) {
            Log::warning('PromotionsHubService Ozon error', ['error' => $e->getMessage()]);

            return ['supported' => true, 'items' => [], 'note' => 'Календарь акций Ozon временно недоступен.'];
        }
    }

    /**
     * @param  array<string, mixed>  $credentials
     * @return array{supported: bool, items: array<int, array<string, mixed>>, note: ?string}
     */
    private function fetchYandexPromotions(array $credentials): array
    {
        $token = trim((string) ($credentials['token'] ?? $credentials['api_key'] ?? ''));
        $businessId = trim((string) ($credentials['business_id'] ?? ''));
        if ($token === '' || $businessId === '') {
            return [
                'supported' => true,
                'items' => [],
                'note' => 'Для загрузки календаря акций Яндекс Маркета требуется business_id в настройках интеграции.',
            ];
        }

        try {
            $resp = Http::acceptJson()
                ->withHeaders(['Api-Key' => $token])
                ->connectTimeout(4)
                ->timeout(10)
                ->post("https://api.partner.market.yandex.ru/businesses/{$businessId}/promos", [
                    'participation' => 'PARTICIPATING_NOW',
                ]);

            if (! $resp->successful()) {
                return ['supported' => true, 'items' => [], 'note' => 'Яндекс Маркет не вернул список акций.'];
            }

            $items = [];
            foreach ((array) ($resp->json('result.promos') ?? []) as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $items[] = [
                    'id' => (string) ($row['id'] ?? ''),
                    'name' => (string) ($row['name'] ?? 'Акция ЯМ'),
                    'type' => (string) ($row['mechanicsInfo']['type'] ?? 'promo'),
                    'start_date' => $row['period']['dateTimeFrom'] ?? null,
                    'end_date' => $row['period']['dateTimeTo'] ?? null,
                    'in_action_count' => (int) ($row['assortmentInfo']['activeOffers'] ?? 0),
                    'candidates_count' => (int) ($row['assortmentInfo']['potentialOffers'] ?? 0),
                ];
            }

            return ['supported' => true, 'items' => $items, 'note' => null];
        } catch (\Throwable $e) {
            Log::warning('PromotionsHubService YM error', ['error' => $e->getMessage()]);

            return ['supported' => true, 'items' => [], 'note' => 'Календарь акций Яндекс Маркета временно недоступен.'];
        }
    }

    private function normalizeSearch(string $value): string
    {
        $lower = mb_strtolower(trim($value));

        return str_replace(['х', '×', 'ё'], ['x', 'x', 'е'], $lower);
    }

    private function normalizeMarketplace(string $marketplace): string
    {
        return match (strtolower(trim($marketplace))) {
            'yandex', 'yandex_market', 'ym' => 'yandex_market',
            default => strtolower(trim($marketplace)),
        };
    }
}
