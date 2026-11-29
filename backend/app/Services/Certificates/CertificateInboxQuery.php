<?php

namespace App\Services\Certificates;

use App\Models\Branch;
use App\Models\Certificate;
use App\Models\Organization;
use App\Models\User;
use App\Models\Waste;
use App\Policies\CertificatePolicy;
use App\Services\PdfDocumentRenderer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Spec 021 (T027; contracts §1 y §1b; FR-017, FR-018; research R10):
 * bandeja de certificados. Todas las pestañas parten de
 * `Certificate::visibleTo()` (la definición única de R10) y se acotan por
 * las perspectivas del actor ({@see self::perspectivesOf()}):
 *
 *   - GESTOR (gestor emisor): `drafts` (sin emitir), `issued` (emitidos
 *     vigentes salvo los de corrección pedida), `correction` (corrección
 *     pedida por el Subgestor), `revoked`;
 *   - SUBGESTOR: `to_enable` (PENDING_ENABLEMENT), `retained` (RETAINED),
 *     `enabled` (AVAILABLE), `correction` (CORRECTION_REQUESTED), todos
 *     vigentes, y `revoked`: todo lo que ve el Subgestor cae en alguna;
 *   - GENERATOR y PARENT (generador y matriz, RN-188): `available`
 *     (disponibles vigentes), `revoked` y `third_party` (solo lectura); la
 *     visibilidad ya exige que les hayan quedado disponibles alguna vez;
 *   - TRANSPORTER: `third_party` (US5, {@see ThirdPartyInboxQuery});
 *   - STAFF: `drafts`, `issued`, `revoked` de todos.
 *
 * Una organización con varias perspectivas (p. ej. gestor y Subgestor) ve la
 * UNIÓN de sus pestañas, en el orden de sus perspectivas; una pestaña
 * homónima de dos perspectivas (`correction`, `revoked`, `third_party`)
 * muestra la unión de ambos conjuntos. `meta.perspective` es la principal
 * (la primera) y `meta.perspectives`, todas.
 *
 * Sin `tab`, la primera de la unión. Una pestaña de otra perspectiva llega
 * vacía; una desconocida la rechaza el controlador (422). Los filtros
 * (`generator_id`, `branch_id`, `service_request_id`,
 * `service_request_code`, `waste_id`, `from`/`to` por `issued_at`, en
 * `drafts` por `created_at`, días de Colombia; spec 028: `ready_to_issue`,
 * solo en `drafts`) aplican a la lista y a los conteos.
 *
 * @phpstan-type InboxFilters array{generator_id?: int, branch_id?: int, service_request_id?: int, service_request_code?: string, waste_id?: int, from?: string, to?: string}
 */
final class CertificateInboxQuery
{
    public const PERSPECTIVE_TRANSPORTER = 'TRANSPORTER';

    public const TABS_BY_PERSPECTIVE = [
        CertificatePolicy::PERSPECTIVE_GESTOR => ['drafts', 'issued', 'correction', 'revoked'],
        CertificatePolicy::PERSPECTIVE_SUBGESTOR => ['to_enable', 'retained', 'enabled', 'correction', 'revoked'],
        CertificatePolicy::PERSPECTIVE_GENERATOR => ['available', 'revoked', 'third_party'],
        CertificatePolicy::PERSPECTIVE_PARENT => ['available', 'revoked', 'third_party'],
        self::PERSPECTIVE_TRANSPORTER => ['third_party'],
        CertificatePolicy::PERSPECTIVE_STAFF => ['drafts', 'issued', 'revoked'],
    ];

    public const TABS = ['drafts', 'issued', 'correction', 'revoked', 'to_enable', 'retained', 'enabled', 'available', 'third_party'];

    /**
     * Spec 028 (B6): el filtro `ready_to_issue` simula la emisión de, como
     * máximo, este número de borradores (los más recientes de la pestaña);
     * la respuesta indica si se cortó (`meta.ready_to_issue_truncated`).
     */
    public const READY_TO_ISSUE_LIMIT = 200;

