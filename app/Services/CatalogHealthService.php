<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Integration;
use App\Models\InventoryWarehouse;
use App\Models\Product;
use App\Models\UnitEconomics;
use Illuminate\Support\Collection;

/**
 * Кросс-маркетплейсная диагностика здоровья каталога (WB, Ozon, ЯМ, Uzum).
 *
 * Агрегирует локальные таблицы products + unit_economics (read-only) + inventory_warehouses
 * без внешних вызовов к API маркетплейсов.
 */
final class CatalogHealthService
{
    public const LOW_STOCK_DAYS = 14;
    public const OVERSTOCK_DAYS = 120;
    public const LOW_MARGIN_PERCENT = 10.0;
    public const HIGH_RETURN_PERCENT = 15.0;

    /**
     * @param  array{issue?: ?string, search?: ?string, sort?: ?string, page?: int, limit?: int}  $filters
     * @return array<string, mixed>
     */
    public function analyze(Integration $integration, array $filters = []): array
    {
        $marketplace = $this->normalizeMarketplace((string) $integration->marketplace);
        $currency = $marketplace === 'uzum' ? 'UZS' : 'RUB';

        $products = Product::query()
            ->where('integration_id', $integration->id)
            ->orderByDesc('stock')
            ->orderByDesc('updated_at')
            ->get()
            ->unique('sku')
            ->values();

        if ($products->isEmpty()) {
            return [
                'integration_id' => $integration->id,
                'integration_name' => $integration->name,
                'marketplace' => $marketplace,
                'currency' => $currency,
                'summary' => $this->emptySummary($currency),
                'items' => [],
                'meta' => [
                    'page' => 1,
                    'limit' => max(1, min(100, (int) ($filters['limit'] ?? 50))),
                    'total' => 0,
                    'last_page' => 1,
                ],
            ];
        }

        $unitBySku = $this->loadUnitEconomicsMap($integration->id);
        $inventoryBySku = $this->loadInventoryMap($integration->id);

        $rows = [];
        $summary = [
            'total_skus' => 0,
            'healthy_count' => 0,
            'issues_count' => 0,
            'out_of_stock_count' => 0,
            'low_stock_count' => 0,
            'dead_stock_count' => 0,
            'unprofitable_count' => 0,
            'low_margin_count' => 0,
            'high_returns_count' => 0,
            'missing_cost_count' => 0,
            'blocked_count' => 0,
            'frozen_capital' => 0.0,
            'total_storage_cost' => 0.0,
            'currency' => $currency,
        ];

        foreach ($products as $product) {
            $row = $this->evaluateProduct(
                $product,
                $marketplace,
                $currency,
                $unitBySku->get((string) $product->sku),
                $inventoryBySku->get((string) $product->sku),
            );

            $summary['total_skus']++;
            $summary['total_storage_cost'] += (float) $row['storage_cost'];

            if ($row['issues'] === []) {
                $summary['healthy_count']++;
            } else {
                $summary['issues_count']++;
            }

            foreach ($row['issues'] as $code) {
                match ($code) {
                    'out_of_stock' => $summary['out_of_stock_count']++,
                    'low_stock' => $summary['low_stock_count']++,
                    'dead_stock' => $summary['dead_stock_count']++,
                    'unprofitable' => $summary['unprofitable_count']++,
                    'low_margin' => $summary['low_margin_count']++,
                    'high_returns' => $summary['high_returns_count']++,
                    'missing_cost_price' => $summary['missing_cost_count']++,
                    'blocked_or_hidden' => $summary['blocked_count']++,
                    default => null,
                };
            }

            if (in_array('dead_stock', $row['issues'], true)) {
                $summary['frozen_capital'] += (float) $row['frozen_capital'];
            }

            $rows[] = $row;
        }

        $summary['frozen_capital'] = round($summary['frozen_capital'], 2);
        $summary['total_storage_cost'] = round($summary['total_storage_cost'], 2);

        $issueFilter = trim((string) ($filters['issue'] ?? 'all'));
        $search = $this->normalizeSearch((string) ($filters['search'] ?? ''));

        $filtered = array_values(array_filter($rows, function (array $row) use ($issueFilter, $search): bool {
            if ($issueFilter === 'healthy') {
                if ($row['issues'] !== []) {
                    return false;
                }
            } elseif ($issueFilter !== '' && $issueFilter !== 'all') {
                if (! in_array($issueFilter, $row['issues'], true)) {
                    return false;
                }
            }

            if ($search !== '') {
                $haystack = $this->normalizeSearch(
                    ($row['name'] ?? '') . ' ' . ($row['sku'] ?? '') . ' ' . ($row['vendor_code'] ?? '')
                );
                if (! str_contains($haystack, $search)) {
                    return false;
                }
            }

            return true;
        }));

        $sort = (string) ($filters['sort'] ?? 'severity');
        usort($filtered, static function (array $a, array $b) use ($sort): int {
            return match ($sort) {
                'frozen_capital' => $b['frozen_capital'] <=> $a['frozen_capital'],
                'days_of_stock' => ($a['days_of_stock'] ?? 99999) <=> ($b['days_of_stock'] ?? 99999),
                'margin_percent' => ($a['margin_percent'] ?? 99999) <=> ($b['margin_percent'] ?? 99999),
                'return_rate' => ($b['return_rate'] ?? -1) <=> ($a['return_rate'] ?? -1),
                'stock' => $b['stock'] <=> $a['stock'],
                default => [$b['severity_score'], $b['frozen_capital'], $a['sku']] <=> [$a['severity_score'], $a['frozen_capital'], $b['sku']],
            };
        });

        $limit = max(1, min(100, (int) ($filters['limit'] ?? 50)));
        $total = count($filtered);
        $lastPage = max(1, (int) ceil($total / $limit));
        $page = max(1, min($lastPage, (int) ($filters['page'] ?? 1)));
        $paged = array_slice($filtered, ($page - 1) * $limit, $limit);

        return [
            'integration_id' => $integration->id,
            'integration_name' => $integration->name,
            'marketplace' => $marketplace,
            'currency' => $currency,
            'summary' => $summary,
            'items' => array_values($paged),
            'meta' => [
                'page' => $page,
                'limit' => $limit,
                'total' => $total,
                'last_page' => $lastPage,
            ],
        ];
    }

