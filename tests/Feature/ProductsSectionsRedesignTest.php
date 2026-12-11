<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Integration;
use App\Models\Product;
use App\Models\UnitEconomics;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ProductsSectionsRedesignTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_auto_supply_plans_public_routes_are_removed(): void
    {
        config()->set('services.sellico.skip_permission_check', true);

        $this->withHeader('X-Sellico-Workspace', '101')
            ->getJson('/api/auto-supply-plans')
            ->assertNotFound();
    }

    public function test_catalog_health_diagnoses_issues_and_enforces_workspace_isolation(): void
    {
        config()->set('services.sellico.skip_permission_check', true);

        $own = Integration::create([
            'id' => 9101,
            'work_space_id' => 101,
            'name' => 'WB Store',
            'marketplace' => 'wildberries',
            'credentials' => ['api_key' => 'test-wb-key'],
            'is_active' => true,
        ]);

        $foreign = Integration::create([
            'id' => 9202,
            'work_space_id' => 202,
            'name' => 'Other Tenant',
            'marketplace' => 'ozon',
            'credentials' => ['api_key' => 'other-key', 'client_id' => '123'],
            'is_active' => true,
        ]);

        // 1. Dead stock -> dead_stock (frozen_capital = 20 * 10000 = 200000)
        Product::create([
            'integration_id' => $own->id,
            'marketplace' => 'wildberries',
            'sku' => 'DEAD-001',
            'name' => 'Неликвидный товар',
            'price' => 25000,
            'cost_price' => 10000,
            'stock' => 20,
        ]);

        // 2. Unprofitable + high returns + low stock (10 stock / 2 daily = 5 days < 14)
        Product::create([
            'integration_id' => $own->id,
            'marketplace' => 'wildberries',
            'sku' => 'RISK-002',
            'name' => 'Убыточный SKU',
            'price' => 15000,
            'cost_price' => 12000,
            'stock' => 10,
        ]);
        UnitEconomics::create([
            'integration_id' => $own->id,
            'marketplace' => 'wildberries',
            'fulfillment_type' => 'FBO',
            'sku' => 'RISK-002',
            'product_name' => 'Убыточный SKU',
            'price' => 15000,
            'cost_price' => 12000,
            'sales_count' => 60,
            'redemption_rate' => 77.5,
            'margin_percent' => -8.5,
            'net_profit_per_unit' => -1275,
            'commission_percent' => 15,
            'logistics_per_unit' => 2500,
            'is_actual_scheme' => true,
        ]);

        // 3. Healthy SKU
        Product::create([
            'integration_id' => $own->id,
            'marketplace' => 'wildberries',
            'sku' => 'OK-003',
            'name' => 'Здоровый SKU',
            'price' => 40000,
            'cost_price' => 15000,
            'stock' => 100,
        ]);
        UnitEconomics::create([
            'integration_id' => $own->id,
            'marketplace' => 'wildberries',
            'fulfillment_type' => 'FBO',
            'sku' => 'OK-003',
            'product_name' => 'Здоровый SKU',
            'price' => 40000,
            'cost_price' => 15000,
            'sales_count' => 60,
            'redemption_rate' => 97.0,
            'margin_percent' => 34.0,
            'net_profit_per_unit' => 13600,
            'is_actual_scheme' => true,
        ]);

        $response = $this->withHeader('X-Sellico-Workspace', '101')
            ->getJson("/api/catalog-health?integration_id={$own->id}")
            ->assertOk()
            ->assertJsonPath('data.currency', 'RUB')
            ->assertJsonPath('data.summary.total_skus', 3)
            ->assertJsonPath('data.summary.healthy_count', 1)
            ->assertJsonPath('data.summary.dead_stock_count', 1)
            ->assertJsonPath('data.summary.unprofitable_count', 1)
            ->assertJsonPath('data.summary.high_returns_count', 1)
            ->assertJsonPath('data.summary.low_stock_count', 1)
            ->assertJsonPath('data.summary.frozen_capital', 200000);

        // Most severe SKU comes first
        $this->assertSame('RISK-002', $response->json('data.items.0.sku'));

        // Workspace isolation: foreign integration must 404
        $this->withHeader('X-Sellico-Workspace', '101')
            ->getJson("/api/catalog-health?integration_id={$foreign->id}")
            ->assertNotFound();
    }

    public function test_fbs_orders_lists_and_confirms_uzum_orders(): void
    {
        config()->set('services.sellico.skip_permission_check', true);

        $uzum = Integration::create([
            'id' => 9102,
            'work_space_id' => 101,
            'name' => 'Uzum FBS',
            'marketplace' => 'uzum',
            'credentials' => ['api_key' => 'uzum-secret', 'shop_id' => 555],
            'is_active' => true,
        ]);

        Http::fake([
            'https://api-seller.uzum.uz/api/seller-openapi/v2/fbs/orders*' => function ($request) {
                $status = $request->data()['status'] ?? '';
                if ($status === 'CREATED') {
                    return Http::response([
                        'payload' => [
                            'orders' => [[
                                'id' => 881234,
                                'status' => 'CREATED',
                                'dateCreated' => now()->subHours(2)->getTimestampMs(),
                                'acceptUntil' => now()->addHours(10)->getTimestampMs(),
                                'orderItems' => [[
                                    'skuTitle' => 'Termal-58x40',
                                    'productTitle' => 'Термоэтикетка 58x40',
                                    'amount' => 3,
                                    'price' => 20000,
                                ]],
                            ]],
                        ],
                    ]);
                }

                return Http::response(['payload' => ['orders' => []]]);
            },
            'https://api-seller.uzum.uz/api/seller-openapi/v1/fbs/order/881234/confirm' => Http::response(['payload' => ['ok' => true]]),
        ]);

        $this->withHeader('X-Sellico-Workspace', '101')
            ->getJson("/api/fbs-orders?integration_id={$uzum->id}")
            ->assertOk()
            ->assertJsonPath('data.counts.all', 1)
            ->assertJsonPath('data.counts.new', 1)
            ->assertJsonPath('data.items.0.external_id', '881234')
            ->assertJsonPath('data.items.0.total_amount', 60000)
            ->assertJsonPath('data.items.0.actions.can_confirm', true);

        $this->withHeader('X-Sellico-Workspace', '101')
            ->postJson('/api/fbs-orders/881234/confirm', ['integration_id' => $uzum->id])
            ->assertOk()
            ->assertJsonPath('success', true);
    }

    public function test_promotions_hub_simulates_discount_and_protects_margin_on_uzum_apply(): void
    {
        config()->set('services.sellico.skip_permission_check', true);

        $uzum = Integration::create([
            'id' => 9103,
            'work_space_id' => 101,
            'name' => 'Uzum Promo',
            'marketplace' => 'uzum',
            'credentials' => ['api_key' => 'uzum-secret', 'shop_id' => 555],
            'is_active' => true,
        ]);

        // SQLite in-memory keeps the original products.marketplace enum CHECK; PostgreSQL dropped it.
        // PromotionsHubService keys products by integration_id, so we still exercise the full Uzum flow.
        Product::create([
            'integration_id' => $uzum->id,
            'marketplace' => 'wildberries',
            'sku' => 'SKU-UZ-1',
            'name' => 'Этикетка 58x40',
            'price' => 25000,
            'old_price' => 30000,
            'cost_price' => 12000,
            'stock' => 45,
            'uzum_data' => ['sku_id' => 44001],
        ]);
        UnitEconomics::create([
            'integration_id' => $uzum->id,
            'marketplace' => 'wildberries',
            'fulfillment_type' => 'FBO',
            'sku' => 'SKU-UZ-1',
            'product_name' => 'Этикетка 58x40',
            'price' => 25000,
            'cost_price' => 12000,
            'commission_percent' => 10,
            'logistics_per_unit' => 3000,
            'tax_percent' => 4,
            'margin_percent' => 26.0,
            'net_profit_per_unit' => 6500,
            'is_actual_scheme' => true,
        ]);

        // Overview returns discounted SKU
        $this->withHeader('X-Sellico-Workspace', '101')
            ->getJson("/api/promotions?integration_id={$uzum->id}")
            ->assertOk()
            ->assertJsonPath('data.capabilities.direct_price_update', true)
            ->assertJsonPath('data.summary.discounted_skus_count', 1)
            ->assertJsonPath('data.skus.0.sku', 'SKU-UZ-1');

        // Margin guard blocks unprofitable price (14000 -> profit < 0)
        $this->withHeader('X-Sellico-Workspace', '101')
            ->postJson('/api/promotions/uzum/apply-price', [
                'integration_id' => $uzum->id,
                'sku' => 'SKU-UZ-1',
                'sell_price' => 14000,
                'full_price' => 30000,
                'min_margin_percent' => 10,
            ])
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonPath('simulation.policy_status', 'blocked_unprofitable');

        // Safe price passes margin guard and hits Uzum sendPriceData
        Http::fake([
            'https://api-seller.uzum.uz/api/seller-openapi/v1/product/555/sendPriceData' => Http::response(['payload' => ['status' => 'OK']]),
        ]);

        $this->withHeader('X-Sellico-Workspace', '101')
            ->postJson('/api/promotions/uzum/apply-price', [
                'integration_id' => $uzum->id,
                'sku' => 'SKU-UZ-1',
                'sell_price' => 24000,
                'full_price' => 30000,
                'min_margin_percent' => 10,
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertSame(24000.0, (float) Product::where('sku', 'SKU-UZ-1')->first()->price);
    }

    public function test_uzum_simulator_reconciles_logistics_and_catalog_health_handles_overstock_missing_cost_and_duplicates(): void
    {
        config()->set('services.sellico.skip_permission_check', true);

        $uzum = Integration::create([
            'id' => 9104,
            'work_space_id' => 101,
            'name' => 'Uzum QA Audit',
            'marketplace' => 'uzum',
            'credentials' => ['api_key' => 'uzum-secret', 'shop_id' => 555],
            'is_active' => true,
        ]);

        // Duplicate product rows for same SKU should be deduplicated
        Product::create([
            'integration_id' => $uzum->id,
            'marketplace' => 'wildberries',
            'sku' => '8-01/1028',
            'name' => 'Термоэтикетки 75x120 мм',
            'price' => 20380,
            'old_price' => 20380,
            'cost_price' => 7400,
            'stock' => 255,
            'uzum_data' => ['quantity_sold' => 9, 'avgd_sales' => 0.3], // 850 days cover -> overstock
        ]);
        Product::create([
            'integration_id' => $uzum->id,
            'marketplace' => 'ozon', // mirrors prod duplicates with differing marketplace aliases (e.g. yandex vs yandex_market)
            'sku' => '8-01/1028',
            'name' => 'Термоэтикетки 75x120 мм (дубль)',
            'price' => 20380,
            'cost_price' => 7400,
            'stock' => 0,
        ]);

        // SKU without cost_price must NOT be flagged as low_margin / unprofitable
        Product::create([
            'integration_id' => $uzum->id,
            'marketplace' => 'wildberries',
            'sku' => 'NO-COST-1',
            'name' => 'Товар без себестоимости',
            'price' => 15000,
            'cost_price' => 0,
            'stock' => 10,
            'uzum_data' => ['quantity_sold' => 30, 'avgd_sales' => 1.0],
        ]);

        UnitEconomics::create([
            'integration_id' => $uzum->id,
            'marketplace' => 'wildberries',
            'fulfillment_type' => 'FBO',
            'sku' => '8-01/1028',
            'product_name' => 'Термоэтикетки 75x120 мм',
            'price' => 20380,
            'cost_price' => 7400,
            'sales_count' => 154,
            'commission_percent' => 10.5,
            'logistics_cost' => 808500,
            'storage_cost' => 20480,
            'total_costs_per_unit' => 14922.89,
            'net_profit_per_unit' => 5457.11,
            'margin_percent' => 26.78,
            'is_actual_scheme' => true,
        ]);
        UnitEconomics::create([
            'integration_id' => $uzum->id,
            'marketplace' => 'wildberries',
            'fulfillment_type' => 'FBO',
            'sku' => 'NO-COST-1',
            'product_name' => 'Товар без себестоимости',
            'price' => 15000,
            'cost_price' => 0,
            'margin_percent' => 0.0,
            'net_profit_per_unit' => -13.0,
            'is_actual_scheme' => true,
        ]);

        // 1. Simulate at 18000 (lower than 20380): margin must be ~18.48%, NEVER > 26.78%
        $simResp = $this->withHeader('X-Sellico-Workspace', '101')
            ->postJson('/api/promotions/discount-preview', [
                'integration_id' => $uzum->id,
                'sku' => '8-01/1028',
                'target_price' => 18000,
                'min_margin_percent' => 10,
            ])
            ->assertOk();

        $this->assertEqualsWithDelta(18.48, (float) $simResp->json('data.projected_margin_percent'), 0.2);
        $this->assertEqualsWithDelta(3327.01, (float) $simResp->json('data.projected_profit_per_unit'), 1.0);
        $this->assertGreaterThan(5000.0, (float) $simResp->json('data.fixed_costs_per_unit'));

        // 2. Cyrillic 'х' search matches Latin 'x' in promotions overview
        $this->withHeader('X-Sellico-Workspace', '101')
            ->getJson("/api/promotions?integration_id={$uzum->id}&search=" . urlencode('75х120'))
            ->assertOk()
            ->assertJsonCount(1, 'data.skus')
            ->assertJsonPath('data.skus.0.sku', '8-01/1028');

        // 3. Catalog health deduplicates SKUs, counts >=120d overstock in dead_stock & frozen_capital,
        //    and does not misclassify missing-cost SKU as low_margin/unprofitable.
        $health = $this->withHeader('X-Sellico-Workspace', '101')
            ->getJson("/api/catalog-health?integration_id={$uzum->id}")
            ->assertOk()
            ->assertJsonPath('data.summary.total_skus', 2)
            ->assertJsonPath('data.summary.dead_stock_count', 1)
            ->assertJsonPath('data.summary.missing_cost_count', 1)
            ->assertJsonPath('data.summary.low_margin_count', 0)
            ->assertJsonPath('data.summary.unprofitable_count', 0);

        $this->assertEqualsWithDelta(255 * 7400, (float) $health->json('data.summary.frozen_capital'), 0.01);
    }

    public function test_ozon_v4_fbs_orders_parses_object_price_instead_of_one_ruble(): void
    {
        config()->set('services.sellico.skip_permission_check', true);

        $ozon = Integration::create([
            'id' => 9105,
            'work_space_id' => 101,
            'name' => 'Ozon FBS v4',
            'marketplace' => 'ozon',
            'credentials' => ['client_id' => '12345', 'api_key' => 'ozon-secret'],
            'is_active' => true,
        ]);

        Product::create([
            'integration_id' => $ozon->id,
            'marketplace' => 'ozon',
            'sku' => 'TITST14',
            'name' => 'Выхлопная система TITAN',
            'price' => 31064,
            'images' => ['https://cdn1.ozone.ru/s3/multimedia-1/test.jpg'],
        ]);

        Http::fake([
            'https://api-seller.ozon.ru/v4/posting/fbs/list' => Http::response([
                'postings' => [[
                    'posting_number' => '84348490-0165-1',
                    'status' => 'delivered',
                    'in_process_at' => now()->subDays(2)->toIso8601String(),
                    'shipment_date' => now()->subDay()->toIso8601String(),
                    'delivery_method' => ['warehouse' => 'Самара FBS'],
                    'products' => [[
                        'offer_id' => 'TITST14',
                        'name' => 'Комплект выхлопной системы Спорт',
                        'sku' => 6412653486,
                        'quantity' => 2,
                        'price' => ['amount' => '31064', 'currency' => 'RUB'],
                    ]],
                ]],
            ]),
        ]);

        $resp = $this->withHeader('X-Sellico-Workspace', '101')
            ->getJson("/api/fbs-orders?integration_id={$ozon->id}")
            ->assertOk()
            ->assertJsonPath('data.items.0.external_id', '84348490-0165-1')
            ->assertJsonPath('data.items.0.items.0.image_url', 'https://cdn1.ozone.ru/s3/multimedia-1/test.jpg');

        $this->assertEqualsWithDelta(62128.0, (float) $resp->json('data.items.0.total_amount'), 0.01);
        $this->assertEqualsWithDelta(31064.0, (float) $resp->json('data.items.0.items.0.price'), 0.01);
    }

    public function test_fbs_management_supports_ozon_ship_cancel_batch_labels_and_wb_supplies(): void
    {
        config()->set('services.sellico.skip_permission_check', true);

        $ozon = Integration::create([
            'id' => 9106,
            'work_space_id' => 101,
            'name' => 'Ozon Ops',
            'marketplace' => 'ozon',
            'credentials' => ['client_id' => '999', 'api_key' => 'ozon-key'],
            'is_active' => true,
        ]);

        $wb = Integration::create([
            'id' => 9107,
            'work_space_id' => 101,
            'name' => 'WB Ops',
            'marketplace' => 'wildberries',
            'credentials' => ['api_key' => 'wb-key'],
            'is_active' => true,
        ]);

        Http::fake([
            'https://api-seller.ozon.ru/v3/posting/fbs/get' => Http::response([
                'result' => [
                    'posting_number' => '111-0001-1',
                    'status' => 'awaiting_packaging',
                    'is_multibox' => false,
                    'requirements' => ['products_requiring_mandatory_mark' => []],
                    'products' => [['sku' => 555111, 'quantity' => 2]],
                ],
            ]),
            'https://api-seller.ozon.ru/v4/posting/fbs/ship' => Http::response(['result' => ['111-0001-1']]),
            'https://api-seller.ozon.ru/v1/posting/fbs/cancel-reason' => Http::response([
                'Result' => [[
                    'posting_number' => '111-0001-1',
                    'reasons' => [['id' => 352, 'title' => 'Товар закончился на складе']],
                ]],
            ]),
            'https://api-seller.ozon.ru/v2/posting/fbs/cancel-reason/list' => Http::response([
                'result' => [
                    ['id' => 352, 'title' => 'Товар закончился на складе', 'is_available_for_cancellation' => true],
                    ['id' => 400, 'title' => 'Недоступная причина', 'is_available_for_cancellation' => false],
                ],
            ]),
            'https://api-seller.ozon.ru/v2/posting/fbs/cancel' => Http::response(['result' => true]),
            'https://api-seller.ozon.ru/v2/posting/fbs/package-label' => Http::response('%PDF-1.4-OZON-BATCH', 200, ['Content-Type' => 'application/pdf']),
            'https://marketplace-api.wildberries.ru/api/v3/supplies*' => Http::response([
                'supplies' => [
                    ['id' => 'WB-GI-100', 'name' => 'Открытая поставка', 'done' => false, 'createdAt' => now()->toIso8601String()],
                ],
            ]),
            'https://marketplace-api.wildberries.ru/api/marketplace/v3/supplies/WB-GI-100/orders' => Http::response('', 204),
            'https://marketplace-api.wildberries.ru/api/v3/supplies/WB-GI-100/deliver' => Http::response('', 204),
        ]);

        // Ozon ship
        $this->withHeader('X-Sellico-Workspace', '101')
            ->postJson('/api/fbs-orders/111-0001-1/confirm', ['integration_id' => $ozon->id])
            ->assertOk()
            ->assertJsonPath('success', true);

        // Ozon cancel reasons & cancel
        $this->withHeader('X-Sellico-Workspace', '101')
            ->getJson("/api/fbs-orders/cancel-reasons?integration_id={$ozon->id}&order_id=111-0001-1")
            ->assertOk()
            ->assertJsonPath('requires_reason', true)
            ->assertJsonCount(1, 'reasons')
            ->assertJsonPath('reasons.0.id', '352');

        $this->withHeader('X-Sellico-Workspace', '101')
            ->postJson('/api/fbs-orders/111-0001-1/cancel', [
                'integration_id' => $ozon->id,
                'reason_id' => '352',
                'reason' => 'Нет на складе',
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        // Ozon batch labels PDF
        $pdfResp = $this->withHeader('X-Sellico-Workspace', '101')
            ->postJson('/api/fbs-orders/labels/batch', [
                'integration_id' => $ozon->id,
                'order_ids' => ['111-0001-1', '111-0002-1'],
            ])
            ->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $pdfResp->headers->get('Content-Type'));

        // WB list supplies, batch confirm into supply, deliver supply
        $this->withHeader('X-Sellico-Workspace', '101')
            ->getJson("/api/fbs-orders/supplies?integration_id={$wb->id}")
            ->assertOk()
            ->assertJsonPath('items.0.id', 'WB-GI-100');

        $this->withHeader('X-Sellico-Workspace', '101')
            ->postJson('/api/fbs-orders/batch-confirm', [
                'integration_id' => $wb->id,
                'order_ids' => ['70001', '70002'],
            ])
            ->assertOk()
            ->assertJsonPath('data.supply_id', 'WB-GI-100')
            ->assertJsonCount(2, 'data.succeeded');

        $this->withHeader('X-Sellico-Workspace', '101')
            ->postJson('/api/fbs-orders/supplies/WB-GI-100/deliver', ['integration_id' => $wb->id])
            ->assertOk()
            ->assertJsonPath('success', true);
    }

    public function test_promotions_management_enforces_margin_guard_and_activates_or_deactivates_ozon_and_wb(): void
    {
        config()->set('services.sellico.skip_permission_check', true);

        $ozon = Integration::create([
            'id' => 9108,
            'work_space_id' => 101,
            'name' => 'Ozon Promos',
            'marketplace' => 'ozon',
            'credentials' => ['client_id' => '999', 'api_key' => 'ozon-key'],
            'is_active' => true,
        ]);

        Product::create([
            'integration_id' => $ozon->id,
            'marketplace' => 'ozon',
            'marketplace_id' => '444111',
            'ozon_data' => ['product_id' => 444111],
            'sku' => 'OZ-PROMO-1',
            'name' => 'Товар для акции Ozon',
            'price' => 2000,
            'old_price' => 2500,
            'cost_price' => 1200,
            'stock' => 20,
        ]);

        UnitEconomics::create([
            'integration_id' => $ozon->id,
            'marketplace' => 'ozon',
            'fulfillment_type' => 'FBO',
            'sku' => 'OZ-PROMO-1',
            'product_name' => 'Товар для акции Ozon',
            'price' => 2000,
            'cost_price' => 1200,
            'commission_percent' => 15,
            'logistics_per_unit' => 100,
            'total_costs_per_unit' => 1600,
            'net_profit_per_unit' => 400,
            'margin_percent' => 20.0,
            'is_actual_scheme' => true,
        ]);

        Http::fake([
            'https://api-seller.ozon.ru/v1/actions/candidates' => Http::response([
                'result' => [
                    'products' => [[
                        'id' => 444111,
                        'offer_id' => 'OZ-PROMO-1',
                        'price' => 2000,
                        'max_action_price' => 1800,
                        'stock' => 20,
                    ]],
                ],
            ]),
            'https://api-seller.ozon.ru/v1/actions/products/activate' => Http::response([
                'result' => ['product_ids' => [444111], 'rejected' => []],
            ]),
            'https://api-seller.ozon.ru/v1/actions/products/deactivate' => Http::response([
                'result' => ['product_ids' => [444111], 'rejected' => []],
            ]),
        ]);

        // Load candidates with UE calculation
        $this->withHeader('X-Sellico-Workspace', '101')
            ->getJson("/api/promotions/777/products?integration_id={$ozon->id}&mode=candidates&min_margin_percent=10")
            ->assertOk()
            ->assertJsonPath('data.items.0.native_id', '444111')
            ->assertJsonPath('data.items.0.sku', 'OZ-PROMO-1')
            ->assertJsonPath('data.items.0.policy_status', 'ok');

        // Margin guard blocks unprofitable promo price (1300 < costs ~1495)
        $this->withHeader('X-Sellico-Workspace', '101')
            ->postJson('/api/promotions/777/activate', [
                'integration_id' => $ozon->id,
                'min_margin_percent' => 10,
                'items' => [[
                    'native_id' => '444111',
                    'sku' => 'OZ-PROMO-1',
                    'promo_price' => 1300,
                ]],
            ])
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        // Safe promo price (1800 -> ~12.8% margin) activates cleanly
        $this->withHeader('X-Sellico-Workspace', '101')
            ->postJson('/api/promotions/777/activate', [
                'integration_id' => $ozon->id,
                'min_margin_percent' => 10,
                'items' => [[
                    'native_id' => '444111',
                    'sku' => 'OZ-PROMO-1',
                    'promo_price' => 1800,
                    'stock' => 20,
                ]],
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        // Deactivate works cleanly
        $this->withHeader('X-Sellico-Workspace', '101')
            ->postJson('/api/promotions/777/deactivate', [
                'integration_id' => $ozon->id,
                'native_ids' => ['444111'],
            ])
            ->assertOk()
            ->assertJsonPath('success', true);
    }
}