    /** Para los tests; en producción es `READY_TO_ISSUE_LIMIT`. */
    public static int $readyToIssueLimit = self::READY_TO_ISSUE_LIMIT;

    public const FILTERS = ['generator_id', 'branch_id', 'service_request_id', 'service_request_code', 'waste_id', 'from', 'to', 'ready_to_issue'];

    /**
     * Contracts §1 (`meta.perspectives`): todas las perspectivas del actor,
     * la principal primero. Staff, solo STAFF. Si no, por el rol de negocio
     * activo de su organización, en este orden: GESTOR, SUBGESTOR, PARENT si
     * tiene hijas directas (RN-188; reemplaza a GENERATOR, mismas pestañas y
     * alcance) o GENERATOR, y TRANSPORTER si tiene el rol TRANSPORTER o es la
     * transportadora de algún descargue EXTERNAL (US5). Sin ninguna,
     * TRANSPORTER (bandeja vacía).
     *
     * @return non-empty-list<string>
     */
    public static function perspectivesOf(User $actor): array
    {
        if ($actor->isPlatformStaff()) {
            return [CertificatePolicy::PERSPECTIVE_STAFF];
        }

        $organization = $actor->tenantOrganization;

        if ($organization === null) {
            return [self::PERSPECTIVE_TRANSPORTER];
        }

        $roles = $organization->activeBusinessRoleCodes();
        $perspectives = [];

        if (in_array('GESTOR', $roles, true)) {
            $perspectives[] = CertificatePolicy::PERSPECTIVE_GESTOR;
        }

        if (in_array('SUBGESTOR', $roles, true)) {
            $perspectives[] = CertificatePolicy::PERSPECTIVE_SUBGESTOR;
        }

        if (Organization::query()->where('parent_organization_id', $organization->id)->exists()) {
            $perspectives[] = CertificatePolicy::PERSPECTIVE_PARENT;
        } elseif (in_array('GENERATOR', $roles, true)) {
            $perspectives[] = CertificatePolicy::PERSPECTIVE_GENERATOR;
        }

        if (in_array('TRANSPORTER', $roles, true) || ThirdPartyInboxQuery::hasExternalReceptions($organization->id)) {
            $perspectives[] = self::PERSPECTIVE_TRANSPORTER;
        }

        return $perspectives === [] ? [self::PERSPECTIVE_TRANSPORTER] : $perspectives;
    }

    /** Contracts §1 (`meta.perspective`): la principal del actor. */
    public static function perspectiveOf(User $actor): string
    {
        return self::perspectivesOf($actor)[0];
    }

    /** @return list<string> */
    public static function tabsFor(string $perspective): array
    {
        return self::TABS_BY_PERSPECTIVE[$perspective];
    }

    /**
     * Unión de las pestañas de varias perspectivas, en su orden.
     *
     * @param  list<string>  $perspectives
     * @return list<string>
     */
    public static function tabsForAll(array $perspectives): array
    {
        $tabs = [];

        foreach ($perspectives as $perspective) {
            foreach (self::tabsFor($perspective) as $tab) {
                if (! in_array($tab, $tabs, true)) {
                    $tabs[] = $tab;
                }
            }
        }

        return $tabs;
    }

    /**
     * Certificados de una pestaña: la unión, por cada perspectiva del actor
     * que tiene esa pestaña, de su alcance y su condición. `third_party` no
     * es de certificados EcoLink ({@see ThirdPartyInboxQuery}).
     *
     * @param  list<string>  $perspectives
     * @param  InboxFilters  $filters
     * @return Builder<Certificate>
     */
    public static function tab(User $actor, array $perspectives, string $tab, array $filters = []): Builder
    {
        $query = Certificate::query()->visibleTo($actor);
        $owners = array_values(array_filter($perspectives, fn (string $perspective) => in_array($tab, self::tabsFor($perspective), true)));

        if ($owners === [] || $tab === 'third_party') {
            return $query->whereRaw('1 = 0');
        }

        $organizationId = $actor->tenant_organization_id;

        $query->where(function (Builder $union) use ($owners, $tab, $organizationId) {
            foreach ($owners as $perspective) {
                $union->orWhere(fn (Builder $branch) => self::scopeTab($branch, $perspective, $tab, $organizationId));
            }
        });

        self::applyFilters($query, $tab, $filters);

        return $query;
    }

