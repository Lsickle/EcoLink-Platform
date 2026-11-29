<?php

namespace App\Services\ReceivedLots;

use App\Models\ReceivedLot;
use App\Models\ReceptionGroupHandling;
use App\Models\UnloadReception;
use App\Models\UnloadReceptionGroup;
use App\Models\User;
use App\Models\WasteQuantityEvent;
use App\Services\Quantities\WasteQuantityLedger;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Spec 028 (T007; research R1; FR-001, FR-002): crea el manejo y los lotes
 * recibidos de cada grupo de una recepción PLATFORM cerrada, en la misma
 * transacción del cierre (`UnloadReceptionService::completeStop()`).
 *
 *   - Modo sugerido: GROUPED si intermedió un Subgestor
 *     ({@see SubgestorIntermediation}); si no, PER_WASTE. El manejo arranca en
 *     el sugerido, con el nombre propuesto si es agrupado.
 *   - GROUPED → un lote por grupo; PER_WASTE → uno por ítem del grupo.
 *   - Idempotente: un grupo que ya tiene manejo no se toca.
 *
 * Las recepciones EXTERNAL no tienen lotes (las trata un tercero).
 */
final class ReceivedLotProvisioner
{
    /**
     * @return Collection<int, ReceptionGroupHandling>
     */
    public static function provision(UnloadReception $reception, ?User $actor = null, ?string $mode = null): Collection
    {
        if (! $reception->isPlatform() || ! $reception->isClosed()) {
            return collect();
        }

        $suggested = SubgestorIntermediation::applies($reception) ? ReceptionGroupHandling::MODE_GROUPED : ReceptionGroupHandling::MODE_PER_WASTE;

        return UnloadReceptionGroup::query()
            ->where('unload_reception_id', $reception->id)
            ->whereDoesntHave('handling')
            ->orderBy('id')
            ->get()
            ->map(fn (UnloadReceptionGroup $group) => self::provisionGroup($group, $suggested, $mode ?? $suggested, $actor));
    }

    /** Crea el manejo de un grupo y sus lotes. */
    public static function provisionGroup(UnloadReceptionGroup $group, string $suggestedMode, string $mode, ?User $actor = null): ReceptionGroupHandling
    {
        $handling = new ReceptionGroupHandling;
        $handling->forceFill([
            'unload_reception_group_id' => $group->id,
            'gestor_organization_id' => $group->gestor_organization_id,
            'mode' => $mode,
            'suggested_mode' => $suggestedMode,
            'grouped_name' => $mode === ReceptionGroupHandling::MODE_GROUPED ? self::proposedName($group) : null,
            'version' => 1,
        ])->save();

        self::rebuildLots($handling, $actor, WasteQuantityEvent::SOURCE_RECEPTION_CLOSE);

        return $handling->fresh();
    }

    /**
     * Borra los lotes del grupo y los crea de nuevo según el modo del manejo
     * (FR-003: solo se llama sin nada tratado, cerrado, comprometido ni
     * almacenado; las FK RESTRICT lo garantizan).
     *
     * @return Collection<int, ReceivedLot>
     */
    public static function rebuildLots(ReceptionGroupHandling $handling, ?User $actor = null, string $source = WasteQuantityEvent::SOURCE_HANDLING_CHANGE): Collection
    {
        $group = UnloadReceptionGroup::query()->with('reception')->findOrFail($handling->unload_reception_group_id);
        ReceivedLot::query()->where('reception_group_handling_id', $handling->id)->delete();

        $base = [
            'reception_group_handling_id' => $handling->id,
            'unload_reception_group_id' => $group->id,
            'gestor_organization_id' => $group->gestor_organization_id,
            'receiving_branch_id' => $group->reception->receiving_branch_id,
            'treatment_id' => $group->treatment_id,
        ];

        $itemIds = $handling->mode === ReceptionGroupHandling::MODE_GROUPED
            ? [null]
            : DB::table('unload_reception_group_items')->where('unload_reception_group_id', $group->id)->orderBy('id')->pluck('id')->all();

        $lots = collect($itemIds)->map(function ($itemId) use ($base, $handling) {
            $lot = new ReceivedLot;
            $lot->forceFill([
                ...$base,
                'uuid' => (string) Str::uuid(),
                'unload_reception_group_item_id' => $itemId,
                'kind' => $handling->mode,
            ])->save();

            return $lot;
        });

        // Spec 028 (FR-020): descargada y conciliada de los lotes nuevos.
        WasteQuantityLedger::refreshLots($lots->pluck('id')->all(), $source, $actor, ['reception_group_handling_id' => $handling->id]);

        return $lots;
    }

    /**
     * Contracts §1: "Agrupado {tratamiento} · {número del MDE}" (sin MDE,
     * solo el tratamiento). Hasta 150 caracteres.
     */
    public static function proposedName(UnloadReceptionGroup $group): string
    {
        $group->loadMissing(['treatment:id,name', 'reception.manifestUnload']);
        $number = $group->reception?->manifestUnload?->manifest_number;
        $name = 'Agrupado '.($group->treatment?->name ?? 'sin tratamiento').($number === null ? '' : ' · '.$number);

        return mb_substr($name, 0, 150);
    }
}
