<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Conciliation;
use App\Models\Organization;
use App\Models\UnloadReception;
use App\Models\UnloadReceptionGroup;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Spec 019 (US2, T023; contracts §1 y §1b, FR-016, FR-020, FR-023): alcances
 * de la bandeja "Conciliación de pesos". La tarjeta del Inicio
 * (`ConciliationsPendingCard`) cuenta con estos mismos alcances (SC-002 de la
 * spec 017).
 *
 * La visibilidad sale siempre de los scopes del modelo
 * (`UnloadReceptionGroup::scopeAwaitingConciliationFor`,
 * `Conciliation::scopeVisibleTo`), igual que `ConciliationPolicy::view()`.
 * Los builders vuelven sin orden, para poder contarlos; el orden lo agregan
 * {@see self::orderGroups()} y {@see self::orderConciliations()}.
 *
 * @phpstan-type InboxFilters array{counterpart_organization_id?: int|string|null, receiving_branch_id?: int|string|null, weighed_from?: string|null, weighed_to?: string|null}
 */
final class ConciliationInboxQuery
{
    public const TAB_TO_CONCILIATE = 'to_conciliate';

    public const TAB_AWAITING_ME = 'awaiting_me';

    public const TAB_AWAITING_OTHER = 'awaiting_other';

    public const TAB_AGREED = 'agreed';

    public const TAB_OPEN = 'open';

    /** FR-020: pestañas del tenant. */
    public const TENANT_TABS = [self::TAB_TO_CONCILIATE, self::TAB_AWAITING_ME, self::TAB_AWAITING_OTHER, self::TAB_AGREED];

    /** FR-020: para el staff, las dos pestañas de turno se reemplazan por "Abiertas". */
    public const STAFF_TABS = [self::TAB_TO_CONCILIATE, self::TAB_OPEN, self::TAB_AGREED];

    /** @return list<string> */
    public static function tabsFor(User $actor): array
    {
        return $actor->isPlatformStaff() ? self::STAFF_TABS : self::TENANT_TABS;
    }

    /**
     * Pestaña "Por conciliar": grupos fuera de tolerancia, de recepciones
     * cerradas y sin conciliación, sin ventana de días (FR-023).
     *
     * @param  InboxFilters  $filters
     * @return Builder<UnloadReceptionGroup>
     */
    public static function toConciliate(User $actor, array $filters = []): Builder
    {
        $query = UnloadReceptionGroup::query()->awaitingConciliationFor($actor);

        if (self::hasReceptionFilters($filters)) {
            $query->whereHas('reception', function (Builder $reception) use ($actor, $filters) {
                self::applyReceptionFilters($reception, $actor, $filters);
                self::applyCounterpart($reception, $actor, $filters['counterpart_organization_id'] ?? null, 'tenant_organization_id', 'receiving_organization_id');
            });
        }

        return $query;
    }

    /**
     * Pestañas de conciliaciones: `awaiting_me` y `awaiting_other` (tenant),
     * `open` (staff) y `agreed`. Invariante de la tabla: sin acordar hay
     * turno (`conciliations_turn_check`).
     *
     * @param  InboxFilters  $filters
     * @return Builder<Conciliation>
     */
    public static function conciliations(User $actor, string $tab, array $filters = []): Builder
    {
        $query = Conciliation::query()->visibleTo($actor);
        $organizationId = $actor->tenant_organization_id;

        match ($tab) {
            self::TAB_AWAITING_ME => $query->whereNull('agreed_at')->where('awaiting_organization_id', $organizationId),
            self::TAB_AWAITING_OTHER => $query->whereNull('agreed_at')->where('awaiting_organization_id', '!=', $organizationId),
            self::TAB_OPEN => $query->whereNull('agreed_at'),
            self::TAB_AGREED => $query->whereNotNull('agreed_at'),
        };

        self::applyCounterpart($query, $actor, $filters['counterpart_organization_id'] ?? null, 'carrier_organization_id', 'receiving_organization_id');

        if (self::hasReceptionFilters($filters, includeCounterpart: false)) {
            $query->whereHas('reception', fn (Builder $reception) => self::applyReceptionFilters($reception, $actor, $filters));
        }

        return $query;
    }

    /**
     * @param  Builder<UnloadReceptionGroup>  $query
     * @return Builder<UnloadReceptionGroup>
     */
    public static function orderGroups(Builder $query): Builder
    {
        return $query
            ->orderByDesc(UnloadReception::query()->select('weighed_at')->whereColumn('unload_receptions.id', 'unload_reception_groups.unload_reception_id'))
            ->orderByDesc('unload_reception_groups.id');
    }

    /**
     * @param  Builder<Conciliation>  $query
     * @return Builder<Conciliation>
     */
    public static function orderConciliations(Builder $query, string $tab): Builder
    {
        return $query->orderByDesc($tab === self::TAB_AGREED ? 'agreed_at' : 'updated_at')->orderByDesc('id');
    }

