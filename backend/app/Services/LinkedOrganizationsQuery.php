<?php

namespace App\Services;

use App\Models\GeneratorGestorRelationship;
use App\Models\GeneratorSubgestorRelationship;
use App\Models\Organization;
use App\Models\SubgestorGestorRelationship;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Spec 007 (research R1/R3): vínculos comerciales de la organización del
 * actor desde una perspectiva ("gestores", "generadores", "subgestores").
 *
 * Cada perspectiva une en el servidor (`UNION ALL`) las dos fuentes que la
 * alimentan y pagina UNA sola vez sobre el resultado combinado, para que la
 * página 2 sea la continuación real de la 1.
 *
 * Una fuente entra solo si:
 *  - la organización del actor tiene ACTIVO el rol que la habilita
 *    (FR-012, `Organization::activeBusinessRoleCodes()`), y
 *  - el usuario tiene el permiso `.read` de ese tipo de vínculo (FR-005).
 *
 * Toda fila filtra por la columna PROPIA de la organización del actor, así
 * que nunca se devuelve un vínculo en el que no es parte (FR-015). La
 * organización del actor es `tenant_organization_id`, el mismo criterio que
 * las políticas de las tres relaciones.
 *
 * No toca los tres endpoints de relaciones existentes (R2, FR-020).
 */
class LinkedOrganizationsQuery
{
    public const COUNTERPARTIES = ['gestores', 'generadores', 'subgestores'];

    public const DEFAULT_PER_PAGE = 15;

    public const MAX_PER_PAGE = 100;

    /**
     * Tabla de fuentes por perspectiva (research R3). `owner_is_provider`
     * indica si la organización del actor es el proveedor del vínculo -- el
     * único lado que las políticas `revoke` dejan revocar (FR-016/FR-017).
     *
     * @var array<string, list<array{source: string, model: class-string<Model>, own_column: string, counterparty_column: string, required_role: string, permission_prefix: string, owner_is_provider: bool, link_type: string}>>
     */
    private const SOURCES = [
        // FR-009
        'gestores' => [
            [
                'source' => 'generator_gestor',
                'model' => GeneratorGestorRelationship::class,
                'own_column' => 'generator_organization_id',
                'counterparty_column' => 'gestor_organization_id',
                'required_role' => 'GENERATOR',
                'permission_prefix' => 'generator_gestor_relationships',
                'owner_is_provider' => false,
                'link_type' => 'GENERATOR_OF_GESTOR',
            ],
            [
                'source' => 'subgestor_gestor',
                'model' => SubgestorGestorRelationship::class,
                'own_column' => 'subgestor_organization_id',
                'counterparty_column' => 'gestor_organization_id',
                'required_role' => 'SUBGESTOR',
                'permission_prefix' => 'subgestor_gestor_relationships',
                'owner_is_provider' => true,
                'link_type' => 'SUBGESTOR_OF_GESTOR',
            ],
        ],
        // FR-010
        'generadores' => [
            [
                'source' => 'generator_gestor',
                'model' => GeneratorGestorRelationship::class,
                'own_column' => 'gestor_organization_id',
                'counterparty_column' => 'generator_organization_id',
                'required_role' => 'GESTOR',
                'permission_prefix' => 'generator_gestor_relationships',
                'owner_is_provider' => true,
                'link_type' => 'CLIENT_AS_GESTOR',
            ],
            [
                'source' => 'generator_subgestor',
                'model' => GeneratorSubgestorRelationship::class,
                'own_column' => 'subgestor_organization_id',
                'counterparty_column' => 'generator_organization_id',
                'required_role' => 'SUBGESTOR',
                'permission_prefix' => 'generator_subgestor_relationships',
                'owner_is_provider' => true,
                'link_type' => 'CLIENT_AS_SUBGESTOR',
            ],
        ],
        // FR-011
        'subgestores' => [
            [
                'source' => 'generator_subgestor',
                'model' => GeneratorSubgestorRelationship::class,
                'own_column' => 'generator_organization_id',
                'counterparty_column' => 'subgestor_organization_id',
                'required_role' => 'GENERATOR',
                'permission_prefix' => 'generator_subgestor_relationships',
                'owner_is_provider' => false,
                'link_type' => 'GENERATOR_OF_SUBGESTOR',
            ],
            [
                'source' => 'subgestor_gestor',
                'model' => SubgestorGestorRelationship::class,
                'own_column' => 'gestor_organization_id',
                'counterparty_column' => 'subgestor_organization_id',
                'required_role' => 'GESTOR',
                'permission_prefix' => 'subgestor_gestor_relationships',
                'owner_is_provider' => false,
                'link_type' => 'SUBGESTOR_FOR_GESTOR',
            ],
        ],
    ];

