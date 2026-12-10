<?php

namespace App\Domains\Uzum;

use App\Domains\Marketplace\Contracts\MarketplaceInterface;
use App\Domains\Uzum\Api\FinanceApi;
use App\Domains\Uzum\Api\ProductsApi;
use App\Domains\Uzum\Api\UzumClient;
use App\Models\Integration;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Адаптер маркетплейса Uzum Market.
 *
 * Phase 1: товары + входные данные для юнит-экономики.
 * Все экономические числа (commission, purchasePrice, paidStorageAmount,
 * returnedPercentage, quantitySold) приходят готовыми в SkuForTable
 * из одного эндпоинта GET /v1/product/shop/{shopId}.
 */
class UzumMarketplace implements MarketplaceInterface
{
    private UzumClient $client;
    private ProductsApi $products;
    private FinanceApi $finance;
    private ?Integration $integration;
    /** @var array<string, mixed> */
    private array $credentials;

    public function __construct(array $credentials = [], ?Integration $integration = null)
    {
        $resolved = $integration?->resolveCredentials() ?? [];
        $merged = array_merge($resolved, array_filter($credentials, fn ($v) => $v !== null && $v !== ''));
        $apiKey = $merged['api_key'] ?? config('services.uzum.api_key');
        $this->credentials = $merged;
        $this->client = new UzumClient($apiKey);
        $this->products = new ProductsApi($this->client);
        $this->finance = new FinanceApi($this->client);
        $this->integration = $integration;
    }

    public function getName(): string
    {
        return 'Uzum';
    }

    public function getCode(): string
    {
        return 'uzum';
    }

    public function testConnection(Integration $integration): bool
    {
        try {
            return ! empty($this->products->getShops());
        } catch (\Throwable $e) {
            Log::warning('Uzum testConnection failed', ['error' => $e->getMessage()]);
            return false;
        }
    }

    public function getSupportedSchemes(): array
    {
        return ['FBS', 'FBO', 'DBS'];
    }

    /**
     * Остатки FBO и FBS по магазину из официального Seller OpenAPI:
     * - FBO: quantityAvailableByStockType.fbo / quantityActive из /v1/product/shop/{shopId}
     * - FBS/DBS: /v3/fbs/sku/stocks (курсорный обход) с фолбэком на quantityFbs.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getInventory(): array
    {
        $shopId = $this->resolveShopId();
        if (! $shopId) {
            Log::warning('Uzum getInventory: shopId не найден');
            return [];
        }

        $products = $this->getProducts();
        if ($products === []) {
            return [];
        }

        $fbsBySkuId = [];
        try {
            foreach ($this->products->getFbsStocks(100) as $row) {
                $skuId = (int) ($row['skuId'] ?? 0);
                if ($skuId > 0) {
                    $fbsBySkuId[$skuId] = $row;
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Uzum getInventory: не удалось загрузить FBS stocks v3', ['error' => $e->getMessage()]);
        }

        $inventory = [];
        foreach ($products as $product) {
            $sku = (string) ($product['sku'] ?? '');
            if ($sku === '') {
                continue;
            }
            $uzum = is_array($product['uzum_data'] ?? null) ? $product['uzum_data'] : [];
            $skuId = (int) ($uzum['sku_id'] ?? 0);
            $byType = is_array($uzum['quantity_available_by_stock_type'] ?? null)
                ? $uzum['quantity_available_by_stock_type']
                : [];

            $fboQty = (int) ($byType['fbo'] ?? $uzum['quantity_active'] ?? 0);
            $fbsInfo = $skuId > 0 ? ($fbsBySkuId[$skuId] ?? null) : null;
            $fbsQty = $fbsInfo !== null
                ? (int) ($fbsInfo['amount'] ?? 0)
                : (int) ($byType['fbs'] ?? $uzum['quantity_fbs'] ?? 0);
            $fbsLinked = (bool) ($fbsInfo['fbsLinked'] ?? $fbsInfo['dbsLinked'] ?? false) || $fbsQty > 0;
            $avgDailySales = isset($uzum['avgd_sales']) && is_numeric($uzum['avgd_sales'])
                ? (float) $uzum['avgd_sales']
                : null;

            // На Uzum при совмещении схем приоритет у FBO; если FBO=0 и товар привязан к FBS —
            // спрос относим к FBS.
            $includeFbo = $fboQty > 0 || ! $fbsLinked;
            if ($includeFbo) {
                $inventory[] = [
                    'sku' => $sku,
                    'warehouse_id' => 'uzum_fbo_' . $shopId,
                    'warehouse_name' => 'Фулфилмент Uzum (FBO)',
                    'fulfillment_type' => 'FBO',
                    'quantity' => $fboQty,
                    'average_daily_sales' => $avgDailySales,
                    'marketplace' => 'uzum',
                ];
            }

            if ($fbsLinked) {
                $inventory[] = [
                    'sku' => $sku,
                    'warehouse_id' => 'uzum_fbs_' . $shopId,
                    'warehouse_name' => 'Склад продавца (FBS)',
                    'fulfillment_type' => 'FBS',
                    'quantity' => $fbsQty,
                    'average_daily_sales' => $fboQty > 0 ? 0.0 : $avgDailySales,
                    'marketplace' => 'uzum',
                ];
            }
        }

        return $inventory;
    }

    /**
     * Получить товары: разворачиваем карточки в строки по каждому SKU.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getProducts(): array
    {
        $shopId = $this->resolveShopId();
        if (! $shopId) {
            Log::warning('Uzum getProducts: shopId не найден');
            return [];
        }

        $result = [];
        $page = 0;
        $size = 100;
        $guard = 0;
        $cabinetToken = trim((string) ($this->credentials['cabinet_access_token'] ?? ''));
        $cabinetBaseUrl = rtrim(
            trim((string) ($this->credentials['cabinet_base_url'] ?? config('services.uzum.cabinet_base_url', 'https://api-business.uzum.uz'))),
            '/'
        );
        /** @var array<int, ?string> $descriptionCache */
        $descriptionCache = [];

