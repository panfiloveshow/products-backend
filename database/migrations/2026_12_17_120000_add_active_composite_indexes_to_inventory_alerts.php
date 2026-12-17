<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('inventory_alerts')) {
            return;
        }

        // Resolve any pre-existing duplicate active warehouse alerts before adding the unique guard.
        $duplicates = DB::table('inventory_alerts')
            ->select('integration_id', 'sku', 'warehouse_id', 'type')
            ->where('is_resolved', false)
            ->whereNotNull('integration_id')
            ->whereNotNull('warehouse_id')
            ->groupBy('integration_id', 'sku', 'warehouse_id', 'type')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        foreach ($duplicates as $duplicate) {
            $keepId = DB::table('inventory_alerts')
                ->where('is_resolved', false)
                ->where('integration_id', $duplicate->integration_id)
                ->where('sku', $duplicate->sku)
                ->where('warehouse_id', $duplicate->warehouse_id)
                ->where('type', $duplicate->type)
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->value('id');

            if ($keepId !== null) {
                DB::table('inventory_alerts')
                    ->where('is_resolved', false)
                    ->where('integration_id', $duplicate->integration_id)
                    ->where('sku', $duplicate->sku)
                    ->where('warehouse_id', $duplicate->warehouse_id)
                    ->where('type', $duplicate->type)
                    ->where('id', '!=', $keepId)
                    ->update([
                        'is_resolved' => true,
                        'resolved_at' => now(),
                    ]);
            }
        }

        $driver = DB::connection()->getDriverName();

        if (! $this->indexExists('inventory_alerts', 'inventory_alerts_active_unique_idx')) {
            if (in_array($driver, ['pgsql', 'sqlite'], true)) {
                DB::statement(
                    'CREATE UNIQUE INDEX inventory_alerts_active_unique_idx '
                    .'ON inventory_alerts (integration_id, sku, warehouse_id, type) '
                    .'WHERE is_resolved = false AND integration_id IS NOT NULL AND warehouse_id IS NOT NULL'
                );
            } else {
                Schema::table('inventory_alerts', function (Blueprint $table): void {
                    $table->index(
                        ['is_resolved', 'integration_id', 'sku', 'warehouse_id', 'type'],
                        'inventory_alerts_active_unique_idx'
                    );
                });
            }
        }

        if (! $this->indexExists('inventory_alerts', 'inventory_alerts_active_integration_sku_idx')) {
            if (in_array($driver, ['pgsql', 'sqlite'], true)) {
                DB::statement(
                    'CREATE INDEX inventory_alerts_active_integration_sku_idx '
                    .'ON inventory_alerts (integration_id, sku) '
                    .'WHERE is_resolved = false'
                );
            } else {
                Schema::table('inventory_alerts', function (Blueprint $table): void {
                    $table->index(
                        ['is_resolved', 'integration_id', 'sku'],
                        'inventory_alerts_active_integration_sku_idx'
                    );
                });
            }
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('inventory_alerts')) {
            return;
        }

        $this->dropIndex('inventory_alerts', 'inventory_alerts_active_unique_idx');
        $this->dropIndex('inventory_alerts', 'inventory_alerts_active_integration_sku_idx');
    }

    private function dropIndex(string $table, string $name): void
    {
        if (! $this->indexExists($table, $name)) {
            return;
        }

        $driver = DB::connection()->getDriverName();
        if (in_array($driver, ['pgsql', 'sqlite'], true)) {
            DB::statement("DROP INDEX IF EXISTS {$name}");

            return;
        }

        Schema::table($table, function (Blueprint $blueprint) use ($name): void {
            $blueprint->dropIndex($name);
        });
    }

    private function indexExists(string $table, string $name): bool
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            $indexes = DB::select("PRAGMA index_list('{$table}')");

            foreach ($indexes as $index) {
                if (($index->name ?? null) === $name) {
                    return true;
                }
            }

            return false;
        }

        if ($driver === 'pgsql') {
            return DB::table('pg_indexes')
                ->where('tablename', $table)
                ->where('indexname', $name)
                ->exists();
        }

        return count(DB::select("SHOW INDEX FROM {$table} WHERE Key_name = ?", [$name])) > 0;
    }
};
