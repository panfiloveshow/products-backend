<?php

namespace Tests\Unit;

use App\Domains\Uzum\Api\FinanceApi;
use App\Domains\Uzum\Api\UzumClient;
use App\Domains\Uzum\UzumMarketplace;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class UzumMarketplaceDirectApiTest extends TestCase
{
    public function test_products_map_sku_dimensions_and_live_openapi_fields(): void
    {
        Http::fake([
            'https://api-seller.uzum.uz/api/seller-openapi/v1/product/shop/93581*' => Http::response([
                'totalProductsAmount' => 1,
                'productList' => [
                    [
                        'productId' => 2285163,
                        'category' => 'Chop etish uchun qogʻoz',
                        'rating' => '4.7',
                        'feedbackQuantity' => 15,
                        'viewers' => 282,
                        'conversion' => 10.99,
                        'roi' => '274.63',
                        'quantityReserved' => 2,
                        'allFiltersFilled' => true,
                        'isIlliquid' => false,
                        'promotionStatus' => 'PROMOTION_UNAVAILABLE',
                        'title' => 'Kassa kirim lentasi',
                        'image' => 'https://images.uzum.uz/img.jpg',
                        'skuList' => [
                            [
                                'skuId' => 8192046,
                                'sellerItemCode' => '3-02/3813-1',
                                'productTitle' => 'Kassa kirim lentasi',
                                'barcode' => 1000081920463,
                                'price' => 20910,
                                'commission' => 5.5,
                                'quantityActive' => 1,
                                'quantityFbs' => 0,
                                'quantityAvailableByStockType' => ['fbo' => 1, 'fbs' => 0],
                                'avgdsales' => 0.5,
                                'skuDimension' => [
                                    'length' => 147,
                                    'width' => 111,
                                    'height' => 36,
                                    'weight' => 315,
                                ],
                                'characteristicsList' => [
                                    [
                                        'characteristicTitle' => ['uz' => 'Rang', 'ru' => 'Цвет'],
                                        'characteristicValue' => ['uz' => 'Oq', 'ru' => 'Белый'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ], 200),
            'https://api-seller.uzum.uz/api/seller-openapi/v3/fbs/sku/stocks*' => Http::response([
                'payload' => [
                    'skuAmountList' => [
                        [
                            'skuId' => 8192046,
                            'amount' => 4,
                            'fbsLinked' => true,
                            'dbsLinked' => false,
                        ],
                    ],
                ],
            ], 200),
        ]);

        $mp = new UzumMarketplace(['api_key' => 'test-key', 'client_id' => '93581']);
        $products = $mp->getProducts();

        Http::assertSent(static function ($request): bool {
            return str_contains($request->url(), '/v1/product/shop/93581')
                && $request->hasHeader('Accept-Language', 'ru-RU');
        });

        $this->assertCount(1, $products);
        $this->assertSame(147.0, $products[0]['depth']);
        $this->assertSame(111.0, $products[0]['width']);
        $this->assertSame(36.0, $products[0]['height']);
        $this->assertSame(315.0, $products[0]['weight']);
        $this->assertSame(5.5, $products[0]['commission']);
        $this->assertSame(0.5, $products[0]['avg_daily_sales']);
        $uzum = $products[0]['uzum_data'];
        $this->assertSame(93581, $uzum['shop_id']);
        $this->assertSame([
            'depth' => 147.0,
            'width' => 111.0,
            'height' => 36.0,
            'weight' => 315.0,
        ], $uzum['dimensions']);
        $this->assertSame(282, $uzum['viewers']);
        $this->assertSame(10.99, $uzum['conversion']);
        $this->assertSame(15, $uzum['feedback_quantity']);
        $this->assertCount(1, $uzum['characteristics_list']);

        $inventory = $mp->getInventory();
        $this->assertCount(2, $inventory);
        $this->assertSame('uzum_fbo_93581', $inventory[0]['warehouse_id']);
        $this->assertSame(1, $inventory[0]['quantity']);
        $this->assertSame('uzum_fbs_93581', $inventory[1]['warehouse_id']);
        $this->assertSame(4, $inventory[1]['quantity']);
    }

    public function test_finance_api_passes_string_shop_ids_and_excludes_duplicate_logistics_from_expenses(): void
    {
        Http::fake([
            'https://api-seller.uzum.uz/api/seller-openapi/v1/finance/orders*' => Http::response([
                'orderItems' => [
                    [
                        'productId' => 2314477,
                        'status' => 'PROCESSING',
                        'sellPrice' => 36640,
                        'amount' => 2,
                        'amountReturns' => 0,
                        'commission' => 7694,
                        'logisticDeliveryFee' => 10500,
                        'purchasePrice' => 20000,
                        'sellerProfit' => 55086,
                    ],
                    [
                        'productId' => 2314477,
                        'status' => 'CANCELED',
                        'sellPrice' => 36640,
                        'amount' => 0,
                        'amountReturns' => 1,
                        'commission' => 0,
                        'logisticDeliveryFee' => 0,
                        'purchasePrice' => 20000,
                        'sellerProfit' => 0,
                    ],
                ],
            ], 200),
            'https://api-seller.uzum.uz/api/seller-openapi/v1/finance/expenses*' => Http::response([
                'payload' => [
                    'payments' => [
                        [
                            'source' => 'Logistika',
                            'code' => 'logistics-volume',
                            'name' => 'Buyurtma № 1 uchun logistika',
                            'paymentPrice' => 5250,
                            'type' => 'OUTCOME',
                            'status' => 'CONFIRMED',
                        ],
                        [
                            'source' => 'Ombor',
                            'code' => 'С000003',
                            'name' => "Saqlash xizmatlari uchun to'lov",
                            'paymentPrice' => 14460,
                            'type' => 'OUTCOME',
                            'status' => 'CONFIRMED',
                        ],
                    ],
                ],
            ], 200),
        ]);

        $finance = new FinanceApi(new UzumClient('test-key'));
        $orders = $finance->aggregateOrdersByProduct(93581, 1700000000000, 1702592000000);
        $expenses = $finance->aggregateNonLogisticsExpenses(93581, 1700000000000, 1702592000000);

        $this->assertSame(73280.0, $orders[2314477]['revenue']);
        $this->assertSame(5250.0, $orders[2314477]['logistics_per_unit']);
        $this->assertSame(27543.0, $orders[2314477]['seller_profit_per_unit']);
        $this->assertSame(20000.0, $orders[2314477]['cost_per_unit']);
        $this->assertSame(1, $orders[2314477]['returns']);
        $this->assertSame(14460.0, $expenses['storage']);
        $this->assertSame(14460.0, $expenses['total']);

        Http::assertSent(fn ($req) => str_contains($req->url(), 'shopIds=93581') && ! str_contains($req->url(), 'shopIds%5B0%5D'));
    }
}
