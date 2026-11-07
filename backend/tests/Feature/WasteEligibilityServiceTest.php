<?php

use App\Models\Branch;
use App\Models\BranchWasteExclusion;
use App\Models\CarteraStatus;
use App\Models\Organization;
use App\Models\OrganizationCarteraStatus;
use App\Models\Waste;
use App\Models\WasteTreatmentApproval;
use App\Services\WasteEligibilityService;
use Database\Seeders\CarteraStatusSeeder;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PlatformOrganizationSeeder;
use Database\Seeders\RespelStatusSeeder;

// Spec 009 (research R6): la regla de "residuos elegibles para un
// destinatario", las exclusiones por sede (spec 005) y la cartera salen de
// `ServiceRequestController` a un servicio compartido con la solicitud de
// descargue. Refactor sin cambio de comportamiento para la solicitud de
// cargue (FR-009, SC-005).

beforeEach(function () {
    $this->seed(OrganizationStatusSeeder::class);
    $this->seed(PlatformOrganizationSeeder::class);
    $this->seed(RespelStatusSeeder::class);
    $this->seed(CarteraStatusSeeder::class);

    $this->service = new WasteEligibilityService;
    $this->generator = Organization::factory()->create();
    $this->gestor = Organization::factory()->create();
    $this->subgestor = Organization::factory()->create();
});

function wesApproval(Organization $generator, Organization $gestor, array $approvalAttributes = [], array $wasteAttributes = []): WasteTreatmentApproval
{
    $waste = Waste::factory()->create([
        'status' => Waste::STATUS_APPROVED,
        'organization_id' => $generator->id,
        ...$wasteAttributes,
    ]);

    $approval = WasteTreatmentApproval::factory()->viable()->create([
        'organization_id' => $gestor->id,
        'waste_id' => $waste->id,
        ...$approvalAttributes,
    ]);

    if (($approvalAttributes['forwarded_by_organization_id'] ?? $approvalAttributes['delegated_by_organization_id'] ?? null) !== null) {
        $approval->forceFill(['intermediary_technical_status' => 'APPROVED'])->save();
    }

    return $approval->fresh();
}

test('spec 009 R6: eligibleApprovals devuelve las evaluaciones técnicamente completas atribuibles al Gestor directo', function () {
    $approval = wesApproval($this->generator, $this->gestor);

    $result = $this->service->eligibleApprovals($this->generator->id, $this->gestor->id);

    expect($result->pluck('id')->all())->toBe([$approval->id]);
});

test('spec 009 R6: eligibleApprovals excluye residuos de otra organización', function () {
    wesApproval(Organization::factory()->create(), $this->gestor);

    expect($this->service->eligibleApprovals($this->generator->id, $this->gestor->id))->toBeEmpty();
});

test('spec 009 R6: eligibleApprovals excluye residuos que no están en APR', function () {
    wesApproval($this->generator, $this->gestor, wasteAttributes: ['status' => Waste::STATUS_IN_REVIEW]);

    expect($this->service->eligibleApprovals($this->generator->id, $this->gestor->id))->toBeEmpty();
});

test('spec 009 R6: eligibleApprovals excluye evaluaciones inactivas o sin técnica aprobada', function () {
    wesApproval($this->generator, $this->gestor, ['is_active' => false]);
    wesApproval($this->generator, $this->gestor, ['technical_status' => 'PENDING']);

    expect($this->service->eligibleApprovals($this->generator->id, $this->gestor->id))->toBeEmpty();
});

test('spec 009 R6 (spec 008): una cadena sin la técnica del Subgestor no es elegible', function () {
    $approval = wesApproval($this->generator, $this->gestor, ['forwarded_by_organization_id' => $this->subgestor->id]);
    $approval->forceFill(['intermediary_technical_status' => 'PENDING'])->save();

    expect($this->service->eligibleApprovals($this->generator->id, $this->subgestor->id))->toBeEmpty();
});

test('spec 009 R6: una evaluación en cadena se atribuye al Subgestor, no al Gestor que evaluó', function () {
    $approval = wesApproval($this->generator, $this->gestor, ['forwarded_by_organization_id' => $this->subgestor->id]);

    expect($this->service->eligibleApprovals($this->generator->id, $this->subgestor->id)->pluck('id')->all())->toBe([$approval->id])
        ->and($this->service->eligibleApprovals($this->generator->id, $this->gestor->id))->toBeEmpty();
});