    /**
     * Alcance de una perspectiva y condición de la pestaña.
     *
     * @param  Builder<Certificate>  $query
     */
    private static function scopeTab(Builder $query, string $perspective, string $tab, ?int $organizationId): void
    {
        $current = fn (Builder $builder) => $builder->whereNotNull('certificates.issued_at')->whereNull('certificates.revoked_at');

        match ($perspective) {
            CertificatePolicy::PERSPECTIVE_STAFF => $query,
            CertificatePolicy::PERSPECTIVE_GESTOR => $query->where('certificates.gestor_organization_id', $organizationId),
            CertificatePolicy::PERSPECTIVE_SUBGESTOR => $query->where('certificates.subgestor_organization_id', $organizationId)->whereNotNull('certificates.issued_at'),
            default => $query->where(fn (Builder $owner) => $owner
                ->where('certificates.generator_organization_id', $organizationId)
                ->orWhereIn('certificates.generator_organization_id', fn (QueryBuilder $children) => $children
                    ->select('id')->from('organizations')->where('parent_organization_id', $organizationId))),
        };

        match ($tab) {
            'drafts' => $query->whereNull('certificates.issued_at'),
            'issued' => $current($query)->when(
                $perspective === CertificatePolicy::PERSPECTIVE_GESTOR,
                fn (Builder $issued) => $issued->where('certificates.delivery_status', '!=', Certificate::DELIVERY_CORRECTION_REQUESTED),
            ),
            'correction' => $current($query)->where('certificates.delivery_status', Certificate::DELIVERY_CORRECTION_REQUESTED),
            'revoked' => $query->whereNotNull('certificates.revoked_at'),
            'to_enable' => $current($query)->where('certificates.delivery_status', Certificate::DELIVERY_PENDING_ENABLEMENT),
            'retained' => $current($query)->where('certificates.delivery_status', Certificate::DELIVERY_RETAINED),
            'enabled', 'available' => $current($query)->where('certificates.delivery_status', Certificate::DELIVERY_AVAILABLE),
        };
    }

    /**
     * @param  Builder<Certificate>  $query
     * @return Builder<Certificate>
     */
    public static function withRowColumns(Builder $query): Builder
    {
        return $query->select('certificates.*')
            ->withCount('items as waste_count')
            ->withSum('items as total_kg', 'quantity_kg');
    }

    /**
     * @param  Builder<Certificate>  $query
     * @return Builder<Certificate>
     */
    public static function order(Builder $query): Builder
    {
        return $query->orderByRaw('coalesce(certificates.issued_at, certificates.created_at) desc')->orderByDesc('certificates.id');
    }

    /**
     * @param  list<string>  $perspectives
     * @param  InboxFilters  $filters
     * @return array<string, int>
     */
    public static function counts(User $actor, array $perspectives, array $filters = []): array
    {
        return collect(self::tabsForAll($perspectives))
            ->mapWithKeys(fn (string $tab) => [$tab => $tab === 'third_party'
                ? ThirdPartyInboxQuery::rows($actor, $perspectives, $filters)->count()
                : self::tab($actor, $perspectives, $tab, $filters)->count()])
            ->all();
    }

