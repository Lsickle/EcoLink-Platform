<?php

namespace App\Console\Commands;

use App\Services\Quantities\WasteQuantityLedger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Spec 028 (T015; research R5; FR-018, SC-006): llena el resumen de
 * cantidades de los residuos de solicitud y de los lotes recibidos que ya
 * existían al desplegar, con lo que ya hay (evento BACKFILL, la "carga
 * inicial" del historial). Solo llena las etapas sin historial
 * ({@see WasteQuantityLedger::backfill()}): correrlo de nuevo no cambia nada.
 * Lo corre `WasteQuantityBackfillSeeder` en cada `migrate --seed`.
 */
class BackfillWasteQuantities extends Command
{
    protected $signature = 'quantities:backfill {--chunk=500 : filas por lote}';

    protected $description = 'Llena el resumen de cantidades por etapa de los residuos y lotes existentes (spec 028).';

    public function handle(): int
    {
        $chunk = max(1, (int) $this->option('chunk'));
        $events = 0;

        DB::table('waste_service_request_items')->whereNull('deleted_at')->orderBy('id')
            ->chunkById($chunk, function ($rows) use (&$events) {
                $events += DB::transaction(fn () => WasteQuantityLedger::backfill($rows->pluck('id')->map(fn ($id) => (int) $id)->all(), []));
            });

        DB::table('received_lots')->orderBy('id')
            ->chunkById($chunk, function ($rows) use (&$events) {
                $events += DB::transaction(fn () => WasteQuantityLedger::backfill([], $rows->pluck('id')->map(fn ($id) => (int) $id)->all()));
            });

        $this->info("Resumen de cantidades: {$events} cambios registrados (BACKFILL).");

        return self::SUCCESS;
    }
}
