<?php

namespace App\Console\Commands;

use App\Jobs\GenerateAlertsJob;
use Illuminate\Console\Command;

/**
 * Явная artisan-команда для генерации инвентарных алертов.
 * Используется системным cron (/etc/cron.d/inventory-alerts), так как
 * Laravel schedule:run может быть не настроен на сервере.
 */
class GenerateInventoryAlertsCommand extends Command
{
    protected $signature = 'inventory:generate-alerts {--queue : Отправить GenerateAlertsJob в очередь notifications вместо синхронного запуска}';

    protected $description = 'Сгенерировать активные алерты остатков и credentials (GenerateAlertsJob)';

    public function handle(): int
    {
        if ((bool) $this->option('queue')) {
            GenerateAlertsJob::dispatch();
            $this->info('GenerateAlertsJob поставлен в очередь notifications.');

            return self::SUCCESS;
        }

        GenerateAlertsJob::dispatchSync();
        $this->info('Генерация алертов завершена.');

        return self::SUCCESS;
    }
}
