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
        $costPrice = (float) ($product->cost_price ?? 0);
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

        // Reconcile fixed per-unit overhead against actual unit_economics total_costs_per_unit
        // so simulated profit at current price matches UE 1-to-1 across WB, Ozon, YM, and Uzum.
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
            'name' => (string) ($product->name ?? $sku),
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