    /**
     * @return Collection<string, UnitEconomics>
     */
    private function loadUnitEconomicsMap(int $integrationId): Collection
    {
        return UnitEconomics::query()
            ->where('integration_id', $integrationId)
            ->orderByDesc('is_actual_scheme')
            ->orderByDesc('sales_count')
            ->orderByDesc('updated_at')
            ->get()
            ->unique('sku')
            ->keyBy('sku');
    }

    /**
     * @return Collection<string, array{quantity: int, avg_daily_sales: float, sales_30d: int, storage_cost: float}>
     */
    private function loadInventoryMap(int $integrationId): Collection
    {
        $rows = InventoryWarehouse::query()
            ->where('integration_id', $integrationId)
            ->get();

        return $rows->groupBy('sku')->map(static function (Collection $group): array {
            $quantity = (int) $group->sum('quantity');
            $sales30 = (int) $group->sum('sales_30_days');
            $avgDaily = 0.0;
            foreach ($group as $item) {
                $rate = (float) ($item->real_avg_daily_sales ?: ($item->effective_daily_sales ?: ($item->average_daily_sales ?: 0)));
                $avgDaily += max(0.0, $rate);
            }
            if ($avgDaily <= 0.0 && $sales30 > 0) {
                $avgDaily = $sales30 / 30.0;
            }
            $storageCost = 0.0;
            foreach ($group as $item) {
                $fee = (float) ($item->storage_fee_total ?: ($item->paid_storage_fee ?: ($item->storage_fee_prev_month ?: 0)));
                $storageCost += max(0.0, $fee);
            }

            return [
                'quantity' => $quantity,
                'avg_daily_sales' => round($avgDaily, 4),
                'sales_30d' => $sales30,
                'storage_cost' => round($storageCost, 2),
            ];
        });
    }

