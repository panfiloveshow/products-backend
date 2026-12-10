<?php

namespace App\Domains\Uzum\Api;

/**
 * Финансовые эндпоинты Uzum Seller OpenAPI.
 *
 * - GET /v1/finance/orders: per-item продажи (sellPrice, commission,
 *   logisticDeliveryFee, purchasePrice, sellerProfit, amountReturns).
 * - GET /v1/finance/expenses: прочие удержания (хранение Ombor, штрафы, маркетинг).
 *   ВАЖНО: расходы с source=Logistika / code=logistics-volume дублируют
 *   logisticDeliveryFee из /v1/finance/orders и исключаются из доп. расходов!
 */
class FinanceApi
{
    public function __construct(private readonly UzumClient $client)
    {
    }

    /**
     * Агрегировать финансы по productId за период.
     *
     * @return array<int, array{units:int, returns:int, revenue:float, commission:float, logistics:float, cost:float, seller_profit:float, logistics_per_unit:float, commission_per_unit:float, seller_profit_per_unit:float, cost_per_unit:float}>
     *   ключ — productId
     */
    public function aggregateOrdersByProduct(int $shopId, int $dateFromMs, int $dateToMs): array
    {
        $acc = [];
        $page = 0;
        $size = 100;
        $guard = 0;

        do {
            $resp = $this->client->get('/v1/finance/orders', [
                'shopIds' => (string) $shopId,
                'dateFrom' => $dateFromMs,
                'dateTo' => $dateToMs,
                'page' => $page,
                'size' => $size,
                'group' => 'false',
            ]);

            $payload = $resp['data'] ?? $resp ?? [];
            $items = $payload['orderItems'] ?? [];

            foreach ($items as $it) {
                $pid = (int) ($it['productId'] ?? 0);
                if ($pid <= 0) {
                    continue;
                }
                $status = strtoupper(trim((string) ($it['status'] ?? '')));
                $amount = (int) ($it['amount'] ?? 0);
                $returns = (int) ($it['amountReturns'] ?? 0);

                // Отменённые позиции (status=CANCELED / amount=0) не должны искажать среднюю логистику/прибыль.
                if (in_array($status, ['CANCELED', 'CANCELLED'], true) || $amount <= 0) {
                    if ($returns > 0 && isset($acc[$pid])) {
                        $acc[$pid]['returns'] = ($acc[$pid]['returns'] ?? 0) + $returns;
                    }
                    continue;
                }

                // В живом API поле называется sellPrice (в Swagger-описании встречалось sellerPrice).
                $unitPrice = (float) ($it['sellPrice'] ?? $it['sellerPrice'] ?? 0);
                $purchasePrice = (float) ($it['purchasePrice'] ?? 0);

                $a = &$acc[$pid];
                $a['units'] = ($a['units'] ?? 0) + $amount;
                $a['returns'] = ($a['returns'] ?? 0) + $returns;
                $a['revenue'] = ($a['revenue'] ?? 0) + ($unitPrice * $amount);
                $a['commission'] = ($a['commission'] ?? 0) + (float) ($it['commission'] ?? 0);
                $a['logistics'] = ($a['logistics'] ?? 0) + (float) ($it['logisticDeliveryFee'] ?? 0);
                if ($purchasePrice > 0) {
                    $a['cost'] = ($a['cost'] ?? 0) + ($purchasePrice * $amount);
                    $a['cost_units'] = ($a['cost_units'] ?? 0) + $amount;
                }
                $a['seller_profit'] = ($a['seller_profit'] ?? 0) + (float) ($it['sellerProfit'] ?? 0);
                unset($a);
            }

            $page++;
            $guard++;
            $fetched = count($items);
        } while ($fetched >= $size && $guard < 200);

        // Производные per-unit показатели
        foreach ($acc as $pid => $v) {
            $units = max(1, (int) ($v['units'] ?? 0));
            $costUnits = (int) ($v['cost_units'] ?? 0);
            $acc[$pid]['logistics_per_unit'] = round(($v['logistics'] ?? 0) / $units, 2);
            $acc[$pid]['commission_per_unit'] = round(($v['commission'] ?? 0) / $units, 2);
            $acc[$pid]['seller_profit_per_unit'] = round(($v['seller_profit'] ?? 0) / $units, 2);
            $acc[$pid]['cost_per_unit'] = $costUnits > 0 ? round(($v['cost'] ?? 0) / $costUnits, 2) : 0.0;
            unset($acc[$pid]['cost_units']);
        }

        return $acc;
    }