        do {
            $batch = $this->products->getProducts($shopId, $page, $size);
            $cards = $batch['productList'] ?? [];

            foreach ($cards as $card) {
                $description = null;
                $pid = isset($card['productId']) && is_numeric($card['productId']) ? (int) $card['productId'] : 0;
                if ($cabinetToken !== '' && $pid > 0) {
                    if (! array_key_exists($pid, $descriptionCache)) {
                        $descriptionCache[$pid] = $this->fetchCabinetProductDescription($cabinetBaseUrl, $cabinetToken, $shopId, $pid);
                    }
                    $description = $descriptionCache[$pid];
                }

                foreach (($card['skuList'] ?? []) as $sku) {
                    $row = $this->mapSkuToProduct($card, $sku, $shopId, $description);
                    if ($row !== null) {
                        $result[] = $row;
                    }
                }
            }

            $page++;
            $guard++;
            $fetched = count($cards);
        } while ($fetched >= 1 && $fetched >= $size && $guard < 200);

        return $result;
    }

    /**
     * Фактический финансовый разбор по productId за последние $days дней
     * (commission, logisticDeliveryFee, purchasePrice, sellerProfit).
     * Источник логистики для юнит-экономики. Пусто, если у магазина нет финданных.
     *
     * @return array<int, array<string, float|int>>  ключ — productId
     */
    public function getFinanceByProduct(int $days = 30): array
    {
        $shopId = $this->resolveShopId();
        if (! $shopId) {
            return [];
        }
        $toMs = (int) (now()->timestamp * 1000);
        $fromMs = (int) (now()->subDays($days)->timestamp * 1000);

        try {
            return $this->finance->aggregateOrdersByProduct($shopId, $fromMs, $toMs);
        } catch (\Throwable $e) {
            Log::warning('Uzum getFinanceByProduct failed', ['error' => $e->getMessage()]);
            return [];
        }
    }

    /**
     * Резолв shopId: приоритетно из client_id (выбранный магазин в Sellico),
     * затем из settings['uzum_shop_id'], и только потом фолбэк на GET /v1/shops.
     */
    private function resolveShopId(): ?int
    {
        $clientId = trim((string) ($this->credentials['client_id'] ?? $this->integration?->credentials['client_id'] ?? ''));
        if ($clientId !== '' && ctype_digit($clientId) && (int) $clientId > 0) {
            return (int) $clientId;
        }

        $settings = $this->integration?->settings ?? [];
        if (! empty($settings['uzum_shop_id'])) {
            return (int) $settings['uzum_shop_id'];
        }

        $shops = $this->products->getShops();
        if (empty($shops)) {
            return null;
        }

        $shopId = (int) ($shops[0]['id'] ?? 0);
        if ($shopId <= 0) {
            return null;
        }

        // Кэшируем в настройках интеграции, чтобы не дёргать /v1/shops каждый раз.
        if ($this->integration) {
            $settings['uzum_shop_id'] = $shopId;
            $this->integration->forceFill(['settings' => $settings])->saveQuietly();
        }

        return $shopId;
    }

    /**
     * SellerProductCard + SkuForTable -> общая форма строки товара.
     *
     * @return array<string, mixed>|null
     */
    private function mapSkuToProduct(array $card, array $sku, int $shopId, ?string $cabinetDescription = null): ?array
    {
        $skuId = $sku['skuId'] ?? null;
        // trim обязателен: продавцы вводят артикул с ведущим/хвостовым пробелом,
        // и без нормализации синк создавал дубль-строку, а старая замерзала
        // с протухшей ценой («в селике 13670, по факту 13810», int 78/93).
        $code = trim((string) ($sku['sellerItemCode'] ?? $sku['article'] ?? ($skuId !== null ? (string) $skuId : '')));
        if ($code === '') {
            return null;
        }

        $byStockType = is_array($sku['quantityAvailableByStockType'] ?? null)
            ? $sku['quantityAvailableByStockType']
            : [];
        $quantityActive = (int) ($byStockType['fbo'] ?? $sku['quantityActive'] ?? 0);
        $quantityFbs = (int) ($byStockType['fbs'] ?? $sku['quantityFbs'] ?? 0);

        // Живой OpenAPI /v1/product/shop/{shopId} отдаёт skuDimension в мм и граммах —
        // ровно в тех единицах, которые читает UnitEconomicsCacheService (depth/width/height/weight).
        $rawDim = is_array($sku['skuDimension'] ?? null) ? $sku['skuDimension'] : null;
        $dimensions = $rawDim ? array_filter([
            'depth' => is_numeric($rawDim['length'] ?? null) && (float) $rawDim['length'] > 0 ? (float) $rawDim['length'] : null,
            'width' => is_numeric($rawDim['width'] ?? null) && (float) $rawDim['width'] > 0 ? (float) $rawDim['width'] : null,
            'height' => is_numeric($rawDim['height'] ?? null) && (float) $rawDim['height'] > 0 ? (float) $rawDim['height'] : null,
            'weight' => is_numeric($rawDim['weight'] ?? null) && (float) $rawDim['weight'] > 0 ? (float) $rawDim['weight'] : null,
        ], fn ($v) => $v !== null) : [];

        $image = $card['image'] ?? $card['previewImg'] ?? $sku['previewImage'] ?? null;
        $productId = isset($card['productId']) && is_numeric($card['productId']) ? (int) $card['productId'] : null;
        $commission = isset($sku['commission'])
            ? (float) $sku['commission']
            : (isset($card['commissionDto']['minCommission']) ? (float) $card['commissionDto']['minCommission'] : (isset($card['commission']) ? (float) $card['commission'] : null));

        $characteristics = $this->buildCharacteristics($card, $sku, $dimensions, $quantityActive, $quantityFbs, $commission);

        return [
            'sku' => (string) $code,
            'vendor_code' => isset($sku['article']) ? trim((string) $sku['article']) : null,
            'marketplace_id' => $skuId !== null ? (string) $skuId : null,
            // Реальное название товара: productTitle/card.title (описательное),
            // фолбэк на skuFullTitle (код «НБК-…»). sku остаётся артикулом (sellerItemCode).
            'name' => $sku['productTitle'] ?? $card['title'] ?? $sku['skuFullTitle'] ?? $sku['skuTitle'] ?? null,
            'barcode' => isset($sku['barcode']) ? (string) $sku['barcode'] : null,
            'price' => (float) ($sku['price'] ?? 0),
            'old_price' => null,
            // products.cost_price NOT NULL (default 0) — null нельзя; purchasePrice у Uzum часто пуст.
            'cost_price' => isset($sku['purchasePrice']) ? (float) $sku['purchasePrice'] : 0.0,
            'stock' => $quantityActive + $quantityFbs,
            'category' => $card['category'] ?? null,
            'brand' => null,
            'images' => $image ? [$image] : [],
            'description' => $cabinetDescription,
            'url' => $productId ? "https://uzum.uz/ru/product/{$productId}" : null,
            'characteristics' => $characteristics !== [] ? $characteristics : null,
            'rating' => is_numeric($card['rating'] ?? null) ? (float) $card['rating'] : null,
            'reviews_count' => isset($card['feedbackQuantity']) && is_numeric($card['feedbackQuantity']) ? (int) $card['feedbackQuantity'] : 0,
            'depth' => $dimensions['depth'] ?? null,
            'width' => $dimensions['width'] ?? null,
            'height' => $dimensions['height'] ?? null,
            'weight' => $dimensions['weight'] ?? null,
            'commission' => $commission,
            'avg_daily_sales' => isset($sku['avgdsales']) && is_numeric($sku['avgdsales']) ? (float) $sku['avgdsales'] : null,
            'turnover_days' => isset($sku['turnover']) && is_numeric($sku['turnover']) ? (float) $sku['turnover'] : null,
            'fulfillment_type' => $quantityFbs > 0 && $quantityActive === 0 ? 'FBS' : 'FBO',
            'marketplace' => 'uzum',
            // Полный набор полей SkuForTable + расширенные поля живого OpenAPI.
            'uzum_data' => array_filter([
                'shop_id' => $shopId,
                'product_id' => $card['productId'] ?? null,
                'sku_id' => $skuId,
                'commission' => isset($sku['commission']) ? (float) $sku['commission'] : ($card['commissionDto']['minCommission'] ?? $card['commission'] ?? null),
                'purchase_price' => isset($sku['purchasePrice']) ? (float) $sku['purchasePrice'] : null,
                'paid_storage_amount' => isset($sku['paidStorageAmount']) ? (float) $sku['paidStorageAmount'] : null,
                'paid_storage_price_item' => isset($sku['paidStoragePriceItem']) ? (float) $sku['paidStoragePriceItem'] : null,
                'pstorage' => (bool) ($sku['pstorage'] ?? false),
                'returned_percentage' => isset($sku['returnedPercentage']) ? (float) $sku['returnedPercentage'] : null,
                'quantity_sold' => isset($sku['quantitySold']) ? (int) $sku['quantitySold'] : null,
                'quantity_returned' => isset($sku['quantityReturned']) ? (int) $sku['quantityReturned'] : null,
                'quantity_active' => $quantityActive,
                'quantity_fbs' => $quantityFbs,
                'quantity_available_by_stock_type' => $byStockType !== [] ? $byStockType : ['fbo' => $quantityActive, 'fbs' => $quantityFbs],
                'quantity_reserved' => isset($card['quantityReserved']) ? (int) $card['quantityReserved'] : null,
                'avgd_sales' => $sku['avgdsales'] ?? null,
                'avgd_quantity' => $sku['avgdquantity'] ?? null,
                'turnover' => $sku['turnover'] ?? null,
                'dimensional_group' => $sku['dimensionalGroup'] ?? null,
                'dimensions' => $dimensions !== [] ? $dimensions : null,
                'characteristics_list' => is_array($sku['characteristicsList'] ?? null) ? $sku['characteristicsList'] : null,
                'viewers' => isset($card['viewers']) && is_numeric($card['viewers']) ? (int) $card['viewers'] : null,
                'conversion' => isset($card['conversion']) && is_numeric($card['conversion']) ? (float) $card['conversion'] : null,
                'roi' => isset($card['roi']) && is_numeric($card['roi']) ? (float) $card['roi'] : null,
                'feedback_quantity' => isset($card['feedbackQuantity']) && is_numeric($card['feedbackQuantity']) ? (int) $card['feedbackQuantity'] : null,
                'rank_info' => is_array($sku['rankInfo'] ?? $card['rankInfo'] ?? null) ? ($sku['rankInfo'] ?? $card['rankInfo']) : null,
                'forecast_out_of_stock' => isset($sku['forecastOutOfStock']) ? (bool) $sku['forecastOutOfStock'] : null,
                'is_illiquid' => isset($card['isIlliquid']) ? (bool) $card['isIlliquid'] : null,
                'all_filters_filled' => isset($card['allFiltersFilled']) ? (bool) $card['allFiltersFilled'] : null,
                'special_offer' => is_array($sku['specialOffer'] ?? null) ? $sku['specialOffer'] : null,
                'promotion_status' => $card['promotionStatus'] ?? null,
                'ikpu' => $sku['ikpu'] ?? null,
                'article' => $sku['article'] ?? null,
                'seller_item_code' => $sku['sellerItemCode'] ?? null,
            ], fn ($v) => $v !== null),
        ];
    }

    /**
     * Собрать структурированный список характеристик из реальных полей Uzum OpenAPI.
     *
     * @param  array<string, mixed>  $card
     * @param  array<string, mixed>  $sku
     * @param  array<string, float>  $dimensions
     * @return array<int, array{name: string, value: string}>
     */
    private function buildCharacteristics(
        array $card,
        array $sku,
        array $dimensions,
        int $quantityActive,
        int $quantityFbs,
        ?float $commission
    ): array {
        $items = [];
        $seen = [];

        $push = static function (string $name, ?string $value) use (&$items, &$seen): void {
            $n = trim($name);
            $v = trim((string) ($value ?? ''));
            if ($n === '' || $v === '') {
                return;
            }
            $key = mb_strtolower($n);
            if (isset($seen[$key])) {
                return;
            }
            $seen[$key] = true;
            $items[] = ['name' => $n, 'value' => $v];
        };

        if (is_array($sku['characteristicsList'] ?? null)) {
            foreach ($sku['characteristicsList'] as $char) {
                if (! is_array($char)) {
                    continue;
                }
                $titleObj = $char['characteristicTitle'] ?? $char['title'] ?? null;
                $valueObj = $char['characteristicValue'] ?? $char['value'] ?? null;

                $title = is_array($titleObj)
                    ? (string) ($titleObj['ru'] ?? $titleObj['uz'] ?? '')
                    : (string) ($titleObj ?? '');
                $val = is_array($valueObj)
                    ? (string) ($valueObj['ru'] ?? $valueObj['uz'] ?? '')
                    : (string) ($valueObj ?? '');

                $push($title, $val);
            }
        }

        if (! empty($sku['barcode'])) {
            $push('Штрихкод', (string) $sku['barcode']);
        }
        if (! empty($sku['ikpu'])) {
            $push('ИКПУ', (string) $sku['ikpu']);
        }
        if ($quantityActive > 0 && $quantityFbs > 0) {
            $push('Тип доставки', "FBO ({$quantityActive} шт) + FBS ({$quantityFbs} шт)");
        } elseif ($quantityFbs > 0) {
            $push('Тип доставки', 'FBS');
        } else {
            $push('Тип доставки', 'FBO');
        }
        if (isset($dimensions['depth'], $dimensions['width'], $dimensions['height'])) {
            $push(
                'Габариты (Д×Ш×В)',
                sprintf('%g × %g × %g мм', $dimensions['depth'], $dimensions['width'], $dimensions['height'])
            );
        }
        if (isset($dimensions['weight'])) {
            $push('Вес', sprintf('%g г', $dimensions['weight']));
        }
        if (! empty($sku['dimensionalGroup'])) {
            $dimGroupMap = [
                'SGT' => 'СГТ (среднегабаритный)',
                'MGT' => 'МГТ (малогабаритный)',
                'KGT' => 'КГТ (крупногабаритный)',
            ];
            $rawGroup = strtoupper((string) $sku['dimensionalGroup']);
            $push('Размерная группа', $dimGroupMap[$rawGroup] ?? (string) $sku['dimensionalGroup']);
        }
        if ($commission !== null && $commission > 0) {
            $push('Комиссия Uzum', rtrim(rtrim(number_format($commission, 2, '.', ''), '0'), '.').'%');
        }
        if (! empty($card['productId'])) {
            $push('ID товара Uzum', (string) $card['productId']);
        }

        return $items;
    }

    /**
     * Получить полное описание карточки через Контур B (API кабинета продавца),
     * если подключена активная сессия кабинета. Мягко возвращает null при отказе.
     */
    private function fetchCabinetProductDescription(string $baseUrl, string $cabinetToken, int $shopId, int $productId): ?string
    {
        try {
            $response = Http::withHeaders([
                'Authorization' => 'Bearer '.$cabinetToken,
                'Accept' => 'application/json',
                'User-Agent' => 'Sellico-Uzum/1.0',
            ])->connectTimeout(5)->timeout(10)->get(
                "{$baseUrl}/api/seller/shop/{$shopId}/product",
                ['productId' => $productId]
            );

            if (! $response->successful()) {
                return null;
            }

            $json = $response->json();
            $payload = is_array($json) ? ($json['payload'] ?? $json['data'] ?? $json) : [];
            if (! is_array($payload)) {
                return null;
            }

            $raw = $payload['description'] ?? $payload['shortDescription'] ?? null;
            if (is_array($raw)) {
                $raw = $raw['ru'] ?? $raw['uz'] ?? null;
            }
            if (! is_string($raw) || trim($raw) === '') {
                return null;
            }

            $clean = trim(html_entity_decode(strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>', '</li>'], "\n", $raw)), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $clean = preg_replace("/\n{3,}/", "\n\n", $clean) ?? $clean;

            return $clean !== '' ? $clean : null;
        } catch (\Throwable $e) {
            Log::debug('Uzum Contour B product description fetch skipped', [
                'shop_id' => $shopId,
                'product_id' => $productId,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }
}