    /**
     * @param  array{quantity: int, avg_daily_sales: float, sales_30d: int, storage_cost: float}|null  $inv
     * @return array<string, mixed>
     */
    private function evaluateProduct(
        Product $product,
        string $marketplace,
        string $currency,
        ?UnitEconomics $ue,
        ?array $inv,
    ): array {
        $stock = max((int) ($product->stock ?? 0), (int) ($inv['quantity'] ?? 0));
        $price = (float) ($product->price ?? 0);
        $oldPrice = (float) ($product->old_price ?? 0);
        $costPrice = (float) ($product->cost_price ?? 0);
        if ($costPrice <= 0 && $ue !== null && (float) ($ue->cost_price ?? 0) > 0) {
            $costPrice = (float) $ue->cost_price;
        }

        $uzumData = is_array($product->uzum_data) ? $product->uzum_data : [];
        $sales30d = max(
            (int) ($inv['sales_30d'] ?? 0),
            (int) ($ue?->sales_count ?? 0),
            (int) ($uzumData['quantity_sold'] ?? 0),
        );

        $avgDailySales = (float) ($inv['avg_daily_sales'] ?? 0.0);
        if ($avgDailySales <= 0.0 && isset($uzumData['avgd_sales']) && is_numeric($uzumData['avgd_sales'])) {
            $avgDailySales = max(0.0, (float) $uzumData['avgd_sales']);
        }
        if ($avgDailySales <= 0.0 && $sales30d > 0) {
            $avgDailySales = $sales30d / 30.0;
        }

        $daysOfStock = $avgDailySales > 0.0
            ? (int) floor($stock / $avgDailySales)
            : null;

        $marginPercent = ($costPrice > 0 && $ue !== null && $ue->margin_percent !== null)
            ? round((float) $ue->margin_percent, 2)
            : null;
        $netProfitPerUnit = ($costPrice > 0 && $ue !== null && $ue->net_profit_per_unit !== null)
            ? round((float) $ue->net_profit_per_unit, 2)
            : null;

        $returnRate = $this->resolveReturnRate($product, $ue);
        $storageCost = round(max(
            (float) ($inv['storage_cost'] ?? 0.0),
            (float) ($ue?->storage_cost ?? 0.0),
            (float) ($uzumData['paid_storage_amount'] ?? 0.0),
        ), 2);

        $isBlocked = $this->isCardBlockedOrHidden($product, $marketplace);
        $frozenCapital = $stock > 0 && $costPrice > 0 ? round($stock * $costPrice, 2) : 0.0;

        $issues = [];
        $severity = 0;

        if ($isBlocked) {
            $issues[] = 'blocked_or_hidden';
            $severity += 35;
        }
        if ($stock <= 0) {
            $issues[] = 'out_of_stock';
            $severity += ($sales30d > 0 ? 45 : 15);
        } elseif ($daysOfStock !== null && $daysOfStock < self::LOW_STOCK_DAYS) {
            $issues[] = 'low_stock';
            $severity += ($daysOfStock < 5 ? 40 : 25);
        } elseif (
            ($stock > 0 && $sales30d === 0 && $avgDailySales <= 0.0)
            || ($stock > 0 && $daysOfStock !== null && $daysOfStock >= self::OVERSTOCK_DAYS)
        ) {
            $issues[] = 'dead_stock';
            $severity += 22;
        }

        if ($costPrice > 0 && $marginPercent !== null && $marginPercent < 0) {
            $issues[] = 'unprofitable';
            $severity += 50;
        } elseif ($costPrice > 0 && $marginPercent !== null && $marginPercent < self::LOW_MARGIN_PERCENT) {
            $issues[] = 'low_margin';
            $severity += 20;
        }

        if ($returnRate !== null && $returnRate >= self::HIGH_RETURN_PERCENT) {
            $issues[] = 'high_returns';
            $severity += 30;
        }

        if ($costPrice <= 0) {
            $issues[] = 'missing_cost_price';
            $severity += 10;
        }

        $images = is_array($product->images) ? $product->images : [];
        $firstImage = null;
        if (isset($images[0])) {
            $firstImage = is_string($images[0]) ? $images[0] : ($images[0]['url'] ?? $images[0]['src'] ?? null);
        }

        return [
            'id' => (string) $product->id,
            'sku' => (string) $product->sku,
            'vendor_code' => $product->vendor_code,
            'name' => (string) ($product->name ?? $product->sku),
            'image_url' => $firstImage,
            'url' => $product->url,
            'category' => $product->category,
            'marketplace' => $marketplace,
            'currency' => $currency,
            'price' => round($price, 2),
            'old_price' => $oldPrice > $price ? round($oldPrice, 2) : null,
            'cost_price' => $costPrice > 0 ? round($costPrice, 2) : null,
            'stock' => $stock,
            'sales_30d' => $sales30d,
            'avg_daily_sales' => round($avgDailySales, 2),
            'days_of_stock' => $daysOfStock,
            'frozen_capital' => $frozenCapital,
            'storage_cost' => $storageCost,
            'margin_percent' => $marginPercent,
            'net_profit_per_unit' => $netProfitPerUnit,
            'return_rate' => $returnRate,
            'rating' => $product->rating !== null ? round((float) $product->rating, 2) : null,
            'reviews_count' => (int) ($product->reviews_count ?? 0),
            'issues' => $issues,
            'severity_score' => $severity,
            'recommendation' => $this->buildRecommendation($issues, $daysOfStock, $marginPercent, $returnRate),
        ];
    }

