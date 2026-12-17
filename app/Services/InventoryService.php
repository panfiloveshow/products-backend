<?php

namespace App\Services;

use App\Jobs\SyncInventoryJob;
use App\Models\InventoryAlert;
use App\Models\InventoryHistory;
use App\Models\InventoryWarehouse;
use App\Models\Product;
use App\Models\SyncLog;
use App\Support\SyncStartGuard;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class InventoryService
{
    /**
     * Пакетная предзагрузка для formatProductInventory (одна страница списка).
     *
     * @return array{cost_price_by_sku: array<string, mixed>, alerts_by_sku: Collection, previous_period_sales_by_sku: array<string, float>}
     */
    public function preloadFormatProductInventoryData(Collection $products): array
    {
        $skus = $products->pluck('sku')->unique()->filter()->values()->all();
        if ($skus === []) {
            return [
                'cost_price_by_sku' => [],
                'alerts_by_sku' => collect(),
                'previous_period_sales_by_sku' => [],
            ];
        }

        $costPriceBySku = [];
        $integrationIds = $products->pluck('integration_id')->filter()->unique()->values()->all();
        $unitRowsQuery = DB::table('unit_economics')
            ->whereIn('sku', $skus)
            ->orderByDesc('id');

        if ($integrationIds !== []) {
            $unitRowsQuery->whereIn('integration_id', $integrationIds);
        }

        $rows = $unitRowsQuery->get(['sku', 'integration_id', 'cost_price']);
        foreach ($rows as $row) {
            $key = $this->inventoryLookupKey($row->integration_id, $row->sku);
            if (! array_key_exists($key, $costPriceBySku)) {
                $costPriceBySku[$key] = $row->cost_price;
            }
            if (! array_key_exists((string) $row->sku, $costPriceBySku)) {
                $costPriceBySku[(string) $row->sku] = $row->cost_price;
            }
        }

        $previousPeriodSalesBySku = [];
        $skusNeedingTrend = $products->filter(function (Product $product) {
            $sumAds = $product->inventoryWarehouses->sum('average_daily_sales');

            return $sumAds * 28 > 0;
        })->pluck('sku')->unique()->values()->all();

        if ($skusNeedingTrend !== []) {
            $dateFrom = now()->subDays(56)->toDateString();
            $dateTo = now()->subDays(28)->toDateString();
            $historyQuery = InventoryHistory::query()
                ->whereIn('sku', $skusNeedingTrend)
                ->whereBetween('date', [$dateFrom, $dateTo]);

            if (Schema::hasColumn('inventory_history', 'integration_id') && $integrationIds !== []) {
                $rows = $historyQuery
                    ->whereIn('integration_id', $integrationIds)
                    ->selectRaw('integration_id, sku, COALESCE(SUM(sales), 0) as total')
                    ->groupBy('integration_id', 'sku')
                    ->get();

                foreach ($rows as $row) {
                    $previousPeriodSalesBySku[$this->inventoryLookupKey($row->integration_id, $row->sku)] = (float) $row->total;
                    $previousPeriodSalesBySku[(string) $row->sku] ??= (float) $row->total;
                }
            } else {
                $previousPeriodSalesBySku = $historyQuery
                    ->selectRaw('sku, COALESCE(SUM(sales), 0) as total')
                    ->groupBy('sku')
                    ->pluck('total', 'sku')
                    ->map(fn ($v) => (float) $v)
                    ->all();
            }
        }

        $alertsQuery = InventoryAlert::query()
            ->whereIn('sku', $skus)
            ->active();

        if ($integrationIds !== []) {
            $hasNullIntegration = $products->contains(fn (Product $product): bool => $product->integration_id === null);
            $alertsQuery->where(function ($query) use ($integrationIds, $hasNullIntegration): void {
                $query->whereIn('integration_id', $integrationIds);
                if ($hasNullIntegration) {
                    $query->orWhereNull('integration_id');
                }
            });
        }

        $alertsBySku = $alertsQuery
            ->get()
            ->groupBy(fn (InventoryAlert $alert): string => "{$alert->integration_id}:{$alert->sku}");

        return [
            'cost_price_by_sku' => $costPriceBySku,
            'alerts_by_sku' => $alertsBySku,
            'previous_period_sales_by_sku' => $previousPeriodSalesBySku,
        ];
    }

    public function formatProductInventory(Product $product, array $preloaded = []): array
    {
        $warehouses = $product->inventoryWarehouses
            ->filter(fn ($warehouse): bool => $this->warehouseBelongsToProduct($warehouse, $product))
            ->values();
        $totalMarketplaceStock = $warehouses->sum('quantity');
        $sales28Days = $warehouses->sum('average_daily_sales') * 28;

        $usePreload = isset(
            $preloaded['cost_price_by_sku'],
            $preloaded['alerts_by_sku'],
            $preloaded['previous_period_sales_by_sku']
        );

        $salesTrend = 'stable';
        if ($sales28Days > 0) {
            $previousSales = $usePreload
                ? (float) ($preloaded['previous_period_sales_by_sku'][$this->inventoryLookupKey($product->integration_id, $product->sku)]
                    ?? $preloaded['previous_period_sales_by_sku'][$product->sku]
                    ?? 0)
                : $this->getPreviousPeriodSales($product->sku, 28, $product->integration_id);
            if ($previousSales > 0) {
                $change = (($sales28Days - $previousSales) / $previousSales) * 100;
                if ($change > 10) {
                    $salesTrend = 'growing';
                } elseif ($change < -10) {
                    $salesTrend = 'declining';
                }
            }
        }

        $totalStock = $warehouses->isNotEmpty() ? $totalMarketplaceStock : (int) $product->stock;

        $costPrice = $usePreload
            ? ($preloaded['cost_price_by_sku'][$this->inventoryLookupKey($product->integration_id, $product->sku)]
                ?? $preloaded['cost_price_by_sku'][$product->sku]
                ?? null)
            : $product->unitEconomics()
                ->when($product->integration_id, fn ($query) => $query->where('integration_id', $product->integration_id))
                ->latest()
                ->value('cost_price');

        $alerts = $usePreload
            ? ($preloaded['alerts_by_sku']["{$product->integration_id}:{$product->sku}"] ?? collect())
            : $product->alerts()->active()->get();

        return [
            'id' => $product->id,
            'sku' => $product->sku,
            'name' => $product->name,
            'marketplace' => $product->marketplace,
            'internal_stock' => $product->stock,
            'total_stock' => $totalStock,
            'image_url' => ($product->images ?? [])[0] ?? null,
            'cost_price' => $costPrice,
            'category' => $product->category,
            'sales_trend' => $salesTrend,
            'sales_28_days' => round($sales28Days),
            'marketplace_warehouses' => $warehouses->map(fn ($w) => [
                'id' => $w->id,
                'warehouse_id' => $w->warehouse_id,
                'name' => $w->warehouse_name,
                'marketplace' => $w->marketplace,
                'fulfillment_type' => $w->fulfillment_type,
                'region' => $w->region,
                'quantity' => $w->quantity,
                'average_daily_sales' => $w->average_daily_sales,
                'days_of_stock' => $w->days_of_stock,
                'recommended_quantity' => $w->recommended_quantity,
                'stock_status' => $w->stock_status,
                'in_way_to_client' => $w->in_way_to_client,
                'in_way_from_client' => $w->in_way_from_client,
            ]),
            'financials' => $this->calculateFinancials(
                $product,
                $warehouses,
                $usePreload ? (float) ($costPrice ?? 0) : null
            ),
            'alerts' => $alerts instanceof Collection ? $alerts->values() : $alerts,
            'last_updated' => $warehouses->max('last_updated'),
        ];
    }

    private function getPreviousPeriodSales(string $sku, int $days, ?int $integrationId = null): float
    {
        return InventoryHistory::where('sku', $sku)
            ->when(
                $integrationId && Schema::hasColumn('inventory_history', 'integration_id'),
                fn ($query) => $query->where('integration_id', $integrationId)
            )
            ->whereBetween('date', [
                now()->subDays($days * 2)->toDateString(),
                now()->subDays($days)->toDateString(),
            ])
            ->sum('sales');
    }

    private function calculateFinancials(Product $product, $warehouses, ?float $resolvedCostPrice = null): array
    {
        $costPrice = $resolvedCostPrice !== null
            ? $resolvedCostPrice
            : (float) ($product->unitEconomics()
                ->when($product->integration_id, fn ($query) => $query->where('integration_id', $product->integration_id))
                ->latest()
                ->value('cost_price') ?? 0);
        $totalStock = $warehouses->isNotEmpty() ? $warehouses->sum('quantity') : (int) $product->stock;
        $totalValue = $totalStock * $costPrice;

        $storageCostPerDay = $warehouses->sum(function ($w) {
            return $w->quantity * 0.5;
        });

        $avgDailySales = $warehouses->avg('average_daily_sales') ?? 0;
        $daysOfSupply = $avgDailySales > 0 ? $totalStock / $avgDailySales : 0;
        $turnoverRate = $daysOfSupply > 0 ? 365 / $daysOfSupply : 0;

        return [
            'total_value' => round($totalValue, 2),
            'frozen_capital' => round($totalValue * 0.3, 2),
            'storage_cost_per_day' => round($storageCostPerDay, 2),
            'turnover_rate' => round($turnoverRate, 2),
            'days_of_supply' => round($daysOfSupply),
        ];
    }

    public function getInventoryStats(array $filters = []): array
    {
        // Fix M3: раньше фильтр marketplace применялся только к total_products,
        // а total_marketplace_stock / low_stock / out_of_stock / internal_stock
        // считались по всем интеграциям системы. Пользователи видели
        // противоречивые цифры: "товаров 50" но "остатков 100000 шт" из чужих магазинов.
        $marketplaceFilter = function ($q) use ($filters) {
            if (! empty($filters['marketplace']) && $filters['marketplace'] !== 'all') {
                $mp = strtolower((string) $filters['marketplace']);
                if (in_array($mp, ['yandex', 'yandex_market'], true)) {
                    $q->whereIn('marketplace', ['yandex', 'yandex_market']);
                } else {
                    $q->where('marketplace', $mp);
                }
            }
            if (! empty($filters['integration_id'])) {
                $q->where('integration_id', $filters['integration_id']);
            }
        };

        $productQuery = Product::whereHas('inventoryWarehouses', $marketplaceFilter);
        $totalProducts = $productQuery->count();

        // Product::stock — внутренний, не marketplace-specific. Если фильтр задан —
        // считаем только продукты, затронутые фильтром (через products с нужным
        // marketplace/integration). Иначе суммируем всё.
        $internalStockQuery = Product::query();
        if (! empty($filters['marketplace']) && $filters['marketplace'] !== 'all') {
            $mp = strtolower((string) $filters['marketplace']);
            if (in_array($mp, ['yandex', 'yandex_market'], true)) {
                $internalStockQuery->whereIn('marketplace', ['yandex', 'yandex_market']);
            } else {
                $internalStockQuery->where('marketplace', $mp);
            }
        }
        if (! empty($filters['integration_id'])) {
            $internalStockQuery->where('integration_id', $filters['integration_id']);
        }
        $totalInternalStock = (int) $internalStockQuery->sum('stock');

        $totalMarketplaceStock = (int) InventoryWarehouse::query()
            ->where($marketplaceFilter)
            ->sum('quantity');

        $lowStockProducts = Product::whereHas('inventoryWarehouses', function ($q) use ($marketplaceFilter) {
            $marketplaceFilter($q);
            $q->lowStock();
        })->count();

        $outOfStockProducts = Product::whereHas('inventoryWarehouses', function ($q) use ($marketplaceFilter) {
            $marketplaceFilter($q);
            $q->outOfStock();
        })->count();

        return [
            'total_products' => $totalProducts,
            'total_internal_stock' => $totalInternalStock,
            'total_marketplace_stock' => $totalMarketplaceStock,
            'low_stock_products' => $lowStockProducts,
            'out_of_stock_products' => $outOfStockProducts,
        ];
    }

    public function getForecast(string $sku, ?int $integrationId = null): array
    {
        $history = InventoryHistory::where('sku', $sku)
            ->when(
                $integrationId && Schema::hasColumn('inventory_history', 'integration_id'),
                fn ($query) => $query->where('integration_id', $integrationId)
            )
            ->orderBy('date', 'desc')
            ->limit(30)
            ->get();

        if ($history->isEmpty()) {
            return [
                'sku' => $sku,
                'predicted_sales' => 0,
                'change_percent' => 0,
                'confidence' => 0,
                'forecast_period_days' => 14,
                'recommended_order_quantity' => 0,
                'reason' => 'Недостаточно данных для прогноза',
                'factors' => [],
                'warnings' => ['Нет исторических данных'],
                'training_data_points' => 0,
                'last_updated' => now(),
            ];
        }

        $avgDailySales = $history->avg('sales');
        $predictedSales = $avgDailySales * 14;

        $recentAvg = $history->take(7)->avg('sales');
        $olderAvg = $history->skip(7)->take(7)->avg('sales');
        $changePercent = $olderAvg > 0 ? (($recentAvg - $olderAvg) / $olderAvg) * 100 : 0;

        $safetyStock = $avgDailySales * 7;
        $recommendedOrder = max(0, ($avgDailySales * 30) - $safetyStock);

        return [
            'sku' => $sku,
            'predicted_sales' => round($predictedSales),
            'change_percent' => round($changePercent, 1),
            'confidence' => min(100, $history->count() * 3.3),
            'forecast_period_days' => 14,
            'recommended_order_quantity' => round($recommendedOrder),
            'reason' => $changePercent > 0 ? 'Рост продаж' : ($changePercent < 0 ? 'Снижение продаж' : 'Стабильные продажи'),
            'factors' => [],
            'warnings' => [],
            'training_data_points' => $history->count(),
            'last_updated' => now(),
        ];
    }

    /**
     * Запускает синхронизацию остатков с маркетплейса
     *
     * @param  string  $marketplace  Название маркетплейса (wildberries, ozon, yandex)
     * @param  array  $credentials  API-ключи для маркетплейса
     * @param  int|null  $integrationId  ID интеграции из Sellico (опционально)
     */
    public function startSync(
        string $marketplace,
        array $credentials = [],
        ?int $integrationId = null,
        ?int $dispatchDelaySeconds = null,
        ?string $unitEconomicsRunId = null
    ): SyncLog {
        $lock = Cache::lock(
            SyncStartGuard::cacheLockKey('inventory', $marketplace, $integrationId),
            120
        );

        return $lock->block(15, function () use ($marketplace, $credentials, $integrationId, $dispatchDelaySeconds, $unitEconomicsRunId) {
            $coordinator = app(\App\Services\UnitEconomics\UnitEconomicsSyncCoordinator::class);
            $integration = $integrationId ? \App\Models\Integration::find($integrationId) : null;
            if (! $unitEconomicsRunId && $integration && in_array($marketplace, ['wildberries', 'ozon'], true) && $coordinator->enabled($integrationId)) {
                $stages = ['inventory', 'prices', 'projection', 'enrichment', ...($marketplace === 'wildberries' ? ['finance'] : [])];
                $unitEconomicsRunId = $coordinator->start($integration, 'full', $stages)->id;
            }
            $existingSync = SyncStartGuard::findActiveDuplicate('inventory', $marketplace, $integrationId);
            if ($existingSync) {
                if ($unitEconomicsRunId) {
                    $coordinator->attachLog($existingSync, $unitEconomicsRunId);
                }
                return $existingSync;
            }

            $syncLog = SyncLog::create([
                'marketplace' => SyncStartGuard::storageMarketplace($marketplace),
                'integration_id' => $integrationId,
                'sync_type' => 'inventory',
                'status' => SyncLog::STATUS_PENDING,
                'credentials' => $credentials,
                'metadata' => $unitEconomicsRunId ? ['unit_economics_run_id' => $unitEconomicsRunId,
                    'queue_available_at' => now()->addSeconds(max(0, (int) $dispatchDelaySeconds))->utc()->toIso8601String()] : null,
            ]);
            if ($unitEconomicsRunId) {
                $coordinator->logStage($syncLog);
            }

            $pending = SyncInventoryJob::dispatch($syncLog);
            if ($dispatchDelaySeconds !== null && $dispatchDelaySeconds > 0) {
                $pending->delay(now()->addSeconds($dispatchDelaySeconds));
            }

            \Log::info('Sync job queued', [
                'sync_log_id' => $syncLog->id,
                'sync_type' => 'inventory',
                'marketplace' => $syncLog->marketplace,
                'integration_id' => $integrationId,
                'queue_connection' => config('queue.default'),
            ]);

            return $syncLog;
        });
    }

    public function getSyncStatuses(?int $integrationId = null): array
    {
        $marketplaces = ['wildberries', 'ozon', 'yandex_market'];
        $statuses = [];

        foreach ($marketplaces as $marketplace) {
            $lastSyncQuery = SyncLog::where('sync_type', 'inventory')->latest();

            if ($marketplace === 'yandex_market') {
                $lastSyncQuery->whereIn('marketplace', ['yandex_market', 'yandex']);
            } else {
                $lastSyncQuery->where('marketplace', $marketplace);
            }

            if ($integrationId) {
                $lastSyncQuery->where('integration_id', $integrationId);
            }

            $lastSync = $lastSyncQuery->first();

            $statuses[$marketplace] = [
                'last_sync' => $lastSync?->completed_at,
                'status' => $lastSync?->status ?? 'never',
                'items_synced' => $lastSync?->items_synced ?? 0,
            ];
        }

        return $statuses;
    }

    private function inventoryLookupKey(mixed $integrationId, mixed $sku): string
    {
        return (string) ($integrationId ?? 0).'|'.(string) $sku;
    }

    private function warehouseBelongsToProduct(InventoryWarehouse $warehouse, Product $product): bool
    {
        if ($product->integration_id !== null && (string) $warehouse->integration_id !== (string) $product->integration_id) {
            return false;
        }

        if (in_array($product->marketplace, ['yandex', 'yandex_market'], true)) {
            return in_array($warehouse->marketplace, ['yandex', 'yandex_market'], true);
        }

        return $warehouse->marketplace === $product->marketplace;
    }

    public function getAIRecommendations(): array
    {
        $lowStockProducts = InventoryWarehouse::with('product')
            ->lowStock()
            ->orderBy('days_of_stock')
            ->limit(10)
            ->get();

        return $lowStockProducts->map(fn ($w) => [
            'id' => $w->id,
            'type' => 'warning',
            'title' => "Низкий остаток: {$w->product->name}",
            'message' => "На складе {$w->warehouse_name} осталось {$w->quantity} шт. ({$w->days_of_stock} дней)",
            'impact' => $w->days_of_stock <= 7 ? 'high' : 'medium',
            'confidence' => 85,
            'action' => 'Рекомендуется пополнить запас',
        ])->toArray();
    }

    public function getRedistributionSuggestions(): array
    {
        $excessWarehouses = InventoryWarehouse::where('stock_status', 'excess')
            ->with('product')
            ->limit(10)
            ->get();

        $suggestions = [];

        foreach ($excessWarehouses as $excess) {
            $lowStock = InventoryWarehouse::where('sku', $excess->sku)
                ->where('id', '!=', $excess->id)
                ->lowStock()
                ->first();

            if ($lowStock) {
                $transferQty = min($excess->quantity / 2, $lowStock->recommended_quantity ?? 100);
                $suggestions[] = [
                    'from_warehouse_id' => $excess->warehouse_id,
                    'from_warehouse_name' => $excess->warehouse_name,
                    'to_warehouse_id' => $lowStock->warehouse_id,
                    'to_warehouse_name' => $lowStock->warehouse_name,
                    'quantity' => round($transferQty),
                    'savings' => round($transferQty * 0.5 * 30),
                    'reason' => "Перераспределение избытка со склада {$excess->warehouse_name}",
                ];
            }
        }

        return $suggestions;
    }

    public static function invalidateStatsCache(?int $workspaceId = null, ?int $integrationId = null, ?string $marketplace = null): void
    {
        $resolvedWorkspaceId = $workspaceId ?? \App\Support\CurrentWorkspace::id() ?? 0;

        \Illuminate\Support\Facades\Cache::forget("inventory_stats_{$integrationId}_{$marketplace}");
        \Illuminate\Support\Facades\Cache::forget('inventory_stats_all');
        \Illuminate\Support\Facades\Cache::forget("inventory_overall_stats:{$resolvedWorkspaceId}");
    }

    public function getOverallStats(): array
    {
        $workspaceId = \App\Support\CurrentWorkspace::id() ?? 0;

        return Cache::remember("inventory_overall_stats:{$workspaceId}", 60, fn () => [
            'total_products' => Product::count(),
            'total_warehouses' => InventoryWarehouse::distinct('warehouse_id')->count(),
            'total_stock' => InventoryWarehouse::sum('quantity'),
            'critical_alerts' => InventoryAlert::active()->byType('critical')->count(),
            'warning_alerts' => InventoryAlert::active()->byType('warning')->count(),
            'by_marketplace' => InventoryWarehouse::select('marketplace')
                ->selectRaw('SUM(quantity) as total_stock')
                ->selectRaw('COUNT(DISTINCT warehouse_id) as warehouses')
                ->groupBy('marketplace')
                ->get()
                ->keyBy('marketplace')
                ->toArray(),
        ]);
    }
}
