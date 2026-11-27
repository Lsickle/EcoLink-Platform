<?php

namespace App\Http\Resources;

use App\Models\SecurityLog;
use App\Models\User;
use App\Models\WeightDistribution;
use App\Models\WeightDistributionImport;
use App\Services\WeightDistribution\WeightDistributionMatrix;
use App\Services\WeightDistribution\WeightDistributionService;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;

/**
 * Spec 020 (US1, T017; contracts §2; FR-005, FR-017, FR-018): detalle de una
 * distribución de pesos.
 *
 *   - `groups`, `columns`, `rows` y `cells` salen de
 *     `WeightDistributionMatrix` (dos consultas con JOIN, sin N+1). Las celdas
 *     que no aparecen en `cells` están bloqueadas.
 *   - `permissions.manage` = `WeightDistributionPolicy::manage()` y
 *     `permissions.annul` = `WeightDistributionPolicy::annul()` y que no
 *     respalde un certificado emitido vigente (spec 021, ECO-441).
 *   - Anulación (T055, contracts §4b, FR-025): `annulled_at`, `annulled_by`
 *     (`{name}`), `annulment_reason`, `replaced_by_uuid` y
 *     `annulled_predecessors` (las anuladas anteriores del mismo descargue,
 *     en orden cronológico: la más antigua primero), siempre presentes, con
 *     null / [] cuando no aplican. La anulada se consulta en solo lectura con
 *     la misma visibilidad. El motivo va a las partes (lo excluye solo la
 *     auditoría).
 *   - `timeline` (T042, FR-019): CREATED y AUTO_CONFIRMED (del sistema,
 *     `user` null), DRAFT_SAVED (auditoría `WEIGHT_DISTRIBUTION_DRAFT_SAVED`
 *     guardada desde la pantalla; el guardado de una plantilla aceptada sale
 *     como IMPORT_ACCEPTED), IMPORT_ACCEPTED / IMPORT_REJECTED
 *     (`weight_distribution_imports`, con `detail.error_count`) y CONFIRMED
 *     (`confirmed_at` / `confirmed_by_user_id`) y ANNULLED (`annulled_*`, con
 *     `detail.reason`), en orden cronológico.
 *
 * Cargar con {@see self::loadFor()}.
 *
 * @mixin WeightDistribution
 */
class WeightDistributionResource extends JsonResource
{
    /** @var list<string> */
    public const RELATIONS = [
        'status:id,code,name',
        'reception:id,uuid,transport_route_id,weighed_at,mode',
        'reception.route:id,route_code',
        'receivingOrganization:id,legal_name',
        'confirmedBy:id,username,person_id',
        'confirmedBy.person:id,full_name',
        'annulledBy:id,username,person_id',
        'annulledBy.person:id,full_name',
        'replacedBy:id,uuid',
        'carrierOrganization:id,legal_name',
        'imports:id,weight_distribution_id,uploaded_by,status,error_count,created_at',
        'imports.uploader:id,username,person_id,tenant_organization_id',
        'imports.uploader.person:id,full_name',
        'imports.uploader.tenantOrganization:id,legal_name',
    ];

    /** Orden entre eventos del mismo instante. */
    private const TIMELINE_RANK = ['CREATED' => 0, 'DRAFT_SAVED' => 1, 'IMPORT_REJECTED' => 1, 'IMPORT_ACCEPTED' => 1, 'CONFIRMED' => 2, 'AUTO_CONFIRMED' => 2, 'ANNULLED' => 3];

    public static function loadFor(WeightDistribution $distribution): WeightDistribution
    {
        return $distribution->load(self::RELATIONS);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $distribution = $this->resource;
        $matrix = WeightDistributionMatrix::for($distribution);
        $actor = $request->user();

        return [
            'uuid' => $distribution->uuid,
            'mode' => $distribution->mode,
            'status' => $distribution->status === null ? null : ['code' => $distribution->status->code, 'name' => $distribution->status->name],
            'version' => $distribution->version,
            'structure_hash' => $distribution->structure_hash,
            'reception' => [
                'uuid' => $distribution->reception?->uuid,
                'weighed_at' => $distribution->reception?->weighed_at?->toIso8601ZuluString(),
                'route_code' => $distribution->reception?->route?->route_code,
                'receiving_organization' => $distribution->receivingOrganization === null ? null : [
                    'id' => $distribution->receivingOrganization->id,
                    'name' => $distribution->receivingOrganization->legal_name,
                ],
            ],
            'groups' => array_map(fn (array $group) => [
                'id' => $group['id'],
                'treatment' => $group['treatment'],
                'gestor' => $group['gestor'],
                'base_kg' => $group['base_kg'],
                'base_source' => $group['base_source'],
                'conciliation_uuid' => $group['conciliation_uuid'],
                'sum_kg' => $group['sum_kg'],
                'difference_kg' => $group['difference_kg'],
            ], $matrix->groups()),
            'columns' => $matrix->columns(),
            'rows' => $matrix->rows(),
            'cells' => (object) $matrix->cells(),
            'confirmed_at' => $distribution->confirmed_at?->toIso8601ZuluString(),
            'confirmed_by' => $distribution->confirmedBy === null ? null : ['name' => self::userName($distribution->confirmedBy)],
            'annulled_at' => $distribution->annulled_at?->toIso8601ZuluString(),
            'annulled_by' => $distribution->annulledBy === null ? null : ['name' => self::userName($distribution->annulledBy)],
            'annulment_reason' => $distribution->annulment_reason,
            'replaced_by_uuid' => $distribution->replacedBy?->uuid,
            'annulled_predecessors' => self::annulledPredecessors($distribution),
            'timeline' => self::timeline($distribution),
            'permissions' => [
                'manage' => $actor !== null && Gate::forUser($actor)->allows('manage', $distribution),
                // Spec 021 (FR-022, ECO-441): no se anula si respalda un certificado emitido vigente.
                'annul' => $actor !== null && Gate::forUser($actor)->allows('annul', $distribution) && ! WeightDistributionService::isCertified($distribution)
                    // Spec 025 (FR-013): tampoco con tratamientos registrados.
                    && ! WeightDistributionService::hasTreatments($distribution),
            ],
        ];
    }