    private function resolveReturnRate(Product $product, ?UnitEconomics $ue): ?float
    {
        $uzumData = is_array($product->uzum_data) ? $product->uzum_data : [];
        if (isset($uzumData['returned_percentage']) && is_numeric($uzumData['returned_percentage'])) {
            return round(max(0.0, min(100.0, (float) $uzumData['returned_percentage'])), 1);
        }

        if ($ue !== null && $ue->redemption_rate !== null && (float) $ue->redemption_rate > 0) {
            return round(max(0.0, min(100.0, 100.0 - (float) $ue->redemption_rate)), 1);
        }

        if ($ue !== null && (int) ($ue->orders_count ?? 0) > 0 && (int) ($ue->returns_count ?? 0) > 0) {
            return round(min(100.0, ((int) $ue->returns_count / (int) $ue->orders_count) * 100.0), 1);
        }

        return null;
    }

    private function isCardBlockedOrHidden(Product $product, string $marketplace): bool
    {
        if ($marketplace === 'uzum') {
            $status = strtoupper((string) ($product->uzum_data['status']['value'] ?? $product->uzum_data['status'] ?? ''));
            return in_array($status, ['BLOCKED', 'ARCHIVED', 'INACTIVE', 'MODERATION_REJECTED', 'HIDDEN'], true);
        }

        if ($marketplace === 'ozon') {
            $status = strtolower((string) ($product->ozon_data['status']['state'] ?? $product->ozon_data['status'] ?? ''));
            $isArchived = (bool) ($product->ozon_data['is_archived'] ?? $product->ozon_data['archived'] ?? false);
            return $isArchived || in_array($status, ['failed_moderation', 'failed_validation', 'declined', 'archived'], true);
        }

        if ($marketplace === 'yandex_market') {
            $status = strtoupper((string) ($product->yandex_data['status'] ?? $product->yandex_data['card_status'] ?? ''));
            return in_array($status, ['ARCHIVED', 'REJECTED', 'BLOCKED', 'HAS_ERRORS'], true);
        }

        $wbBlocked = (bool) ($product->wb_data['is_blocked'] ?? $product->wb_data['archived'] ?? false);
        return $wbBlocked;
    }

    /**
     * @param  array<int, string>  $issues
     */
    private function buildRecommendation(
        array $issues,
        ?int $daysOfStock,
        ?float $marginPercent,
        ?float $returnRate,
    ): string {
        if ($issues === []) {
            return 'Показатели в норме';
        }
        if (in_array('unprofitable', $issues, true)) {
            return sprintf('Убыточный SKU (маржа %.1f%%) — проверьте цену, акции и комиссии', $marginPercent ?? 0.0);
        }
        if (in_array('blocked_or_hidden', $issues, true)) {
            return 'Карточка скрыта или заблокирована на площадке — проверьте статус в кабинете';
        }
        if (in_array('out_of_stock', $issues, true)) {
            return 'Нулевой остаток — карточка теряет позиции в выдаче, нужна поставка';
        }
        if (in_array('low_stock', $issues, true)) {
            return sprintf('Запаса хватит на ~%d дн. — запланируйте подвоз товара', max(0, (int) $daysOfStock));
        }
        if (in_array('high_returns', $issues, true)) {
            return sprintf('Высокие возвраты (%.1f%%) — проверьте упаковку, размерную сетку и описание', $returnRate ?? 0.0);
        }
        if (in_array('dead_stock', $issues, true)) {
            if ($daysOfStock !== null && $daysOfStock >= self::OVERSTOCK_DAYS) {
                return sprintf('Затоварка: остатка хватит на ~%d дн. — рассмотрите скидку или промо для ускорения оборачиваемости', $daysOfStock);
            }

            return 'Нет продаж при наличии остатка — рассмотрите скидку или обновление карточки в SEO';
        }
        if (in_array('low_margin', $issues, true)) {
            return sprintf('Низкая маржа (%.1f%%) — осторожнее со скидками и рекламой', $marginPercent ?? 0.0);
        }

        return 'Укажите себестоимость, чтобы рассчитать реальную маржу и замороженный капитал';
    }

    /**
     * @return array<string, mixed>
     */
    private function emptySummary(string $currency): array
    {
        return [
            'total_skus' => 0,
            'healthy_count' => 0,
            'issues_count' => 0,
            'out_of_stock_count' => 0,
            'low_stock_count' => 0,
            'dead_stock_count' => 0,
            'unprofitable_count' => 0,
            'low_margin_count' => 0,
            'high_returns_count' => 0,
            'missing_cost_count' => 0,
            'blocked_count' => 0,
            'frozen_capital' => 0.0,
            'total_storage_cost' => 0.0,
            'currency' => $currency,
        ];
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
