<?php

namespace App\Jobs;

use App\Models\Integration;
use App\Models\InventoryAlert;
use App\Models\InventoryWarehouse;
use App\Services\Ozon\OzonCredentialHealthService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

class GenerateAlertsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    /** @var list<int> */
    public array $backoff = [60, 300];

    public int $timeout = 600;

    public function handle(OzonCredentialHealthService $credentialHealth): void
    {
        Log::info('Starting alerts generation');

        $alertsCreated = 0;
        $alertsCreated += $this->generateAlertsForStatus('critical', 10, 'reorder');
        $alertsCreated += $this->generateAlertsForStatus('low', 5, 'monitor');
        $alertsCreated += $this->generateOzonCredentialAlerts($credentialHealth);

        $this->resolveOutdatedAlerts();

        Log::info('Alerts generation completed', [
            'created' => $alertsCreated,
        ]);
    }

    public function failed(\Throwable $e): void
    {
        Log::error('GenerateAlertsJob failed', [
            'error' => $e->getMessage(),
            'exception' => $e::class,
        ]);
    }

    /**
     * Генерирует алерты для warehouses с указанным stock_status чанками по 500 записей.
     */
    private function generateAlertsForStatus(string $status, int $priority, string $action): int
    {
        $alertType = $status === 'critical' ? 'critical' : 'warning';
        $created = 0;
        /** @var array<string, bool> $existingKeys */
        $existingKeys = [];

        InventoryWarehouse::withoutGlobalScopes()
            ->where('stock_status', $status)
            ->chunkById(500, function (Collection $warehouses) use ($status, $priority, $action, $alertType, &$existingKeys, &$created): void {
                $skus = $warehouses->pluck('sku')->filter()->unique()->values()->all();
                if ($skus === []) {
                    return;
                }

                $warehouseIds = $warehouses->pluck('warehouse_id')->filter(fn ($v) => $v !== null)->unique()->values()->all();
                $integrationIds = $warehouses->pluck('integration_id')->filter(fn ($v) => $v !== null)->unique()->values()->all();

                $existingQuery = InventoryAlert::withoutGlobalScopes()
                    ->whereIn('sku', $skus)
                    ->where('type', $alertType)
                    ->where('is_resolved', false);

                if ($integrationIds !== []) {
                    $hasNullIntegration = $warehouses->contains(fn ($w) => $w->integration_id === null);
                    $existingQuery->where(function ($query) use ($integrationIds, $hasNullIntegration): void {
                        $query->whereIn('integration_id', $integrationIds);
                        if ($hasNullIntegration) {
                            $query->orWhereNull('integration_id');
                        }
                    });
                }

                if ($warehouseIds !== []) {
                    $hasNullWarehouse = $warehouses->contains(fn ($w) => $w->warehouse_id === null);
                    $existingQuery->where(function ($query) use ($warehouseIds, $hasNullWarehouse): void {
                        $query->whereIn('warehouse_id', $warehouseIds);
                        if ($hasNullWarehouse) {
                            $query->orWhereNull('warehouse_id');
                        }
                    });
                }

                foreach ($existingQuery->get(['integration_id', 'sku', 'warehouse_id']) as $row) {
                    $existingKeys[$row->integration_id.'||'.$row->sku.'||'.$row->warehouse_id] = true;
                }

                foreach ($warehouses as $warehouse) {
                    $key = $warehouse->integration_id.'||'.$warehouse->sku.'||'.$warehouse->warehouse_id;
                    if (isset($existingKeys[$key])) {
                        continue;
                    }

                    $message = $status === 'critical'
                        ? "Критически низкий остаток: {$warehouse->quantity} шт. на складе {$warehouse->warehouse_name}"
                        : "Низкий остаток: {$warehouse->quantity} шт. ({$warehouse->days_of_stock} дней) на складе {$warehouse->warehouse_name}";

                    try {
                        InventoryAlert::withoutGlobalScopes()->create([
                            'integration_id' => $warehouse->integration_id,
                            'sku' => $warehouse->sku,
                            'warehouse_id' => $warehouse->warehouse_id,
                            'warehouse_name' => $warehouse->warehouse_name,
                            'type' => $alertType,
                            'message' => $message,
                            'action' => $action,
                            'priority' => $priority,
                        ]);
                        $existingKeys[$key] = true;
                        $created++;
                    } catch (QueryException $e) {
                        $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
                        if (in_array($sqlState, ['23505', '23000'], true)) {
                            $existingKeys[$key] = true;

                            continue;
                        }

                        throw $e;
                    }
                }
            });

        return $created;
    }

    /**
     * Разрешает устаревшие алерты (когда статус склада уже восстановился) чанками по 500 записей.
     */
    private function resolveOutdatedAlerts(): void
    {
        InventoryAlert::withoutGlobalScopes()
            ->active()
            ->where('sku', '!=', '__OZON_CREDENTIAL__')
            ->chunkById(500, function (Collection $activeAlerts): void {
                $skus = $activeAlerts->pluck('sku')->filter()->unique()->values()->all();
                $warehouseIds = $activeAlerts->pluck('warehouse_id')->filter(fn ($v) => $v !== null)->unique()->values()->all();
                $alertIntegrationIds = $activeAlerts->pluck('integration_id')->filter(fn ($v) => $v !== null)->unique()->values()->all();

                /** @var array<string, string|null> $warehouseStatus */
                $warehouseStatus = [];
                if ($skus !== []) {
                    $whQuery = InventoryWarehouse::withoutGlobalScopes()
                        ->whereIn('sku', $skus);

                    if ($alertIntegrationIds !== []) {
                        $hasNullIntegration = $activeAlerts->contains(fn ($a) => $a->integration_id === null);
                        $whQuery->where(function ($query) use ($alertIntegrationIds, $hasNullIntegration): void {
                            $query->whereIn('integration_id', $alertIntegrationIds);
                            if ($hasNullIntegration) {
                                $query->orWhereNull('integration_id');
                            }
                        });
                    }

                    if ($warehouseIds !== []) {
                        $hasNullWarehouse = $activeAlerts->contains(fn ($a) => $a->warehouse_id === null);
                        $whQuery->where(function ($query) use ($warehouseIds, $hasNullWarehouse): void {
                            $query->whereIn('warehouse_id', $warehouseIds);
                            if ($hasNullWarehouse) {
                                $query->orWhereNull('warehouse_id');
                            }
                        });
                    }

                    foreach ($whQuery->get(['integration_id', 'sku', 'warehouse_id', 'stock_status']) as $row) {
                        $warehouseStatus[$row->integration_id.'||'.$row->sku.'||'.$row->warehouse_id] = $row->stock_status;
                    }
                }

                $idsToResolve = [];
                foreach ($activeAlerts as $alert) {
                    $key = $alert->integration_id.'||'.$alert->sku.'||'.$alert->warehouse_id;
                    $status = $warehouseStatus[$key] ?? null;

                    if ($status === null) {
                        $idsToResolve[] = $alert->id;

                        continue;
                    }

                    if ($alert->type === 'critical' && $status !== 'critical') {
                        $idsToResolve[] = $alert->id;

                        continue;
                    }

                    if ($alert->type === 'warning' && ! in_array($status, ['critical', 'low'], true)) {
                        $idsToResolve[] = $alert->id;
                    }
                }

                if ($idsToResolve !== []) {
                    InventoryAlert::withoutGlobalScopes()
                        ->whereIn('id', $idsToResolve)
                        ->update([
                            'is_resolved' => true,
                            'resolved_at' => now(),
                        ]);
                }
            });
    }

    /**
     * In-product уведомления за 30/14/7/1 день до истечения OAuth/API key.
     * Одна интеграция имеет не больше одного активного credential-alert:
     * его приоритет и текст обновляются при переходе к следующему порогу.
     */
    private function generateOzonCredentialAlerts(OzonCredentialHealthService $healthService): int
    {
        InventoryAlert::withoutGlobalScopes()
            ->where('sku', '__OZON_CREDENTIAL__')
            ->where('is_resolved', false)
            ->whereIn('integration_id', Integration::withoutGlobalScopes()
                ->where('marketplace', 'ozon')->where('is_active', false)->select('id'))
            ->update(['is_resolved' => true, 'resolved_at' => now()]);

        $created = 0;
        $integrations = Integration::withoutGlobalScopes()
            ->where('marketplace', 'ozon')
            ->where('is_active', true)
            ->get();

        foreach ($integrations as $integration) {
            $health = $healthService->assess($integration);
            $status = (string) ($health['status'] ?? 'unknown');
            $days = $health['days_until_expiry'] ?? null;
            $needsAlert = ! ($health['usable'] ?? false)
                || $status === 'expiring'
                || (is_numeric($days) && (int) $days <= 30);
            $active = InventoryAlert::withoutGlobalScopes()
                ->where('integration_id', $integration->id)
                ->where('sku', '__OZON_CREDENTIAL__')
                ->where('is_resolved', false)
                ->first();

            if (! $needsAlert) {
                $active?->resolve();

                continue;
            }

            $daysInt = is_numeric($days) ? (int) $days : null;
            $priority = match (true) {
                ! ($health['usable'] ?? false), $daysInt !== null && $daysInt <= 0 => 10,
                $daysInt !== null && $daysInt <= 1 => 9,
                $daysInt !== null && $daysInt <= 7 => 8,
                $daysInt !== null && $daysInt <= 14 => 7,
                default => 6,
            };
            $type = $priority >= 9 ? 'critical' : 'warning';
            $isApiKey = ($health['credential_type'] ?? $integration->credential_type) !== 'oauth';
            $apiKeyExpired = $isApiKey && ($status === 'expired'
                || str_contains(strtolower((string) $integration->last_validation_error), 'api-key has expired'));
            $message = match (true) {
                $apiKeyExpired => 'API-ключ Ozon истёк. Обновите ключ в настройках интеграции. До обновления ключа синхронизация приостановлена, данные не обновляются.',
                $status === 'expired' => 'Доступ Ozon истёк. Переподключите интеграцию, иначе синхронизация и автопланирование заблокированы.',
                ! ($health['usable'] ?? false) && $isApiKey => 'Доступ Ozon недействителен. Обновите API-ключ в настройках интеграции, чтобы возобновить синхронизацию.',
                ! ($health['usable'] ?? false) => 'Доступ Ozon недействителен. Переподключите интеграцию.',
                $daysInt !== null && $isApiKey => "API-ключ Ozon истекает через {$daysInt} дн. Обновите ключ в настройках интеграции заранее.",
                $daysInt !== null => "Доступ Ozon истекает через {$daysInt} дн. Переподключите интеграцию заранее.",
                default => 'Проверьте доступ Ozon: срок действия credentials требует внимания.',
            };

            $attributes = [
                'warehouse_name' => $integration->name,
                'type' => $type,
                'message' => $message,
                'action' => 'monitor',
                'priority' => $priority,
            ];
            if ($active) {
                $active->update($attributes);
            } else {
                InventoryAlert::withoutGlobalScopes()->create(array_merge($attributes, [
                    'integration_id' => $integration->id,
                    'sku' => '__OZON_CREDENTIAL__',
                    'warehouse_id' => null,
                ]));
                $created++;
            }
        }

        return $created;
    }
}
