<?php

use App\Models\GeneratorGestorRelationship;
use App\Models\GeneratorSubgestorRelationship;
use App\Models\Organization;
use App\Models\SubgestorGestorRelationship;
use App\Models\Waste;
use App\Models\WasteTreatmentApproval;
use App\Models\WasteType;
use App\Services\PreapprovedVisibilityService;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PlatformOrganizationSeeder;
use Database\Seeders\RespelStatusSeeder;
use Database\Seeders\RoleSeeder;

// Spec 004, research D2: regla única de visibilidad de preaprobados (FR-001,
// FR-002, FR-004). Se calcula sobre la organización Generadora dueña del
// residuo; la usan la sugerencia pasiva, el catálogo, "usar" y la herencia al
// declarar (FR-003).
beforeEach(function () {
    $this->seed(OrganizationStatusSeeder::class);
    $this->seed(PlatformOrganizationSeeder::class);
    $this->seed(RoleSeeder::class);
    $this->seed(RespelStatusSeeder::class);

    $this->service = app(PreapprovedVisibilityService::class);
    $this->preapprovedType = WasteType::query()->firstOrCreate(
        ['code' => 'PREAPPROVED'],
        ['name' => 'Preaprobado', 'is_system' => true, 'is_active' => true],
    );
});

/**
 * Preaprobado publicado por `$gestor` con una evaluación técnica APPROVED y activa.
 */
function visibilityPreapproved(Organization $gestor, WasteType $type, array $wasteAttributes = [], array $approvalAttributes = []): WasteTreatmentApproval
{
    $waste = Waste::factory()->create(array_merge([
        'organization_id' => $gestor->id,
        'waste_type_id' => $type->id,
    ], $wasteAttributes));

    return WasteTreatmentApproval::factory()->create(array_merge([
        'organization_id' => $gestor->id,
        'waste_id' => $waste->id,
        'technical_status' => 'APPROVED',
        'is_active' => true,
    ], $approvalAttributes));
}

function visibleApprovalIdsFor(Organization $generator): array
{
    return app(PreapprovedVisibilityService::class)
        ->visibleApprovalsQuery($generator->id)
        ->pluck('id')
        ->all();
}

test('FR-001: relación directa Generador–Gestor activa hace visibles sus preaprobados', function () {
    $generator = Organization::factory()->create();
    $gestor = Organization::factory()->create();
    GeneratorGestorRelationship::factory()->create(['generator_organization_id' => $generator->id, 'gestor_organization_id' => $gestor->id]);
    $approval = visibilityPreapproved($gestor, $this->preapprovedType);

    expect($this->service->visibleGestorOrganizationIds($generator->id)->all())->toBe([$gestor->id])
        ->and(visibleApprovalIdsFor($generator))->toBe([$approval->id]);
});

test('FR-001: una relación directa inactiva no da visibilidad', function () {
    $generator = Organization::factory()->create();
    $gestor = Organization::factory()->create();
    GeneratorGestorRelationship::factory()->revoked()->create(['generator_organization_id' => $generator->id, 'gestor_organization_id' => $gestor->id]);
    visibilityPreapproved($gestor, $this->preapprovedType);

    expect($this->service->visibleGestorOrganizationIds($generator->id)->all())->toBe([])
        ->and(visibleApprovalIdsFor($generator))->toBe([]);
});

test('FR-001: sin ninguna relación un preaprobado no es visible', function () {
    $generator = Organization::factory()->create();
    visibilityPreapproved(Organization::factory()->create(), $this->preapprovedType);

    expect(visibleApprovalIdsFor($generator))->toBe([]);
});

test('FR-001: Gestor alcanzado vía Subgestor con ambas relaciones activas es visible', function () {
    $generator = Organization::factory()->create();
    $subgestor = Organization::factory()->create();
    $gestor = Organization::factory()->create();
    GeneratorSubgestorRelationship::factory()->create(['generator_organization_id' => $generator->id, 'subgestor_organization_id' => $subgestor->id]);
    SubgestorGestorRelationship::factory()->create(['subgestor_organization_id' => $subgestor->id, 'gestor_organization_id' => $gestor->id]);
    $approval = visibilityPreapproved($gestor, $this->preapprovedType);

    expect($this->service->visibleGestorOrganizationIds($generator->id)->all())->toBe([$gestor->id])
        ->and(visibleApprovalIdsFor($generator))->toBe([$approval->id]);
});

test('FR-001: vía Subgestor con la relación Subgestor–Gestor inactiva no es visible', function () {
    $generator = Organization::factory()->create();
    $subgestor = Organization::factory()->create();
    $gestor = Organization::factory()->create();
    GeneratorSubgestorRelationship::factory()->create(['generator_organization_id' => $generator->id, 'subgestor_organization_id' => $subgestor->id]);
    SubgestorGestorRelationship::factory()->revoked()->create(['subgestor_organization_id' => $subgestor->id, 'gestor_organization_id' => $gestor->id]);
    visibilityPreapproved($gestor, $this->preapprovedType);

    expect(visibleApprovalIdsFor($generator))->toBe([]);
});

