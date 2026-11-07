<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Spec 010 (research R9, FR-022, decisión 12): migración de DATOS del flujo
// bilateral (propuesta / contrapropuesta / confirmación) al modelo en que la
// programa solo la planta. Solo filas vigentes (`is_active`, sin borrar):
//   - CONFIRMED -> SCHEDULED, como ya notificada: `last_notified_at` es la
//     fecha de confirmación, sin autor (`last_notified_by` NULL, decisión 17), y el horario
//     notificado es el confirmado; sin cambios pendientes;
//   - PROPOSED -> DRAFT;
//   - COUNTER_PROPOSED -> DRAFT, tomando el horario contrapropuesto (la
//     última propuesta).
// SUPERSEDED no se toca. Las columnas `counter_*`, `confirmed_*` y
// `counter_proposed_by_role` se conservan como historial (no se borran aquí).
//
// Los valores se escriben como literales, no con las constantes del modelo:
// la migración debe seguir haciendo lo mismo aunque el modelo cambie.
return new class extends Migration
{
    public function up(): void
    {
        $this->backfill();
    }

    /**
     * Sin vuelta atrás: el flujo bilateral se retiró del código (spec 010,
     * decisión 1). Revertir los estados dejaría citas que ninguna pantalla ni
     * endpoint sabe manejar.
     */
    public function down(): void {}

    public function backfill(): void
    {
        DB::transaction(function () {
            $vigentes = fn () => DB::table('plant_reception_schedules')->where('is_active', true)->whereNull('deleted_at');

            $vigentes()->where('status', 'CONFIRMED')->update([
                'status' => 'SCHEDULED',
                // Si una fila vieja no tuviera fecha de confirmación, se usa
                // la de su última actualización.
                'last_notified_at' => DB::raw('COALESCE(confirmed_at, updated_at)'),
                // Decisión 17 (T033g): la notificación migrada no tiene autor.
                'last_notified_by' => null,
                'last_notified_start_at' => DB::raw('scheduled_start_at'),
                'last_notified_end_at' => DB::raw('scheduled_end_at'),
                'has_unnotified_changes' => false,
            ]);

            $vigentes()->where('status', 'PROPOSED')->update(['status' => 'DRAFT']);

            // Solo si la contrapropuesta está completa; si no, la franja
            // propuesta queda como horario del Borrador.
            $vigentes()->where('status', 'COUNTER_PROPOSED')
                ->whereNotNull('counter_proposed_start_at')
                ->whereNotNull('counter_proposed_end_at')
                ->update([
                    'status' => 'DRAFT',
                    'scheduled_date' => DB::raw('COALESCE(counter_proposed_date, scheduled_date)'),
                    'scheduled_start_at' => DB::raw('counter_proposed_start_at'),
                    'scheduled_end_at' => DB::raw('counter_proposed_end_at'),
                ]);

            $vigentes()->where('status', 'COUNTER_PROPOSED')->update(['status' => 'DRAFT']);
        });
    }
};