    /**
     * Загрузить расходы продавца за период (GET /v1/finance/expenses).
     *
     * @return array<int, array<string, mixed>>
     */
    public function getExpenses(int $shopId, int $dateFromMs, int $dateToMs): array
    {
        $all = [];
        $page = 0;
        $size = 100;
        $guard = 0;

        do {
            $resp = $this->client->get('/v1/finance/expenses', [
                'shopIds' => (string) $shopId,
                'dateFrom' => $dateFromMs,
                'dateTo' => $dateToMs,
                'page' => $page,
                'size' => $size,
            ]);

            $payload = $resp['payload'] ?? $resp['data'] ?? $resp ?? [];
            $payments = $payload['payments'] ?? [];

            if (! is_array($payments) || $payments === []) {
                break;
            }

            foreach ($payments as $payment) {
                if (is_array($payment)) {
                    $all[] = $payment;
                }
            }

            $page++;
            $guard++;
        } while (count($payments) >= $size && $guard < 200);

        return $all;
    }

    /**
     * Сводка дополнительных расходов магазина БЕЗ дублирования логистики.
     *
     * @return array{storage: float, marketing: float, penalties: float, other: float, total: float}
     */
    public function aggregateNonLogisticsExpenses(int $shopId, int $dateFromMs, int $dateToMs): array
    {
        $totals = [
            'storage' => 0.0,
            'marketing' => 0.0,
            'penalties' => 0.0,
            'other' => 0.0,
            'total' => 0.0,
        ];

        foreach ($this->getExpenses($shopId, $dateFromMs, $dateToMs) as $payment) {
            $status = strtoupper((string) ($payment['status'] ?? ''));
            if (in_array($status, ['CANCELED', 'CANCELLED'], true)) {
                continue;
            }

            $source = mb_strtolower(trim((string) ($payment['source'] ?? '')));
            $code = mb_strtolower(trim((string) ($payment['code'] ?? '')));
            $name = mb_strtolower(trim((string) ($payment['name'] ?? '')));

            // Логистика уже учтена в /v1/finance/orders (logisticDeliveryFee) — не дублируем.
            if ($code === 'logistics-volume' || str_contains($source, 'logistik') || str_contains($source, 'логистик')) {
                continue;
            }

            $amount = (float) ($payment['paymentPrice'] ?? 0);
            $sign = strtoupper((string) ($payment['type'] ?? 'OUTCOME')) === 'INCOME' ? -1.0 : 1.0;
            $net = $amount * $sign;

            if ($source === 'ombor' || str_contains($source, 'склад') || str_contains($source, 'хранен') || str_contains($name, 'saqlash') || str_contains($name, 'хранен')) {
                $totals['storage'] += $net;
            } elseif (str_contains($source, 'market') || str_contains($source, 'реклам') || str_contains($source, 'продвиж') || str_contains($name, 'reklama') || str_contains($name, 'boost')) {
                $totals['marketing'] += $net;
            } elseif (str_contains($source, 'jarima') || str_contains($source, 'штраф') || str_contains($name, 'jarima') || str_contains($name, 'штраф')) {
                $totals['penalties'] += $net;
            } else {
                $totals['other'] += $net;
            }

            $totals['total'] += $net;
        }

        return array_map(fn (float $v) => round($v, 2), $totals);
    }
}