    /**
     * FR-019 (contracts §2): `{type, at, user: {name}|null, organization:
     * {name}|null, detail}`; `user` null = el sistema.
     *
     * @return list<array{type: string, at: ?string, user: array{name: ?string}|null, organization: array{name: ?string}|null, detail: object|array<string, mixed>}>
     */
    private static function timeline(WeightDistribution $distribution): array
    {
        $events = [self::event('CREATED', $distribution->created_at, null, null, ['mode' => $distribution->mode])];

        $drafts = SecurityLog::query()
            ->where('event_type', 'WEIGHT_DISTRIBUTION_DRAFT_SAVED')
            ->where('metadata->weight_distribution_id', $distribution->id)
            ->whereRaw("coalesce(metadata->>'source', ?) <> ?", [WeightDistributionService::SOURCE_SCREEN, WeightDistributionService::SOURCE_IMPORT])
            ->with(['user:id,username,person_id', 'user.person:id,full_name', 'tenantOrganization:id,legal_name'])
            ->orderBy('occurred_at')->orderBy('id')
            ->get(['id', 'user_id', 'tenant_organization_id', 'metadata', 'occurred_at']);

        foreach ($drafts as $log) {
            $events[] = self::event('DRAFT_SAVED', $log->occurred_at, $log->user, $log->tenantOrganization?->legal_name, ['version' => $log->metadata['version'] ?? null]);
        }

        foreach ($distribution->imports as $import) {
            $events[] = self::event(
                $import->status === WeightDistributionImport::STATUS_ACCEPTED ? 'IMPORT_ACCEPTED' : 'IMPORT_REJECTED',
                $import->created_at, $import->uploader, $import->uploader?->tenantOrganization?->legal_name, ['error_count' => $import->error_count],
            );
        }

        if ($distribution->isConfirmed()) {
            $events[] = $distribution->isAutomatic()
                ? self::event('AUTO_CONFIRMED', $distribution->confirmed_at, null, null, [])
                : self::event('CONFIRMED', $distribution->confirmed_at, $distribution->confirmedBy, $distribution->carrierOrganization?->legal_name, []);
        }

        if ($distribution->isAnnulled()) {
            $events[] = self::event('ANNULLED', $distribution->annulled_at, $distribution->annulledBy, $distribution->carrierOrganization?->legal_name, ['reason' => $distribution->annulment_reason]);
        }

        usort($events, fn (array $a, array $b) => [$a['sort'], self::TIMELINE_RANK[$a['type']]] <=> [$b['sort'], self::TIMELINE_RANK[$b['type']]]);

        return array_map(function (array $event) {
            unset($event['sort']);

            return $event;
        }, $events);
    }

    /**
     * Contracts §4b (FR-025): las anuladas anteriores del mismo descargue
     * (creadas antes que esta), la más antigua primero. Misma visibilidad que
     * esta: son del mismo descargue y de las mismas partes.
     *
     * @return list<array{uuid: string, annulled_at: ?string, annulled_by: array{name: ?string}|null, reason: ?string}>
     */
    private static function annulledPredecessors(WeightDistribution $distribution): array
    {
        return WeightDistribution::query()
            ->where('unload_reception_id', $distribution->unload_reception_id)
            // T058 A7: defensa en profundidad, solo las de las mismas partes.
            ->where('carrier_organization_id', $distribution->carrier_organization_id)
            ->where('receiving_organization_id', $distribution->receiving_organization_id)
            ->whereNotNull('annulled_at')
            ->where('id', '<', $distribution->id)
            ->with(['annulledBy:id,username,person_id', 'annulledBy.person:id,full_name'])
            ->orderBy('annulled_at')->orderBy('id')
            ->get(['id', 'uuid', 'annulled_at', 'annulled_by_user_id', 'annulment_reason'])
            ->map(fn (WeightDistribution $predecessor) => [
                'uuid' => $predecessor->uuid,
                'annulled_at' => $predecessor->annulled_at?->toIso8601ZuluString(),
                'annulled_by' => $predecessor->annulledBy === null ? null : ['name' => self::userName($predecessor->annulledBy)],
                'reason' => $predecessor->annulment_reason,
            ])
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $detail
     * @return array<string, mixed>
     */
    private static function event(string $type, ?CarbonInterface $at, ?User $user, ?string $organization, array $detail): array
    {
        return [
            'type' => $type,
            'at' => $at?->toIso8601ZuluString(),
            'user' => $user === null ? null : ['name' => self::userName($user)],
            'organization' => $organization === null ? null : ['name' => $organization],
            'detail' => $detail === [] ? (object) [] : $detail,
            'sort' => $at?->getTimestamp() ?? 0,
        ];
    }

    private static function userName(User $user): ?string
    {
        return $user->person?->full_name ?? $user->username;
    }
}