    /**
     * @return LengthAwarePaginator<int, array{source: string, relationship_id: int, link_type: string, counterparty: array{id: int, legal_name: ?string, is_reference_gestor?: bool}, is_active: bool, created_at: ?string, can_revoke: bool}>
     */
    public function paginate(User $actor, string $counterparty, bool $activeOnly, int $perPage): LengthAwarePaginator
    {
        $organizationId = $actor->tenant_organization_id;
        $permissions = $actor->effectivePermissionCodes();
        $sources = $this->applicableSources($actor, $counterparty, $permissions);

        if ($organizationId === null || $sources === []) {
            return new LengthAwarePaginator([], 0, $perPage, Paginator::resolveCurrentPage(), [
                'path' => Paginator::resolveCurrentPath(),
            ]);
        }

        $union = null;

        foreach ($sources as $source) {
            $select = $this->sourceQuery($source, $organizationId, $activeOnly);
            $union = $union === null ? $select : $union->unionAll($select);
        }

        $page = DB::query()
            ->fromSub($union, 'linked')
            ->orderByDesc('created_at')
            ->orderByDesc('source')
            ->orderByDesc('relationship_id')
            ->paginate($perPage);

        $rows = collect($page->items());
        $counterpartyIds = $rows->pluck('counterparty_id')->map(fn ($id) => (int) $id)->unique()->values();

        // Nombres de las contrapartes en UNA consulta (sin N+1). Solo `id` y
        // `legal_name`: nunca NIT, sedes ni contactos (contracts/api.md).
        $legalNames = Organization::query()->whereIn('id', $counterpartyIds)->pluck('legal_name', 'id');

        // FR-014: solo en la perspectiva gestores se marca al Gestor externo.
        $referenceGestorIds = $counterparty === 'gestores'
            ? $this->referenceGestorIds($counterpartyIds->all())
            : null;

        $revokable = collect($sources)
            ->filter(fn (array $source) => $source['owner_is_provider'] && in_array($source['permission_prefix'].'.revoke', $permissions, true))
            ->pluck('source')
            ->all();

        $page->setCollection($rows->map(function (object $row) use ($legalNames, $referenceGestorIds, $revokable) {
            $counterpartyId = (int) $row->counterparty_id;
            $counterparty = ['id' => $counterpartyId, 'legal_name' => $legalNames[$counterpartyId] ?? null];

            if ($referenceGestorIds !== null) {
                $counterparty['is_reference_gestor'] = in_array($counterpartyId, $referenceGestorIds, true);
            }

            return [
                'source' => $row->source,
                'relationship_id' => (int) $row->relationship_id,
                'link_type' => $row->link_type,
                'counterparty' => $counterparty,
                'is_active' => (bool) $row->is_active,
                'created_at' => $row->created_at === null ? null : Carbon::parse($row->created_at)->toJSON(),
                // FR-017: misma regla que las políticas `revoke` -- la
                // organización del actor es el proveedor y el usuario tiene
                // el permiso `.revoke` de ese tipo de vínculo. Un vínculo ya
                // revocado no se ofrece revocar otra vez (hallazgo B2,
                // especialista-seguridad, T027).
                'can_revoke' => (bool) $row->is_active
                    && (bool) $row->owner_is_provider
                    && in_array($row->source, $revokable, true),
            ];
        }));

        return $page;
    }

    /**
     * FR-012 + FR-005: fuentes de la perspectiva habilitadas por un rol
     * organizacional ACTIVO y por el permiso `.read` del usuario.
     *
     * @param  list<string>  $permissions
     * @return list<array{source: string, model: class-string<Model>, own_column: string, counterparty_column: string, required_role: string, permission_prefix: string, owner_is_provider: bool, link_type: string}>
     */
    private function applicableSources(User $actor, string $counterparty, array $permissions): array
    {
        $activeRoles = $actor->tenantOrganization?->activeBusinessRoleCodes() ?? [];

        return array_values(array_filter(
            self::SOURCES[$counterparty],
            fn (array $source) => in_array($source['required_role'], $activeRoles, true)
                && in_array($source['permission_prefix'].'.read', $permissions, true),
        ));
    }

    /**
     * Proyección uniforme de una fuente. Los literales vienen de la tabla
     * SOURCES (constantes del código), nunca de la entrada del usuario. Se
     * parte del modelo para respetar `SoftDeletes`.
     *
     * @param  array{source: string, model: class-string<Model>, own_column: string, counterparty_column: string, required_role: string, permission_prefix: string, owner_is_provider: bool, link_type: string}  $source
     */
    private function sourceQuery(array $source, int $organizationId, bool $activeOnly): Builder
    {
        return $source['model']::query()
            ->select([
                DB::raw("'{$source['source']}'::text as source"),
                'id as relationship_id',
                DB::raw("'{$source['link_type']}'::text as link_type"),
                $source['counterparty_column'].' as counterparty_id',
                'is_active',
                'created_at',
                DB::raw(($source['owner_is_provider'] ? 'true' : 'false').' as owner_is_provider'),
            ])
            ->where($source['own_column'], $organizationId)
            ->when($activeOnly, fn ($query) => $query->where('is_active', true))
            ->toBase();
    }

    /**
     * Gestores externos (no operan en la plataforma) entre las contrapartes,
     * en UNA consulta. Mismo criterio que
     * `SubgestorGestorRelationshipController::index` y
     * `Organization::isReferenceGestor()`.
     *
     * @param  list<int>  $organizationIds
     * @return list<int>
     */
    private function referenceGestorIds(array $organizationIds): array
    {
        if ($organizationIds === []) {
            return [];
        }

        return Organization::query()
            ->whereIn('id', $organizationIds)
            ->whereHas('businessRoles', fn ($query) => $query
                ->where('organization_business_roles.is_active', true)
                ->where('organization_business_roles.operates_in_platform', false)
                ->where('business_roles.is_active', true)
                ->where('business_roles.can_treat_waste', true))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }
}
