<?php

namespace App\Http\Resources;

use App\Models\Conciliation;
use App\Models\ConciliationProposal;
use App\Models\File;
use App\Models\Organization;
use App\Models\User;
use App\Policies\ConciliationPolicy;
use App\Services\WeightDistribution\WeightDistributionSummary;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Spec 019 (US1, T015; contracts §4, FR-013, FR-018, FR-021): detalle de una
 * conciliación.
 *
 *   - `status` y `status_name` salen del catálogo del motor (R2).
 *   - `group` es la copia fija del comparativo (FR-013), con el tratamiento
 *     y el gestor del grupo.
 *   - `proposals` en orden, con sus evidencias (sin rutas de almacenamiento;
 *     se descargan por `GET files/{id}/download`).
 *   - `timeline` (FR-018) se arma con las propuestas y el acuerdo: OPENED
 *     (propuesta #1), COUNTERED (las siguientes) y AGREED. En una sola parte
 *     es un único SINGLE_PARTY_AGREED (reservado para T027).
 *   - `weight_distribution` (spec 020, contracts §7): estado de la
 *     distribución del descargue (`WeightDistributionSummary`).
 *   - `permissions` (`can_accept`, `can_counter`): solo si la conciliación
 *     sigue abierta y `ConciliationPolicy::act()` (con el turno) lo permite.
 *
 * Cargar con {@see self::loadFor()} para evitar N+1.
 *
 * @mixin Conciliation
 */
class ConciliationResource extends JsonResource
{
    /** @var list<string> */
    public const RELATIONS = [
        'conciliationStatus:id,code,name',
        'group:id,treatment_id,gestor_organization_id',
        'group.treatment:id,name',
        'group.gestorOrganization:id,legal_name',
        'reception:id,uuid,receiving_branch_id,mode,weighed_at,status,tenant_organization_id,receiving_organization_id',
        'reception.receivingBranch:id,name',
        'route:id,route_code',
        'manifestUnload:id,manifest_number',
        'carrierOrganization:id,legal_name',
        'receivingOrganization:id,legal_name',
        'awaitingOrganization:id,legal_name',
        'agreedByUser:id,username,person_id',
        'agreedByUser.person:id,full_name',
        'agreedByOrganization:id,legal_name',
        'proposals',
        'proposals.proposedByUser:id,username,person_id',
        'proposals.proposedByUser.person:id,full_name',
        'proposals.proposedByOrganization:id,legal_name',
        'proposals.respondedByUser:id,username,person_id',
        'proposals.respondedByUser.person:id,full_name',
        'proposals.respondedByOrganization:id,legal_name',
        'proposals.evidence:id,entity_id,entity_type,file_category,original_filename,mime_type,file_size_bytes',
    ];

    public static function loadFor(Conciliation $conciliation): Conciliation
    {
        // Spec 020 (T042, contracts §7): estado de la distribución del descargue.
        return $conciliation->load([...self::RELATIONS, ...WeightDistributionSummary::receptionRelationsUnder('reception')]);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $conciliation = $this->resource;

        return [
            'uuid' => $conciliation->uuid,
            'reference_number' => $conciliation->reference_number,
            'status' => $conciliation->conciliationStatus?->code,
            'status_name' => $conciliation->conciliationStatus?->name,
            'mode' => $conciliation->mode,
            'group' => [
                'id' => $conciliation->unload_reception_group_id,
                'loaded_weight_kg' => $conciliation->loaded_weight_kg,
                'declared_unload_kg' => $conciliation->declared_unload_kg,
                'received_weight_kg' => $conciliation->received_weight_kg,
                'discrepancy_kg' => $conciliation->discrepancy_kg,
                'discrepancy_percentage' => $conciliation->discrepancy_percentage,
                'tolerance_percent' => $conciliation->tolerance_percent,
                'treatment' => $conciliation->group?->treatment === null ? null : ['id' => $conciliation->group->treatment->id, 'name' => $conciliation->group->treatment->name],
                'gestor' => self::organization($conciliation->group?->gestorOrganization),
                // T036 (B1): la fecha de pesaje que muestra el encabezado del detalle.
                'weighed_at' => $conciliation->reception?->weighed_at?->toIso8601ZuluString(),
            ],
            'reception' => [
                'uuid' => $conciliation->reception?->uuid,
                'receiving_branch' => $conciliation->reception?->receivingBranch === null ? null : [
                    'id' => $conciliation->reception->receivingBranch->id,
                    'name' => $conciliation->reception->receivingBranch->name,
                ],
            ],
            'route' => $conciliation->route === null ? null : ['id' => $conciliation->route->id, 'code' => $conciliation->route->route_code],
            'manifest_unload' => $conciliation->manifestUnload === null ? null : [
                'id' => $conciliation->manifestUnload->id,
                'number' => $conciliation->manifestUnload->manifest_number,
            ],
            'carrier_organization' => self::organization($conciliation->carrierOrganization),
            'receiving_organization' => self::organization($conciliation->receivingOrganization),
            'awaiting_organization' => self::organization($conciliation->awaitingOrganization),
            'proposals' => $conciliation->proposals->map(fn (ConciliationProposal $proposal) => [
                'uuid' => $proposal->uuid,
                'sequence' => $proposal->sequence,
                'quantity_kg' => $proposal->quantity_kg,
                'reason' => $proposal->reason,
                'status' => $proposal->status,
                'proposed_by' => self::party($proposal->proposedByUser, $proposal->proposedByOrganization),
                'created_at' => $proposal->created_at?->toIso8601ZuluString(),
                'responded_by' => self::party($proposal->respondedByUser, $proposal->respondedByOrganization),
                'responded_at' => $proposal->responded_at?->toIso8601ZuluString(),
                'evidence' => $proposal->evidence->map(fn (File $file) => [
                    'id' => $file->id,
                    'original_filename' => $file->original_filename,
                    'mime_type' => $file->mime_type,
                    'size_bytes' => $file->file_size_bytes,
                ])->values()->all(),
            ])->values()->all(),
            'agreed_quantity_kg' => $conciliation->agreed_quantity_kg,
            'agreed_at' => $conciliation->agreed_at?->toIso8601ZuluString(),
            'agreed_by' => self::party($conciliation->agreedByUser, $conciliation->agreedByOrganization),
            'timeline' => self::timeline($conciliation),
            'permissions' => self::permissions($conciliation, $request->user()),
            // Spec 020 (US4, T042, contracts §7, FR-023).
            'weight_distribution' => $conciliation->reception === null || $request->user() === null
                ? null
                : WeightDistributionSummary::for($conciliation->reception, $request->user()),
        ];
    }

    /**
     * @return list<array{type: string, at: string|null, user: string|null, organization: string|null, quantity_kg: string|null}>
     */
    private static function timeline(Conciliation $conciliation): array
    {
        if ($conciliation->isSingleParty()) {
            return $conciliation->isAgreed()
                ? [self::event('SINGLE_PARTY_AGREED', $conciliation->agreed_at, $conciliation->agreedByUser, $conciliation->agreedByOrganization, $conciliation->agreed_quantity_kg)]
                : [];
        }

        $events = $conciliation->proposals
            ->map(fn (ConciliationProposal $proposal) => self::event(
                $proposal->sequence === 1 ? 'OPENED' : 'COUNTERED',
                $proposal->created_at, $proposal->proposedByUser, $proposal->proposedByOrganization, $proposal->quantity_kg,
            ))
            ->values()
            ->all();

        if ($conciliation->isAgreed()) {
            $events[] = self::event('AGREED', $conciliation->agreed_at, $conciliation->agreedByUser, $conciliation->agreedByOrganization, $conciliation->agreed_quantity_kg);
        }

        return $events;
    }

    /**
     * @return array{type: string, at: string|null, user: string|null, organization: string|null, quantity_kg: string|null}
     */
    private static function event(string $type, mixed $at, ?User $user, ?Organization $organization, ?string $quantityKg): array
    {
        return [
            'type' => $type,
            'at' => $at?->toIso8601ZuluString(),
            'user' => self::userName($user),
            'organization' => $organization?->legal_name,
            'quantity_kg' => $quantityKg,
        ];
    }

    /**
     * @return array{can_accept: bool, can_counter: bool}
     */
    private static function permissions(Conciliation $conciliation, ?User $actor): array
    {
        $canRespond = $actor !== null
            && ! $conciliation->isAgreed()
            && ! $conciliation->isSingleParty()
            && (new ConciliationPolicy)->act($actor, $conciliation);

        return ['can_accept' => $canRespond, 'can_counter' => $canRespond];
    }

    /**
     * @return array{user: string|null, organization: array{id: int, name: string|null}|null}|null
     */
    private static function party(?User $user, ?Organization $organization): ?array
    {
        if ($user === null && $organization === null) {
            return null;
        }

        return ['user' => self::userName($user), 'organization' => self::organization($organization)];
    }

    /**
     * @return array{id: int, name: string|null}|null
     */
    private static function organization(?Organization $organization): ?array
    {
        return $organization === null ? null : ['id' => $organization->id, 'name' => $organization->legal_name];
    }

    private static function userName(?User $user): ?string
    {
        return $user === null ? null : ($user->person?->full_name ?? $user->username);
    }
}
