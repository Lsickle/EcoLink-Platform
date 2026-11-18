<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Organization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Sedes del selector del Calendario de Recepciones (spec 010, code-review 10),
 * extraído de `PlantReceptionScheduleController@branches` sin cambiar su
 * comportamiento para la spec 017 (T036a, aclaración 23): la tarjeta "Citas
 * de recepción de hoy" solo enlaza y desglosa plantas que el calendario le
 * deja elegir al usuario, en el mismo orden (propias primero, luego por razón
 * social y nombre).
 */
final class ReceptionCalendarBranches
{
    /**
     * @return Collection<int, object{id: int, name: string, organization_id: int, legal_name: string, own: bool}>
     */
    public static function forTenant(int $tenantId, bool $isStaff): Collection
    {
        $canReceive = Organization::query()->find($tenantId)?->canEvaluateTreatments() ?? false;

        return Branch::query()
            ->join('organizations', 'organizations.id', '=', 'branches.organization_id')
            ->whereNull('branches.deleted_at')
            ->where(function (Builder $query) use ($tenantId, $isStaff, $canReceive) {
                // Las sedes propias solo si la organización PUEDE recibir
                // residuos: Gestor (`can_treat_waste`) o Subgestor, el mismo
                // criterio que `Organization::canEvaluateTreatments()`. Una
                // planta nueva las ve; un Generador puro no las ve como
                // receptoras.
                $query->where(fn (Builder $query) => $query
                    ->where('branches.organization_id', $tenantId)
                    ->where('branches.is_active', true)
                    ->when(! $canReceive, fn (Builder $query) => $query->whereRaw('1 = 0')));

                if ($isStaff) {
                    return;
                }

                $query->orWhereExists(fn ($query) => $query->selectRaw('1')
                    ->from('unload_requests as u')
                    ->join('unload_request_statuses as st', 'st.id', '=', 'u.unload_request_status_id')
                    ->leftJoin('branches as origin', 'origin.id', '=', 'u.origin_branch_id')
                    ->whereColumn('u.receiving_branch_id', 'branches.id')
                    ->whereNull('u.deleted_at')
                    ->where('st.code', 'APPROVED')
                    ->where(fn ($query) => $query
                        ->where('u.carrier_organization_id', $tenantId)
                        ->orWhere('u.target_organization_id', $tenantId)
                        // Revisión de seguridad 2026-11-09 (ALTO 1): nunca en una UR de recorrido.
                        ->orWhere(fn ($query) => $query->whereNull('u.transport_route_id')->where('origin.organization_id', $tenantId))));
            })
            ->select(['branches.id', 'branches.name', 'branches.organization_id', 'organizations.legal_name'])
            ->selectRaw('(branches.organization_id = ?) as own', [$tenantId])
            ->distinct()
            ->orderByDesc('own')
            ->orderBy('organizations.legal_name')
            ->orderBy('branches.name')
            ->toBase()
            ->get();
    }
}