    /**
     * Contracts §1b: opciones de los filtros, solo de los grupos fuera de
     * tolerancia de recepciones cerradas que el actor ve (con o sin
     * conciliación; FR-016). Tenant: la otra parte de cada grupo. Staff: las
     * transportadoras y receptoras.
     *
     * @return array{counterpart_organizations: list<array{id: int, name: string|null}>, receiving_branches: list<array{id: int, name: string|null, organization_id: int|null}>}
     */
    public static function filterOptions(User $actor): array
    {
        $groups = UnloadReceptionGroup::query()->visibleTo($actor)->where('requires_conciliation', true)->select('unload_reception_id');

        $parties = UnloadReception::query()
            ->whereIn('id', $groups)
            ->where('status', UnloadReception::STATUS_CLOSED)
            ->distinct()
            ->get(['tenant_organization_id', 'receiving_organization_id', 'receiving_branch_id']);

        $organizationId = $actor->tenant_organization_id;
        $organizationIds = $actor->isPlatformStaff()
            ? $parties->flatMap(fn (UnloadReception $reception) => [$reception->tenant_organization_id, $reception->receiving_organization_id])
            : $parties->map(fn (UnloadReception $reception) => $reception->tenant_organization_id === $organizationId
                ? $reception->receiving_organization_id
                : $reception->tenant_organization_id);

        return [
            'counterpart_organizations' => Organization::query()
                ->whereIn('id', $organizationIds->filter()->unique()->values())
                ->orderBy('legal_name')->orderBy('id')
                ->get(['id', 'legal_name'])
                ->map(fn (Organization $organization) => ['id' => $organization->id, 'name' => $organization->legal_name])
                ->values()->all(),
            'receiving_branches' => Branch::query()
                ->whereIn('id', $parties->pluck('receiving_branch_id')->filter()->unique()->values())
                ->orderBy('name')->orderBy('id')
                ->get(['id', 'name', 'organization_id'])
                ->map(fn (Branch $branch) => ['id' => $branch->id, 'name' => $branch->name, 'organization_id' => $branch->organization_id])
                ->values()->all(),
        ];
    }

    /** @param  InboxFilters  $filters */
    private static function hasReceptionFilters(array $filters, bool $includeCounterpart = true): bool
    {
        $keys = ['receiving_branch_id', 'weighed_from', 'weighed_to', ...($includeCounterpart ? ['counterpart_organization_id'] : [])];

        return array_any($keys, fn (string $key) => ($filters[$key] ?? null) !== null);
    }

    /**
     * Sede de descargue y rango de fechas de pesaje (`weighed_at`), con los
     * días en la zona horaria de la organización del actor.
     *
     * @param  Builder<UnloadReception>  $reception
     * @param  InboxFilters  $filters
     */
    private static function applyReceptionFilters(Builder $reception, User $actor, array $filters): void
    {
        $timezone = $actor->tenantOrganization?->timezone ?: Organization::DEFAULT_TIMEZONE;

        $reception
            ->when($filters['receiving_branch_id'] ?? null, fn (Builder $query, $branchId) => $query->where('receiving_branch_id', (int) $branchId))
            ->when($filters['weighed_from'] ?? null, fn (Builder $query, string $from) => $query->where('weighed_at', '>=', Carbon::createFromFormat('Y-m-d', $from, $timezone)->startOfDay()->utc()))
            ->when($filters['weighed_to'] ?? null, fn (Builder $query, string $to) => $query->where('weighed_at', '<', Carbon::createFromFormat('Y-m-d', $to, $timezone)->startOfDay()->addDay()->utc()));
    }

    /**
     * La otra parte. Tenant: la receptora si el actor transporta, la
     * transportadora si recibe. Staff: cualquiera de las dos.
     *
     * @param  Builder<covariant \Illuminate\Database\Eloquent\Model>  $query
     */
    private static function applyCounterpart(Builder $query, User $actor, int|string|null $counterpartId, string $carrierColumn, string $receiverColumn): void
    {
        if ($counterpartId === null) {
            return;
        }

        $counterpartId = (int) $counterpartId;

        if ($actor->isPlatformStaff()) {
            $query->where(fn (Builder $parties) => $parties->where($carrierColumn, $counterpartId)->orWhere($receiverColumn, $counterpartId));

            return;
        }

        $organizationId = $actor->tenant_organization_id;
        $query->where(fn (Builder $parties) => $parties
            ->where(fn (Builder $side) => $side->where($carrierColumn, $organizationId)->where($receiverColumn, $counterpartId))
            ->orWhere(fn (Builder $side) => $side->where($receiverColumn, $organizationId)->where($carrierColumn, $counterpartId)));
    }
}
