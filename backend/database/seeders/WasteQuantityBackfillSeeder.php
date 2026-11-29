<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Artisan;

/**
 * Spec 028 (T015; research R5; FR-018): corre `quantities:backfill` para que
 * el despliegue (`migrate --seed`) llene el resumen de cantidades de los
 * datos existentes. Idempotente: solo llena etapas sin historial.
 */
class WasteQuantityBackfillSeeder extends Seeder
{
    public function run(): void
    {
        Artisan::call('quantities:backfill');
    }
}
