<?php

use App\Models\Branch;
use App\Models\TransportRoute;
use App\Models\UnloadReception;
use App\Models\UnloadReceptionGroup;
use App\Models\User;
use App\Services\BranchLocationReviewQuery;
use App\Services\CarrierUnloadFollowUpQuery;
use Tests\Support\CollectionRouteScenario;

// Spec 017 (T034, hallazgo #4 de la revisión T033): los alcances reutilizables
// llevan su propia guarda de tenant NULL -- un usuario sin organización no ve
// nada (`1 = 0`), en vez de comparar contra `IS NULL` -- y `own(null)` solo
// devuelve todas las sedes con el indicador explícito de staff.

beforeEach(function () {
    CollectionRouteScenario::seedCatalogs($this);
    $this->carrier = CollectionRouteScenario::organization('GESTOR');
    $this->plant = Branch::factory()->create(['organization_id' => $this->carrier->id]);
    $this->noTenant = User::factory()->create(['tenant_organization_id' => null]);

    // Filas con columnas de organización NULL, que un `= NULL` mal escrito podría alcanzar.
    $route = TransportRoute::factory()->trip('FIN')->create(['organization_id' => $this->carrier->id]);
    $reception = UnloadReception::factory()->create([
        'transport_route_id' => $route->id, 'receiving_branch_id' => $this->plant->id,
        'status' => UnloadReception::STATUS_DECLARED, 'declared_at' => now(), 'requires_conciliation' => true, 'weighed_at' => now(),
    ]);
    UnloadReceptionGroup::factory()->create(['unload_reception_id' => $reception->id, 'gestor_organization_id' => $this->carrier->id, 'pending_unload' => true]);
});

test('spec 017 T034 #4: UnloadReception::visibleToPlant con tenant NULL no devuelve nada', function () {
    expect(UnloadReception::query()->visibleToPlant($this->noTenant)->toRawSql())->toContain('1 = 0')
        ->and(UnloadReception::query()->visibleToPlant($this->noTenant)->count())->toBe(0);
});

test('spec 017 T034 #4: CarrierUnloadFollowUpQuery con tenant NULL no devuelve nada', function () {
    foreach ([
        CarrierUnloadFollowUpQuery::receptions($this->noTenant),
        CarrierUnloadFollowUpQuery::conciliationInWindow($this->noTenant),
        CarrierUnloadFollowUpQuery::pendingUnloadGroups($this->noTenant),
    ] as $query) {
        expect($query->toRawSql())->toContain('1 = 0')
            ->and($query->count())->toBe(0);
    }
});

test('spec 017 T034 #4: BranchLocationReviewQuery::own(null) es vacío salvo con el indicador explícito de staff', function () {
    expect(BranchLocationReviewQuery::own(null)->count())->toBe(0)
        ->and(BranchLocationReviewQuery::own(null, allOrganizations: true)->count())->toBe(Branch::query()->count())
        ->and(BranchLocationReviewQuery::own($this->carrier->id)->pluck('id')->sort()->values()->all())
        ->toBe(Branch::query()->where('organization_id', $this->carrier->id)->pluck('id')->sort()->values()->all());
});
