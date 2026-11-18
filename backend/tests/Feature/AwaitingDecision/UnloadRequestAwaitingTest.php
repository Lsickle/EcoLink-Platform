<?php

use App\Models\Branch;
use App\Models\Organization;
use App\Models\UnloadRequest;
use App\Models\UnloadRequestStatus;
use Tests\Support\CollectionRouteScenario;

// Spec 017 (T018, research R4, spec 009 R2): el scope
// `UnloadRequest::awaitingDecisionBy()` es la regla de
// `pendingDeciderOrganizationId()` en SQL. Test de equivalencia: para cada
// organización, el scope devuelve exactamente las solicitudes cuyo decisor
// pendiente (regla PHP vigente) es esa organización.

beforeEach(function () {
    CollectionRouteScenario::seedCatalogs($this);
    $this->carrier = CollectionRouteScenario::organization('GENERATOR');
    $this->gestor = CollectionRouteScenario::organization('GESTOR');
    $this->subgestor = CollectionRouteScenario::organization('SUBGESTOR');
    $this->plant = Branch::factory()->create(['organization_id' => $this->gestor->id]);
    $this->subgestorPlant = Branch::factory()->create(['organization_id' => $this->subgestor->id]);
});

function uraRequest($test, string $status, ?Organization $target, ?Branch $plant = null): UnloadRequest
{
    return UnloadRequest::factory()->create([
        'tenant_organization_id' => $test->carrier->id,
        'carrier_organization_id' => $test->carrier->id,
        'receiving_branch_id' => ($plant ?? $test->plant)->id,
        'target_organization_id' => $target?->id,
        'unload_request_status_id' => UnloadRequestStatus::query()->where('code', $status)->value('id'),
    ]);
}

/** @param  list<Organization>  $organizations */
function uraAssertEquivalent(array $organizations): void
{
    $all = UnloadRequest::query()->get();

    foreach ($organizations as $organization) {
        $expected = $all->filter(fn (UnloadRequest $request) => $request->fresh()->pendingDeciderOrganizationId() === $organization->id)
            ->pluck('id')->sort()->values()->all();
        $actual = UnloadRequest::query()->awaitingDecisionBy($organization)->pluck('id')->sort()->values()->all();

        expect($actual)->toBe($expected, "organización {$organization->id}");
    }
}

test('spec 017 T018: un paso -- enviada decide la planta (con o sin destinatario igual a la planta)', function () {
    $withTarget = uraRequest($this, 'SUBMITTED', $this->gestor);
    $withoutTarget = uraRequest($this, 'SUBMITTED', null);
    uraRequest($this, 'DRAFT', $this->gestor);
    uraRequest($this, 'APPROVED', $this->gestor);

    expect(UnloadRequest::query()->awaitingDecisionBy($this->gestor)->pluck('id')->sort()->values()->all())
        ->toBe(collect([$withTarget->id, $withoutTarget->id])->sort()->values()->all());
    uraAssertEquivalent([$this->gestor, $this->subgestor, $this->carrier]);
});

test('spec 017 T018 / spec 009: dos pasos -- antes del Subgestor decide el Subgestor (no el Gestor); después, la planta del Gestor', function () {
    $before = uraRequest($this, 'SUBMITTED', $this->subgestor);
    $after = uraRequest($this, 'INTERMEDIARY_APPROVED', $this->subgestor);

    expect(UnloadRequest::query()->awaitingDecisionBy($this->subgestor)->pluck('id')->all())->toBe([$before->id])
        ->and(UnloadRequest::query()->awaitingDecisionBy($this->gestor)->pluck('id')->all())->toBe([$after->id]);
    uraAssertEquivalent([$this->gestor, $this->subgestor, $this->carrier]);
});

test('spec 017 T018: EXTERNAL, rechazada, cancelada y recibida no cuentan; planta del Subgestor decide el Subgestor', function () {
    foreach (['EXTERNAL', 'EXTERNAL_CLOSED', 'REJECTED', 'CANCELLED', 'RECEIVED'] as $status) {
        uraRequest($this, $status, $this->gestor);
    }
    $ownPlant = uraRequest($this, 'SUBMITTED', $this->subgestor, $this->subgestorPlant);

    expect(UnloadRequest::query()->awaitingDecisionBy($this->gestor)->count())->toBe(0)
        ->and(UnloadRequest::query()->awaitingDecisionBy($this->subgestor)->pluck('id')->all())->toBe([$ownPlant->id]);
    uraAssertEquivalent([$this->gestor, $this->subgestor, $this->carrier]);
});