    /**
     * Contracts §1b: generadores, sedes y residuos de los certificados
     * visibles para el actor.
     *
     * @return array{generators: list<array{id: int, name: string}>, branches: list<array{id: int, name: string, generator_id: int}>, wastes: list<array{id: int, name: string}>}
     */
    public static function filterOptions(User $actor): array
    {
        $visible = fn (string $column) => Certificate::query()->visibleTo($actor)->select("certificates.{$column}");

        return [
            'generators' => Organization::query()
                ->whereIn('id', $visible('generator_organization_id'))
                ->orderBy('legal_name')->orderBy('id')
                ->get(['id', 'legal_name'])
                ->map(fn (Organization $organization) => ['id' => $organization->id, 'name' => $organization->legal_name])
                ->values()->all(),
            'branches' => Branch::query()
                ->whereIn('id', $visible('generator_branch_id'))
                ->orderBy('name')->orderBy('id')
                ->get(['id', 'name', 'organization_id'])
                ->map(fn (Branch $branch) => ['id' => $branch->id, 'name' => $branch->name, 'generator_id' => $branch->organization_id])
                ->values()->all(),
            'wastes' => Waste::query()->withTrashed()
                ->whereIn('id', DB::table('certificate_items')->select('waste_id')->whereIn('certificate_id', $visible('id')))
                ->orderBy('name')->orderBy('id')
                ->get(['id', 'name'])
                ->map(fn (Waste $waste) => ['id' => $waste->id, 'name' => $waste->name])
                ->values()->all(),
        ];
    }

    /**
     * @param  Builder<Certificate>  $query
     * @param  InboxFilters  $filters
     */
    private static function applyFilters(Builder $query, string $tab, array $filters): void
    {
        $query
            ->when(isset($filters['generator_id']), fn (Builder $q) => $q->where('certificates.generator_organization_id', (int) $filters['generator_id']))
            ->when(isset($filters['branch_id']), fn (Builder $q) => $q->where('certificates.generator_branch_id', (int) $filters['branch_id']))
            ->when(isset($filters['service_request_id']), fn (Builder $q) => $q->where('certificates.service_request_id', (int) $filters['service_request_id']))
            ->when(isset($filters['service_request_code']), fn (Builder $q) => $q->whereIn('certificates.service_request_id', fn (QueryBuilder $requests) => $requests
                ->select('id')->from('waste_service_requests')->where('request_code', (string) $filters['service_request_code'])))
            ->when(isset($filters['waste_id']), fn (Builder $q) => $q->whereExists(fn (QueryBuilder $items) => $items
                ->select(DB::raw(1))->from('certificate_items as ci')
                ->whereColumn('ci.certificate_id', 'certificates.id')
                ->where('ci.waste_id', (int) $filters['waste_id'])));

        $column = $tab === 'drafts' ? 'certificates.created_at' : 'certificates.issued_at';
        $timezone = PdfDocumentRenderer::DISPLAY_TIMEZONE;

        if (isset($filters['from'])) {
            $query->where($column, '>=', Carbon::createFromFormat('!Y-m-d', $filters['from'], $timezone)->utc());
        }

        if (isset($filters['to'])) {
            $query->where($column, '<', Carbon::createFromFormat('!Y-m-d', $filters['to'], $timezone)->addDay()->utc());
        }

        // Spec 028 (FR-012, contracts §3, B6): borradores que hoy se pueden
        // emitir, entre los más recientes de la pestaña (hasta el límite).
        if (filter_var($filters['ready_to_issue'] ?? false, FILTER_VALIDATE_BOOLEAN) && $tab === 'drafts') {
            $candidates = self::order((clone $query)->select('certificates.id'))->limit(self::$readyToIssueLimit)->pluck('certificates.id')->all();
            $query->whereIn('certificates.id', CertificateLotAvailability::readyCertificateIds($candidates));
        }
    }

    /**
     * B6: si el filtro `ready_to_issue` de la pestaña dejó borradores sin
     * evaluar (más que el límite).
     *
     * @param  list<string>  $perspectives
     * @param  InboxFilters  $filters
     */
    public static function readyToIssueTruncated(User $actor, array $perspectives, array $filters): bool
    {
        return self::tab($actor, $perspectives, 'drafts', array_diff_key($filters, ['ready_to_issue' => true]))->count() > self::$readyToIssueLimit;
    }
}