test('spec 009 R6 (spec 005): con sede, omite los residuos excluidos de ella', function () {
    $branch = Branch::factory()->create(['organization_id' => $this->generator->id]);
    $kept = wesApproval($this->generator, $this->gestor);
    $excluded = wesApproval($this->generator, $this->gestor);

    BranchWasteExclusion::factory()->create([
        'organization_id' => $this->generator->id,
        'branch_id' => $branch->id,
        'waste_id' => $excluded->waste_id,
    ]);

    expect($this->service->eligibleApprovals($this->generator->id, $this->gestor->id, $branch->id)->pluck('id')->all())
        ->toBe([$kept->id]);
});

test('spec 009 FR-010: con evaluatorGestorId solo quedan las evaluaciones de ese Gestor en cadena con el Subgestor', function () {
    $otherGestor = Organization::factory()->create();

    $forwarded = wesApproval($this->generator, $this->gestor, ['forwarded_by_organization_id' => $this->subgestor->id]);
    $delegated = wesApproval($this->generator, $this->gestor, ['delegated_by_organization_id' => $this->subgestor->id]);
    wesApproval($this->generator, $otherGestor, ['forwarded_by_organization_id' => $this->subgestor->id]);

    $result = $this->service->eligibleApprovals($this->generator->id, $this->subgestor->id, null, $this->gestor->id);

    expect($result->pluck('id')->sort()->values()->all())->toBe(collect([$forwarded->id, $delegated->id])->sort()->values()->all());
});

test('spec 009 FR-010: con evaluatorGestorId no entra una evaluación directa del mismo Gestor', function () {
    wesApproval($this->generator, $this->gestor);

    expect($this->service->eligibleApprovals($this->generator->id, $this->subgestor->id, null, $this->gestor->id))->toBeEmpty();
});

test('spec 009 R6: branchExclusionErrors da el mismo mensaje que la solicitud de cargue', function () {
    $branch = Branch::factory()->create(['organization_id' => $this->generator->id, 'name' => 'Planta Norte']);
    $kept = Waste::factory()->create(['organization_id' => $this->generator->id, 'name' => 'Aceite']);
    $excluded = Waste::factory()->create(['organization_id' => $this->generator->id, 'name' => 'Baterías']);

    BranchWasteExclusion::factory()->create([
        'organization_id' => $this->generator->id,
        'branch_id' => $branch->id,
        'waste_id' => $excluded->id,
    ]);

    expect($this->service->branchExclusionErrors($branch->id, [0 => $kept, 1 => $excluded]))
        ->toBe(['items.1.waste_id' => ['El residuo «Baterías» está excluido de la sede «Planta Norte».']]);
});

test('spec 009 R6: branchExclusionErrors sin residuos devuelve vacío', function () {
    $branch = Branch::factory()->create(['organization_id' => $this->generator->id]);

    expect($this->service->branchExclusionErrors($branch->id, []))->toBe([]);
});

dataset('estados de cartera', [
    'EN_COBRO bloquea' => ['EN_COBRO', true, true],
    'AL_DIA no bloquea' => ['AL_DIA', true, false],
    'EN_COBRO inactivo no bloquea' => ['EN_COBRO', false, false],
]);

test('spec 009 R7: carteraBlocks según el estado vigente del par', function (string $code, bool $isActive, bool $expected) {
    OrganizationCarteraStatus::query()->create([
        'generator_organization_id' => $this->generator->id,
        'gestor_organization_id' => $this->gestor->id,
        'cartera_status_id' => CarteraStatus::query()->where('code', $code)->value('id'),
        'is_active' => $isActive,
    ]);

    expect($this->service->carteraBlocks($this->generator->id, $this->gestor->id))->toBe($expected);
})->with('estados de cartera');

test('spec 009 R7: carteraBlocks sin fila no bloquea, y no mezcla pares', function () {
    OrganizationCarteraStatus::query()->create([
        'generator_organization_id' => $this->generator->id,
        'gestor_organization_id' => $this->gestor->id,
        'cartera_status_id' => CarteraStatus::query()->where('code', 'EN_COBRO')->value('id'),
        'is_active' => true,
    ]);

    expect($this->service->carteraBlocks($this->generator->id, $this->subgestor->id))->toBeFalse();
});
