<?php

namespace App\Services\Treatments;

use App\Models\Organization;
use App\Models\UnloadReception;
use App\Models\User;
use App\Models\WasteServiceRequest;
use Illuminate\Support\Facades\DB;

/**
 * Spec 025 (T018; contracts §12; FR-016, US4-3): estado de tratamiento de
 * cada ítem de una solicitud, para el detalle que ven el generador, el
 * Subgestor y el gestor. Solo estado y fechas: nunca evidencias,
 * observaciones ni códigos de los tratamientos.
 *
 * Por ítem, sus líneas de distribuciones confirmadas no anuladas de
 * recepciones PLATFORM:
 *   - sin líneas → `null` (aún no distribuido, o lo trata un gestor externo);
 *   - todas con saldo 0 → `TREATED`;
 *   - alguna con algo tratado o comprometido → `IN_PROGRESS`;
 *   - si no → `PENDING`.
 * `treated_from`/`treated_until`: primer inicio y último fin de los
 * tratamientos finalizados de sus líneas.
 */
final class ServiceRequestTreatmentStatus
{
    public const PENDING = 'PENDING';

    public const IN_PROGRESS = 'IN_PROGRESS';

    public const TREATED = 'TREATED';

    /**
     * Clarification 15 (B3): `null` = ve todos los ítems: el staff, el
     * generador dueño, su matriz directa (RN-188, mismo criterio que la spec
     * 021) y el Subgestor (contraparte distinta del gestor). Cualquier otro,
     * su organización: solo los ítems que trata.
     */
    public static function gestorScopeFor(User $actor, WasteServiceRequest $request): ?int
    {
        $organizationId = $actor->tenant_organization_id;
        $parentId = Organization::query()->whereKey($request->organization_id)->value('parent_organization_id');

        $seesAll = $actor->isPlatformStaff()
            || $organizationId === $request->organization_id
            || ($parentId !== null && $organizationId === (int) $parentId)
            || ($organizationId === $request->counterparty_organization_id
                && $request->counterparty_organization_id !== $request->gestor_organization_id);

        return $seesAll ? null : (int) $organizationId;
    }

    /**
     * `$onlyGestorId` (Clarification 15, B3): el gestor destino solo ve el
     * estado de los ítems que trata él; los de otro gestor quedan en `null`.
     *
     * @param  list<int>  $requestItemIds
     * @return array<int, array{treatment_status: ?string, treated_from: ?string, treated_until: ?string}>
     */
    public static function forItems(array $requestItemIds, ?int $onlyGestorId = null): array
    {
        $result = array_fill_keys($requestItemIds, ['treatment_status' => null, 'treated_from' => null, 'treated_until' => null]);

        if ($requestItemIds === []) {
            return $result;
        }

        $lines = DB::table('weight_distribution_lines as l')
            ->join('weight_distributions as d', 'd.id', '=', 'l.weight_distribution_id')
            ->join('unload_reception_group_items as gi', 'gi.id', '=', 'l.unload_reception_group_item_id')
            ->join('unload_reception_groups as g', 'g.id', '=', 'gi.unload_reception_group_id')
            ->join('unload_receptions as r', 'r.id', '=', 'g.unload_reception_id')
            ->join('transport_schedule_items as tsi', 'tsi.id', '=', 'gi.transport_schedule_item_id')
            ->whereIn('tsi.waste_service_request_item_id', $requestItemIds)
            ->whereNotNull('d.confirmed_at')
            ->whereNull('d.annulled_at')
            ->where('r.mode', UnloadReception::MODE_PLATFORM)
            ->when($onlyGestorId !== null, fn ($query) => $query->where('g.gestor_organization_id', $onlyGestorId))
            ->get(['l.id', 'tsi.waste_service_request_item_id as item_id']);

        if ($lines->isEmpty()) {
            return $result;
        }

        $lineIds = $lines->pluck('id')->map(fn ($id) => (int) $id)->all();
        $balances = TreatmentBalance::forLines($lineIds);
        $dates = DB::table('waste_treatment_execution_inputs as i')
            ->join('waste_treatment_executions as e', 'e.id', '=', 'i.waste_treatment_execution_id')
            ->whereIn('i.weight_distribution_line_id', $lineIds)
            ->whereNotNull('e.finalized_at')
            ->groupBy('i.weight_distribution_line_id')
            ->get(['i.weight_distribution_line_id', DB::raw('MIN(e.started_on) as treated_from'), DB::raw('MAX(e.finished_on) as treated_until')])
            ->keyBy('weight_distribution_line_id');

        foreach ($lines->groupBy('item_id') as $itemId => $itemLines) {
            $itemBalances = $itemLines->map(fn (object $line) => $balances[(int) $line->id]);
            $itemDates = $itemLines->map(fn (object $line) => $dates->get($line->id))->filter();

            $status = match (true) {
                $itemBalances->every(fn (array $balance) => bccomp($balance['balance_kg'], '0', 3) !== 1) => self::TREATED,
                $itemBalances->contains(fn (array $balance) => bccomp($balance['treated_kg'], '0', 3) === 1
                    || bccomp($balance['committed_kg'], '0', 3) === 1
                    || bccomp($balance['closed_kg'], '0', 3) === 1) => self::IN_PROGRESS,
                default => self::PENDING,
            };

            $result[(int) $itemId] = [
                'treatment_status' => $status,
                'treated_from' => $itemDates->pluck('treated_from')->filter()->min(),
                'treated_until' => $itemDates->pluck('treated_until')->filter()->max(),
            ];
        }

        return $result;
    }
}
