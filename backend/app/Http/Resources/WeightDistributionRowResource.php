<?php

namespace App\Http\Resources;

use App\Models\UnloadReception;
use App\Models\WeightDistribution;
use App\Services\WeightDistribution\WeightDistributionInboxQuery;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;

/**
 * Spec 020 (US4, T040; contracts §1): un descargue en la bandeja de
 * distribuciones. Sin distribución (`awaiting_conciliation` y las filas
 * `needs_preparation` de `pending`), `uuid`, `mode`, `status` y
 * `total_base_kg` van en null.
 *
 * `can_manage`: con distribución, `WeightDistributionPolicy::manage()`; con
 * `needs_preparation`, si el actor puede "Solicitar distribución"
 * (`request`, contracts §1b); esperando conciliación, false.
 *
 * Cargar con {@see self::RELATIONS} y `WeightDistributionInboxQuery::
 * withRowColumns()` (sin N+1).
 *
 * @mixin UnloadReception
 */
class WeightDistributionRowResource extends JsonResource
{
    /** @var list<string> */
    public const RELATIONS = [
        'route:id,route_code',
        'receivingOrganization:id,legal_name',
        'weightDistribution:id,uuid,unload_reception_id,mode,weight_distribution_status_id,draft_saved_at,confirmed_at,carrier_organization_id,receiving_organization_id',
        'weightDistribution.status:id,code,name',
    ];

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var UnloadReception $reception */
        $reception = $this->resource;
        $distribution = $reception->weightDistribution;
        $actor = $request->user();
        $distribution?->setRelation('reception', $reception);
        $needsPreparation = $distribution === null && $reception->isClosed() && $this->tab() === WeightDistributionInboxQuery::TAB_PENDING;

        return [
            'uuid' => $distribution?->uuid,
            'reception' => [
                'uuid' => $reception->uuid,
                'weighed_at' => $reception->weighed_at?->toIso8601ZuluString(),
                'route_code' => $reception->route?->route_code,
                'receiving_organization' => $reception->receivingOrganization === null ? null : [
                    'id' => $reception->receivingOrganization->id,
                    'name' => $reception->receivingOrganization->legal_name,
                ],
                'mode' => $reception->mode,
            ],
            'mode' => $distribution?->mode,
            'status' => $distribution?->status === null ? null : ['code' => $distribution->status->code, 'name' => $distribution->status->name],
            'group_count' => (int) $reception->groups_count,
            'generator_count' => (int) $reception->generator_count,
            'total_base_kg' => $distribution === null || $reception->total_base_kg === null ? null : bcadd((string) $reception->total_base_kg, '0', 3),
            'draft_saved_at' => $distribution?->draft_saved_at?->toIso8601ZuluString(),
            'confirmed_at' => $distribution?->confirmed_at?->toIso8601ZuluString(),
            'can_manage' => $actor !== null && match (true) {
                $distribution !== null => Gate::forUser($actor)->allows('manage', $distribution),
                $needsPreparation => Gate::forUser($actor)->allows('request', [WeightDistribution::class, $reception]),
                default => false,
            },
            'needs_preparation' => $needsPreparation,
        ];
    }

    private ?string $tab = null;

    /** Pestaña de la bandeja: solo en `pending` una fila sin distribución es `needs_preparation`. */
    public function forTab(string $tab): self
    {
        $this->tab = $tab;

        return $this;
    }

    private function tab(): ?string
    {
        return $this->tab;
    }
}