test('FR-001: vía Subgestor con la relación Generador–Subgestor inactiva no es visible', function () {
    $generator = Organization::factory()->create();
    $subgestor = Organization::factory()->create();
    $gestor = Organization::factory()->create();
    GeneratorSubgestorRelationship::factory()->revoked()->create(['generator_organization_id' => $generator->id, 'subgestor_organization_id' => $subgestor->id]);
    SubgestorGestorRelationship::factory()->create(['subgestor_organization_id' => $subgestor->id, 'gestor_organization_id' => $gestor->id]);
    visibilityPreapproved($gestor, $this->preapprovedType);

    expect(visibleApprovalIdsFor($generator))->toBe([]);
});

test('los preaprobados de la propia organización del Generador quedan excluidos', function () {
    $generator = Organization::factory()->create();
    // Relación consigo misma (dato inconsistente): aun así no se ofrece.
    GeneratorGestorRelationship::factory()->create(['generator_organization_id' => $generator->id, 'gestor_organization_id' => $generator->id]);
    visibilityPreapproved($generator, $this->preapprovedType);

    expect($this->service->visibleGestorOrganizationIds($generator->id)->all())->toBe([])
        ->and(visibleApprovalIdsFor($generator))->toBe([]);
});

test('FR-004: un preaprobado inactivo no es visible', function () {
    $generator = Organization::factory()->create();
    $gestor = Organization::factory()->create();
    GeneratorGestorRelationship::factory()->create(['generator_organization_id' => $generator->id, 'gestor_organization_id' => $gestor->id]);
    visibilityPreapproved($gestor, $this->preapprovedType, ['is_active' => false]);

    expect(visibleApprovalIdsFor($generator))->toBe([]);
});

test('FR-004: una evaluación técnica no APPROVED o inactiva no es visible', function () {
    $generator = Organization::factory()->create();
    $gestor = Organization::factory()->create();
    GeneratorGestorRelationship::factory()->create(['generator_organization_id' => $generator->id, 'gestor_organization_id' => $gestor->id]);
    visibilityPreapproved($gestor, $this->preapprovedType, [], ['technical_status' => 'PENDING']);
    visibilityPreapproved($gestor, $this->preapprovedType, [], ['is_active' => false]);

    expect(visibleApprovalIdsFor($generator))->toBe([]);
});

test('un residuo que no es de tipo PREAPPROVED no es visible', function () {
    $generator = Organization::factory()->create();
    $gestor = Organization::factory()->create();
    GeneratorGestorRelationship::factory()->create(['generator_organization_id' => $generator->id, 'gestor_organization_id' => $gestor->id]);
    visibilityPreapproved($gestor, WasteType::factory()->create());

    expect(visibleApprovalIdsFor($generator))->toBe([]);
});

test('una evaluación de un Gestor no visible sobre un preaprobado de un Gestor visible no es visible', function () {
    $generator = Organization::factory()->create();
    $visibleGestor = Organization::factory()->create();
    GeneratorGestorRelationship::factory()->create(['generator_organization_id' => $generator->id, 'gestor_organization_id' => $visibleGestor->id]);
    visibilityPreapproved($visibleGestor, $this->preapprovedType, [], ['organization_id' => Organization::factory()->create()->id]);

    expect(visibleApprovalIdsFor($generator))->toBe([]);
});

test('isApprovalVisible responde por una evaluación concreta', function () {
    $generator = Organization::factory()->create();
    $gestor = Organization::factory()->create();
    GeneratorGestorRelationship::factory()->create(['generator_organization_id' => $generator->id, 'gestor_organization_id' => $gestor->id]);
    $visible = visibilityPreapproved($gestor, $this->preapprovedType);
    $hidden = visibilityPreapproved(Organization::factory()->create(), $this->preapprovedType);

    expect($this->service->isApprovalVisible($generator->id, $visible->id))->toBeTrue()
        ->and($this->service->isApprovalVisible($generator->id, $hidden->id))->toBeFalse();
});

// Hallazgo M2(b), especialista-seguridad (2026-11-04): invariante de datos.
test('M2b/FR-004: no es visible una evaluación cuya organización evaluadora no es la dueña del preaprobado, aunque ambas sean visibles', function () {
    $generator = Organization::factory()->create();
    $gestorA = Organization::factory()->create();
    $gestorB = Organization::factory()->create();
    GeneratorGestorRelationship::factory()->create(['generator_organization_id' => $generator->id, 'gestor_organization_id' => $gestorA->id]);
    GeneratorGestorRelationship::factory()->create(['generator_organization_id' => $generator->id, 'gestor_organization_id' => $gestorB->id]);

    // Preaprobado de B evaluado por A: dato inconsistente.
    $inconsistent = visibilityPreapproved($gestorB, $this->preapprovedType, approvalAttributes: ['organization_id' => $gestorA->id]);
    $consistent = visibilityPreapproved($gestorA, $this->preapprovedType);

    expect(visibleApprovalIdsFor($generator))->toBe([$consistent->id])
        ->and($this->service->isApprovalVisible($generator->id, $inconsistent->id))->toBeFalse();
});
