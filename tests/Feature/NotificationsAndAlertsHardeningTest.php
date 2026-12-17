<?php

namespace Tests\Feature;

use App\Events\ShipmentStatusChanged;
use App\Jobs\GenerateAlertsJob;
use App\Listeners\SendShipmentStatusNotification;
use App\Models\Integration;
use App\Models\InventoryAlert;
use App\Models\InventoryWarehouse;
use App\Models\Product;
use App\Models\Shipment;
use App\Services\InventoryService;
use App\Services\Ozon\OzonCredentialHealthService;
use App\Services\SellicoApiService;
use App\Support\CurrentWorkspace;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class NotificationsAndAlertsHardeningTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_horizon_queues_include_notifications_and_activities(): void
    {
        $queues = config('horizon.defaults.supervisor-1.queue');

        $this->assertContains('default', $queues);
        $this->assertContains('notifications', $queues);
        $this->assertContains('activities', $queues);
    }

    public function test_inventory_generate_alerts_command_runs_successfully(): void
    {
        $this->artisan('inventory:generate-alerts')->assertSuccessful();
    }

    public function test_shipment_webhook_signs_https_payload_and_retries_on_5xx(): void
    {
        config()->set('services.shipments.webhook_url', 'https://hooks.example.com/shipments');
        config()->set('services.shipments.webhook_secret', 'whsec_test_secret');
        config()->set('services.crm.service_token', null);

        $shipment = $this->makeShipment(Shipment::STATUS_SENT);
        $event = new ShipmentStatusChanged($shipment, Shipment::STATUS_APPROVED, Shipment::STATUS_SENT);

        Http::fake([
            'https://hooks.example.com/shipments' => Http::sequence()
                ->push(['ok' => true], 200)
                ->push('Upstream failure', 503),
        ]);

        $listener = new SendShipmentStatusNotification;
        $this->assertSame('notifications', $listener->queue);
        $this->assertSame(3, $listener->tries);
        $this->assertSame([30, 120, 300], $listener->backoff);
        $this->assertSame(30, $listener->timeout);

        $listener->handle($event);

        Http::assertSent(function (HttpClientRequest $request): bool {
            $expectedSignature = 'sha256='.hash_hmac('sha256', $request->body(), 'whsec_test_secret');

            return $request->url() === 'https://hooks.example.com/shipments'
                && $request->hasHeader('X-Webhook-Signature', $expectedSignature)
                && ($request['event'] ?? null) === 'shipment.status_changed';
        });

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('HTTP 503');
        $listener->handle($event);
    }

    public function test_shipment_webhook_blocks_non_https_and_private_ssrf_targets(): void
    {
        config()->set('services.crm.service_token', null);
        $shipment = $this->makeShipment(Shipment::STATUS_SENT);
        $event = new ShipmentStatusChanged($shipment, Shipment::STATUS_APPROVED, Shipment::STATUS_SENT);
        $listener = new SendShipmentStatusNotification;

        foreach ([
            'http://hooks.example.com/shipments',
            'https://localhost/internal',
            'https://127.0.0.1/admin',
            'https://169.254.169.254/latest/meta-data/',
            'https://10.0.0.1/hook',
        ] as $disallowedUrl) {
            Http::fake();
            config()->set('services.shipments.webhook_url', $disallowedUrl);

            $listener->handle($event);

            Http::assertNothingSent();
        }
    }

    public function test_shipment_listener_forwards_critical_and_delivered_statuses_to_crm(): void
    {
        config()->set('services.shipments.webhook_url', null);
        config()->set('services.sellico.base_url', 'https://crm.example.test/api');
        config()->set('services.crm.service_token', 'svc_test_token');

        Http::fake([
            'https://crm.example.test/api/workspaces/77/notifications' => Http::response(['created_count' => 1], 201),
        ]);

        $rejected = $this->makeShipment(Shipment::STATUS_REJECTED, [
            'workspace_id' => 77,
            'created_by' => '42',
            'logistics_approval' => ['comment' => 'Неверная маркировка'],
        ]);

        (new SendShipmentStatusNotification)->handle(
            new ShipmentStatusChanged($rejected, Shipment::STATUS_PENDING_LOGISTICS, Shipment::STATUS_REJECTED)
        );

        Http::assertSent(function (HttpClientRequest $request): bool {
            return $request->url() === 'https://crm.example.test/api/workspaces/77/notifications'
                && $request->hasHeader('Authorization', 'Bearer svc_test_token')
                && ($request['type'] ?? null) === 'shipment_rejected'
                && ($request['user_ids'] ?? null) === [42]
                && ($request['entity_type'] ?? null) === 'shipment';
        });
    }

    public function test_generate_alerts_job_deduplicates_and_resolves_across_workspaces_in_chunks(): void
    {
        $integrationA = Integration::factory()->ozon()->create(['id' => 9501, 'work_space_id' => 11, 'is_active' => true]);
        $integrationB = Integration::factory()->wildberries()->create(['id' => 9502, 'work_space_id' => 12, 'is_active' => true]);

        $warehouseA = InventoryWarehouse::factory()->ozon()->create([
            'integration_id' => $integrationA->id,
            'sku' => 'SHARED-SKU-1',
            'warehouse_id' => 'WH-A',
            'warehouse_name' => 'Склад А',
            'quantity' => 0,
            'days_of_stock' => 0,
            'stock_status' => 'critical',
        ]);

        InventoryWarehouse::factory()->wildberries()->create([
            'integration_id' => $integrationB->id,
            'sku' => 'SHARED-SKU-1',
            'warehouse_id' => 'WH-B',
            'warehouse_name' => 'Склад Б',
            'quantity' => 5,
            'days_of_stock' => 10,
            'stock_status' => 'low',
        ]);

        $job = new GenerateAlertsJob;
        $this->assertSame(2, $job->tries);
        $this->assertSame([60, 300], $job->backoff);

        $job->handle(app(OzonCredentialHealthService::class));
        $job->handle(app(OzonCredentialHealthService::class));

        $activeAlerts = InventoryAlert::withoutGlobalScopes()
            ->where('sku', 'SHARED-SKU-1')
            ->where('is_resolved', false)
            ->get();

        $this->assertCount(2, $activeAlerts);
        $this->assertSame(
            [$integrationA->id, $integrationB->id],
            $activeAlerts->pluck('integration_id')->sort()->values()->all()
        );

        // Recover warehouseA stock and verify outdated critical alert resolves even with another workspace bound
        $warehouseA->update(['quantity' => 100, 'days_of_stock' => 45, 'stock_status' => 'optimal']);

        $job->handle(app(OzonCredentialHealthService::class));

        $this->assertTrue(
            InventoryAlert::withoutGlobalScopes()
                ->where('integration_id', $integrationA->id)
                ->where('sku', 'SHARED-SKU-1')
                ->sole()
                ->is_resolved
        );
        $this->assertFalse(
            InventoryAlert::withoutGlobalScopes()
                ->where('integration_id', $integrationB->id)
                ->where('sku', 'SHARED-SKU-1')
                ->sole()
                ->is_resolved
        );
    }

    public function test_inventory_service_and_product_alerts_do_not_leak_across_integrations(): void
    {
        $integrationA = Integration::factory()->ozon()->create(['id' => 9601, 'work_space_id' => 21]);
        $integrationB = Integration::factory()->ozon()->create(['id' => 9602, 'work_space_id' => 21]);

        $productA = Product::factory()->ozon()->create([
            'sku' => 'DUP-SKU-99',
            'integration_id' => $integrationA->id,
        ]);
        $productB = Product::factory()->ozon()->create([
            'sku' => 'DUP-SKU-99',
            'integration_id' => $integrationB->id,
        ]);

        InventoryAlert::create([
            'integration_id' => $integrationA->id,
            'sku' => 'DUP-SKU-99',
            'warehouse_id' => 'WH-1',
            'warehouse_name' => 'Склад A',
            'type' => 'critical',
            'message' => 'Алерт только для A',
            'action' => 'reorder',
            'priority' => 10,
        ]);

        InventoryAlert::create([
            'integration_id' => $integrationB->id,
            'sku' => 'DUP-SKU-99',
            'warehouse_id' => 'WH-2',
            'warehouse_name' => 'Склад B',
            'type' => 'warning',
            'message' => 'Алерт только для B',
            'action' => 'monitor',
            'priority' => 5,
        ]);

        $service = new InventoryService;
        $preloaded = $service->preloadFormatProductInventoryData(collect([$productA, $productB]));

        $formattedA = $service->formatProductInventory($productA, $preloaded);
        $formattedB = $service->formatProductInventory($productB, $preloaded);

        $this->assertCount(1, $formattedA['alerts']);
        $this->assertSame('Алерт только для A', $formattedA['alerts'][0]['message']);
        $this->assertCount(1, $formattedB['alerts']);
        $this->assertSame('Алерт только для B', $formattedB['alerts'][0]['message']);

        // Direct Product::alerts() relation is also strictly scoped by integration_id
        $this->assertCount(1, $productA->alerts()->active()->get());
        $this->assertSame($integrationA->id, $productA->alerts()->active()->sole()->integration_id);
        $this->assertCount(1, $productB->alerts()->active()->get());
        $this->assertSame($integrationB->id, $productB->alerts()->active()->sole()->integration_id);
    }

    public function test_invalidate_stats_cache_forgets_workspace_scoped_key(): void
    {
        Cache::put('inventory_overall_stats:55', ['total_products' => 10], 60);
        InventoryService::invalidateStatsCache(55);
        $this->assertNull(Cache::get('inventory_overall_stats:55'));

        CurrentWorkspace::bind(request(), 88);
        try {
            Cache::put('inventory_overall_stats:88', ['total_products' => 20], 60);
            InventoryService::invalidateStatsCache();
            $this->assertNull(Cache::get('inventory_overall_stats:88'));
        } finally {
            CurrentWorkspace::forget(request());
        }
    }

    public function test_send_activity_does_not_fallback_to_global_cached_user_token(): void
    {
        Cache::put('sellico_user_access_token', 'other-users-global-token', 300);
        Http::fake();

        $service = new SellicoApiService;
        $result = $service->sendActivity(99, 'products_sync_completed', 'Синхронизация завершена');

        $this->assertFalse($result['success']);
        $this->assertTrue($result['skipped'] ?? false);
        Http::assertNothingSent();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeShipment(string $status, array $overrides = []): Shipment
    {
        $shipment = new Shipment;
        $shipment->forceFill(array_merge([
            'id' => (string) Str::uuid(),
            'workspace_id' => 10,
            'name' => 'Поставка #1',
            'status' => $status,
            'marketplace' => 'ozon',
            'shipment_type' => 'fbo',
            'total_items' => 3,
            'total_quantity' => 120,
            'created_by' => (string) Str::uuid(),
            'external_supply_id' => 'EXT-100',
        ], $overrides));

        return $shipment;
    }
}
