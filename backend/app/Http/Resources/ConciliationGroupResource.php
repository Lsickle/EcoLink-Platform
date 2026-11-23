<?php

namespace App\Http\Resources;

use App\Models\Organization;
use App\Models\UnloadReception;
use App\Models\UnloadReceptionGroup;
use App\Policies\ConciliationPolicy;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Spec 019 (US2, T023; contracts §1 pestaña `to_conciliate` y §2): un grupo
 * tratamiento + gestor fuera de tolerancia sin conciliación.
 *
 *   - `mode` es el que tendría la conciliación (R3, `ConciliationPolicy::modeFor`).
 *   - `can_open` (`ConciliationPolicy::open()`, solo bilateral) y
 *     `can_register_single_party` (`registerSingleParty()`), con las mismas
 *     reglas en la fila de la bandeja (§1, al nivel de la fila) y en el
 *     detalle (§2, dentro de `permissions`); los dos exigen además que el
 *     grupo esté por conciliar ({@see self::isOpenable()}). Revisión de
 *     código, hallazgo 2.
 *
 * Cargar con {@see self::RELATIONS} para evitar N+1.
 *
 * @mixin UnloadReceptionGroup
 */
class ConciliationGroupResource extends JsonResource
{
    /** @var list<string> */
    public const RELATIONS = [
        'reception:id,uuid,transport_route_id,tenant_organization_id,receiving_branch_id,receiving_organization_id,mode,status,weighed_at',
        'reception.route:id,route_code',
        'reception.receivingBranch:id,name',
        'reception.tenantOrganization:id,legal_name',
        'reception.receivingOrganization:id,legal_name',
        'treatment:id,name',
        'gestorOrganization:id,legal_name',
    ];

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            ...self::comparison($this->resource),
            ...self::permissions($this->resource, $request),
        ];
    }

    /**
     * Contracts §2: comparativo + permisos para el formulario de apertura.
     *
     * @return array<string, mixed>
     */
    public static function detail(UnloadReceptionGroup $group, Request $request): array
    {
        return [
            ...self::comparison($group),
            'permissions' => self::permissions($group, $request),
        ];
    }

    /**
     * Mismas reglas en la fila (§1) y en el detalle (§2).
     *
     * @return array{can_open: bool, can_register_single_party: bool}
     */
    private static function permissions(UnloadReceptionGroup $group, Request $request): array
    {
        $policy = new ConciliationPolicy;
        $actor = $request->user();
        $openable = self::isOpenable($group);

        return [
            'can_open' => $openable && $policy->open($actor, $group),
            'can_register_single_party' => $openable && $policy->registerSingleParty($actor, $group),
        ];
    }

    /** FR-020: fuera de tolerancia, recepción cerrada (que no tenga conciliación lo resuelve el llamador). */
    public static function isOpenable(UnloadReceptionGroup $group): bool
    {
        return $group->requires_conciliation && $group->reception?->status === UnloadReception::STATUS_CLOSED;
    }

    /**
     * @return array<string, mixed>
     */
    public static function comparison(UnloadReceptionGroup $group): array
    {
        $reception = $group->reception;

        return [
            'group_id' => $group->id,
            'reception_uuid' => $reception?->uuid,
            'route' => $reception?->route === null ? null : ['id' => $reception->route->id, 'code' => $reception->route->route_code],
            'weighed_at' => $reception?->weighed_at?->toIso8601ZuluString(),
            'receiving_branch' => $reception?->receivingBranch === null ? null : ['id' => $reception->receivingBranch->id, 'name' => $reception->receivingBranch->name],
            'treatment' => $group->treatment === null ? null : ['id' => $group->treatment->id, 'name' => $group->treatment->name],
            'gestor' => self::organization($group->gestorOrganization),
            'carrier_organization' => self::organization($reception?->tenantOrganization),
            'receiving_organization' => self::organization($reception?->receivingOrganization),
            'mode' => $reception === null ? null : ConciliationPolicy::modeFor($reception),
            'loaded_weight_kg' => $group->loaded_weight_kg,
            'declared_unload_kg' => $group->declared_unload_kg,
            'received_weight_kg' => $group->received_weight_kg,
            'discrepancy_kg' => $group->discrepancy_kg,
            'discrepancy_percentage' => $group->discrepancy_percentage,
            'tolerance_percent' => $group->tolerance_percent,
        ];
    }

    /**
     * @return array{id: int, name: string|null}|null
     */
    public static function organization(?Organization $organization): ?array
    {
        return $organization === null ? null : ['id' => $organization->id, 'name' => $organization->legal_name];
    }
}
