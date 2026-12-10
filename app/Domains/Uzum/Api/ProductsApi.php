<?php

namespace App\Domains\Uzum\Api;

/**
 * Товарные эндпоинты Uzum Seller OpenAPI.
 */
class ProductsApi
{
    public function __construct(private readonly UzumClient $client)
    {
    }

    /**
     * Список собственных магазинов продавца.
     * GET /v1/shops
     *
     * @return array<int, array<string, mixed>>
     */
    public function getShops(): array
    {
        $response = $this->client->get('/v1/shops');

        // Ответ может быть как массивом, так и {data: [...]} / {payload: [...]}
        if (is_array($response)) {
            if (isset($response['data']) && is_array($response['data'])) {
                return $response['data'];
            }
            if (isset($response['payload']) && is_array($response['payload'])) {
                return $response['payload'];
            }
            return $response;
        }

        return [];
    }

    /**
     * Одна страница товаров магазина.
     * GET /v1/product/shop/{shopId}
     *
     * @return array{productList: array<int, array<string, mixed>>, total: int}
     */
    public function getProducts(int $shopId, int $page, int $size = 100, string $filter = 'ALL'): array
    {
        $response = $this->client->get("/v1/product/shop/{$shopId}", [
            'page' => $page,
            'size' => $size,
            'filter' => $filter,
        ]);

        $payload = $response['data'] ?? $response ?? [];

        return [
            'productList' => $payload['productList'] ?? [],
            'total' => (int) ($payload['totalProductsAmount'] ?? 0),
        ];
    }

    /**
     * Остатки FBS/DBS SKU через курсорную пагинацию.
     * GET /v3/fbs/sku/stocks
     *
     * @return array<int, array<string, mixed>>
     */
    public function getFbsStocks(int $size = 100): array
    {
        $size = max(1, min(100, $size));
        $result = [];
        $cursor = 0;
        $guard = 0;

        do {
            $response = $this->client->get('/v3/fbs/sku/stocks', [
                'skuIdFrom' => $cursor,
                'size' => $size,
            ]);

            $payload = $response['payload'] ?? $response['data'] ?? $response ?? [];
            $items = $payload['skuAmountList'] ?? [];

            if (! is_array($items) || $items === []) {
                break;
            }

            $lastSkuId = $cursor;
            foreach ($items as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $result[] = $item;
                $skuId = (int) ($item['skuId'] ?? 0);
                if ($skuId > $lastSkuId) {
                    $lastSkuId = $skuId;
                }
            }

            if ($lastSkuId <= $cursor) {
                break;
            }

            $cursor = $lastSkuId;
            $guard++;
        } while (count($items) >= $size && $guard < 500);

        return $result;
    }

    /**
     * Накладные поставки FBO по магазину.
     * GET /v1/shop/{shopId}/invoice
     *
     * @return array<int, array<string, mixed>>
     */
    public function getFboInvoices(int $shopId, int $page = 0, int $size = 50): array
    {
        $response = $this->client->get("/v1/shop/{$shopId}/invoice", [
            'page' => $page,
            'size' => max(1, min(50, $size)),
        ]);

        if (! is_array($response)) {
            return [];
        }

        if (isset($response['payload']) && is_array($response['payload'])) {
            return $response['payload'];
        }
        if (isset($response['data']) && is_array($response['data'])) {
            return $response['data'];
        }

        return array_is_list($response) ? $response : [];
    }

    /**
     * Состав накладной поставки FBO.
     * GET /v1/shop/{shopId}/invoice/products
     *
     * @return array<int, array<string, mixed>>
     */
    public function getFboInvoiceProducts(int $shopId, int $invoiceId): array
    {
        $response = $this->client->get("/v1/shop/{$shopId}/invoice/products", [
            'invoiceId' => $invoiceId,
        ]);

        if (! is_array($response)) {
            return [];
        }

        if (isset($response['payload']) && is_array($response['payload'])) {
            return $response['payload'];
        }
        if (isset($response['data']) && is_array($response['data'])) {
            return $response['data'];
        }

        return array_is_list($response) ? $response : [];
    }
}
