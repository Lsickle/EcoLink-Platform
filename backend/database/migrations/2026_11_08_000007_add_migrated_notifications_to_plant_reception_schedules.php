<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Spec 010 (decisión 17, T033g, revisión de seguridad B3): cada cita
// Confirmada del flujo bilateral que la migración `2026_11_08_000006` pasó a
// Programada lleva en su historial de envíos una entrada "Migrada desde el
// flujo anterior (confirmada el …)":
//   - `kind = SCHEDULED`, `is_migrated = true`;
//   - sin destinatarios y sin autor (`notified_by` NULL);
//   - `notified_at` = la fecha de confirmación, con el mismo criterio que la
//     000006: `COALESCE(confirmed_at, …)` (code-review 7);
//   - el horario es el que conoce el Generador (`last_notified_*`).
// Además deja `last_notified_by` en NULL en esas citas (la 000006 vieja
// copiaba `confirmed_by`).
//
// Una cita "migrada" es una Programada vigente SIN ningún envío registrado:
// en el flujo nuevo una cita solo llega a Programada notificando, así que
// siempre tiene al menos uno. Eso cubre también las Confirmadas sin
// `confirmed_at`, que la 000006 fechó con `updated_at`. Idempotente: después
// de correr, cada cita migrada ya tiene su envío y no se repite.
//
// Code-review 5: se recorre con `chunkById` (por id, no por offset); los
// inserts no desplazan las filas que faltan.
return new class extends Migration
{
    /** Tamaño del bloque; público para probar con varios bloques. */
    public int $chunkSize = 500;

    public function up(): void
    {
        $this->backfill();
    }

    /**
     * Quita las entradas migradas; `last_notified_by` no se restaura (la
     * 000006 tampoco lo hace al revertir).
     */
    public function down(): void
    {
        DB::table('plant_reception_schedule_notifications')->where('is_migrated', true)->delete();
    }

    public function backfill(): void
    {
        DB::transaction(function () {
            DB::table('plant_reception_schedules as s')
                ->join('branches as b', 'b.id', '=', 's.receiving_branch_id')
                ->where('s.status', 'SCHEDULED')
                ->where('s.is_active', true)
                ->whereNull('s.deleted_at')
                ->whereNotExists(fn ($query) => $query->selectRaw('1')
                    ->from('plant_reception_schedule_notifications as n')
                    ->whereColumn('n.plant_reception_schedule_id', 's.id'))
                ->select([
                    's.id', 's.scheduled_start_at', 's.scheduled_end_at', 's.last_notified_start_at', 's.last_notified_end_at',
                    'b.organization_id as receiving_organization_id',
                    DB::raw('COALESCE(s.confirmed_at, s.last_notified_at, s.updated_at) as confirmed_on'),
                ])
                ->chunkById($this->chunkSize, function ($rows) {
                    DB::table('plant_reception_schedule_notifications')->insert($rows->map(fn (object $row) => [
                        'tenant_organization_id' => $row->receiving_organization_id,
                        'plant_reception_schedule_id' => $row->id,
                        'kind' => 'SCHEDULED',
                        'slot_start_at' => $row->last_notified_start_at ?? $row->scheduled_start_at,
                        'slot_end_at' => $row->last_notified_end_at ?? $row->scheduled_end_at,
                        'previous_start_at' => null,
                        'previous_end_at' => null,
                        'notified_by' => null,
                        'notified_at' => $row->confirmed_on,
                        'is_migrated' => true,
                    ])->all());

                    DB::table('plant_reception_schedules')
                        ->whereIn('id', $rows->pluck('id'))
                        ->update(['last_notified_by' => null]);
                }, 's.id', 'id');
        });
    }
};
