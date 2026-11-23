<?php

namespace App\Http\Resources;

use App\Models\Conciliation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Spec 019 (US2, T023; contracts §1, pestañas `awaiting_me`,
 * `awaiting_other`, `open` y `agreed`): una conciliación en la bandeja, con
 * la última propuesta y los mismos datos del grupo que la fila de "Por
 * conciliar". Los pesos son la copia fija de la conciliación (FR-013).
 *
 * Cargar con {@see self::RELATIONS} para evitar N+1.
 *
 * @mixin Conciliation
 */
class ConciliationRowResource extends JsonResource
{
    /** @var list<string> */
    public const RELATIONS = [
        'conciliationStatus:id,code,name',
        'group:id,treatment_id,gestor_organization_id',
        'group.treatment:id,name',
        'group.gestorOrganization:id,legal_name',
        'reception:id,uuid,receiving_branch_id,weighed_at,mode',
        'reception.receivingBranch:id,name',
        'route:id,route_code',
        'carrierOrganization:id,legal_name',
        'receivingOrganization:id,legal_name',
        'awaitingOrganization:id,legal_name',
        'latestProposal',
        'latestProposal.proposedByOrganization:id,legal_name',
    ];

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $conciliation = $this->resource;
        $reception = $conciliation->reception;
        $proposal = $conciliation->latestProposal;
        $organization = ConciliationGroupResource::organization(...);

        return [
            'uuid' => $conciliation->uuid,
            'reference_number' => $conciliation->reference_number,
            'status' => $conciliation->conciliationStatus?->code,
            'status_name' => $conciliation->conciliationStatus?->name,
            'mode' => $conciliation->mode,
            'awaiting_organization' => $organization($conciliation->awaitingOrganization),
            'last_proposal' => $proposal === null ? null : [
                'quantity_kg' => $proposal->quantity_kg,
                'organization' => $organization($proposal->proposedByOrganization),
                'created_at' => $proposal->created_at?->toIso8601ZuluString(),
            ],
            'agreed_quantity_kg' => $conciliation->agreed_quantity_kg,
            'group_id' => $conciliation->unload_reception_group_id,
            'reception_uuid' => $reception?->uuid,
            'route' => $conciliation->route === null ? null : ['id' => $conciliation->route->id, 'code' => $conciliation->route->route_code],
            'weighed_at' => $reception?->weighed_at?->toIso8601ZuluString(),
            'receiving_branch' => $reception?->receivingBranch === null ? null : ['id' => $reception->receivingBranch->id, 'name' => $reception->receivingBranch->name],
            'treatment' => $conciliation->group?->treatment === null ? null : ['id' => $conciliation->group->treatment->id, 'name' => $conciliation->group->treatment->name],
            'gestor' => $organization($conciliation->group?->gestorOrganization),
            'carrier_organization' => $organization($conciliation->carrierOrganization),
            'receiving_organization' => $organization($conciliation->receivingOrganization),
            'loaded_weight_kg' => $conciliation->loaded_weight_kg,
            'declared_unload_kg' => $conciliation->declared_unload_kg,
            'received_weight_kg' => $conciliation->received_weight_kg,
            'discrepancy_kg' => $conciliation->discrepancy_kg,
            'discrepancy_percentage' => $conciliation->discrepancy_percentage,
            'tolerance_percent' => $conciliation->tolerance_percent,
        ];
    }
}
