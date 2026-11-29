<?php

namespace App\Http\Resources;

use App\Models\ReceivedLot;
use App\Models\ReceptionGroupHandling;
use App\Models\User;
use App\Services\ReceivedLots\ReceivedLotProvisioner;
use App\Services\ReceivedLots\ReceptionGroupHandlingService;
use Illuminate\Support\Facades\DB;

/**
 * Spec 028 (contracts §1; FR-001 a FR-003, FR-016): manejo de un grupo
 * recibido para la vista de planta y la respuesta del PUT. `lots` con el
 * nombre que ve el gestor: el del agrupado, o el residuo si es Por residuo.
 */
final class ReceptionGroupHandlingResource
{
    /** @return array<string, mixed> */
    public static function present(ReceptionGroupHandling $handling, User $actor): array
    {
        $lockedReason = ReceptionGroupHandlingService::lockedReason($handling);

        return [
            'id' => $handling->id,
            'mode' => $handling->mode,
            'suggested_mode' => $handling->suggested_mode,
            'grouped_name' => $handling->grouped_name,
            'proposed_name' => ReceivedLotProvisioner::proposedName($handling->group),
            'version' => $handling->version,
            // Elegir el modo: sin movimiento. Renombrar un agrupado: también con movimiento.
            'can_change' => $lockedReason === null && self::mayChange($actor, $handling),
            'can_rename' => $handling->mode === ReceptionGroupHandling::MODE_GROUPED && self::mayChange($actor, $handling),
            'locked_reason' => $lockedReason,
            'lots' => self::lots($handling),
        ];
    }

    /**
     * FR-016: Operaciones y Administrador del gestor receptor, con
     * `treatments.executions.manage`; nunca el staff.
     */
    public static function mayChange(User $actor, ReceptionGroupHandling $handling): bool
    {
        return ! $actor->isPlatformStaff()
            && $actor->tenant_organization_id === $handling->gestor_organization_id
            && $actor->hasPermission('treatments.executions.manage')
            && ($actor->hasRole('ADMINISTRADOR') || $actor->hasRole('OPERACIONES'));
    }

    /** @return list<array{uuid: string, kind: string, name: ?string, unloaded_kg: ?string, conciliated_kg: ?string, treated_kg: ?string, certified_kg: ?string}> */
    private static function lots(ReceptionGroupHandling $handling): array
    {
        $wasteNames = DB::table('received_lots as l')
            ->join('unload_reception_group_items as gi', 'gi.id', '=', 'l.unload_reception_group_item_id')
            ->join('transport_schedule_items as tsi', 'tsi.id', '=', 'gi.transport_schedule_item_id')
            ->join('wastes as w', 'w.id', '=', 'tsi.waste_id')
            ->where('l.reception_group_handling_id', $handling->id)
            ->pluck('w.name', 'l.id');

        return $handling->lots()->orderBy('id')->get()->map(fn (ReceivedLot $lot) => [
            'uuid' => $lot->uuid,
            'kind' => $lot->kind,
            'name' => $lot->isGrouped() ? $handling->grouped_name : ($wasteNames[$lot->id] ?? null),
            'unloaded_kg' => $lot->unloaded_kg,
            'conciliated_kg' => $lot->conciliated_kg,
            'treated_kg' => $lot->treated_kg,
            'certified_kg' => $lot->certified_kg,
        ])->values()->all();
    }
}
