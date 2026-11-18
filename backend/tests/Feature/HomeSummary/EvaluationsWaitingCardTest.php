<?php

use App\Models\Organization;
use App\Models\User;
use App\Models\Waste;
use App\Models\WasteTreatmentApproval;
use Database\Seeders\SidebarModuleSeeder;

// Spec 017 (T027, US4, FR-006, SC-002, edge case "dos perspectivas"):
// "Evaluaciones en espera" del Generador = evaluaciones de sus residuos, vistas
// como dueño, con el estado técnico que él ve pendiente
// (`ownerTechnicalStatusCode('PENDING')`). Lleva al listado filtrado con
// `technical_status=PENDING&perspective=owner`.

beforeEach(function () {
    scrSeedCatalogs();
    $this->seed(SidebarModuleSeeder::class);
    $this->generator = scrOrganization('GENERATOR');
    $this->generator->enableAllSidebarModulesByDefault();
    $this->gestor = scrOrganization('GESTOR');
    $this->subgestor = scrOrganization('SUBGESTOR');
    $this->generatorUser = scrUser($this->generator->id);
});

function ewcApproval(Organization $owner, Organization $gestor, string $technical, ?Organization $forwardedBy = null, ?string $intermediary = null): WasteTreatmentApproval
{
    $approval = WasteTreatmentApproval::factory()->create([
        'organization_id' => $gestor->id,
        'waste_id' => Waste::factory()->create(['organization_id' => $owner->id, 'status' => Waste::STATUS_IN_REVIEW])->id,
        'technical_status' => $technical,
        'forwarded_by_organization_id' => $forwardedBy?->id,
    ]);

    if ($intermediary !== null) {
        $approval->forceFill(['intermediary_technical_status' => $intermediary])->save();
    }

    return $approval;
}

/** @return array<string, mixed>|null */
function ewcCard($test, User $user): ?array
{
    return collect($test->actingAs($user)->getJson('/api/admin/home-summary?refresh=1')->assertOk()->json('cards'))->firstWhere('key', 'evaluations_waiting');
}

function ewcListingTotal($test, User $user): int
{
    return $test->actingAs($user)->getJson('/api/admin/treatment-approvals?technical_status=PENDING&perspective=owner')->assertOk()->json('total');
}

test('spec 017 T027 / SC-002: cuenta las evaluaciones propias con la técnica pendiente que ve el dueño, igual que el listado filtrado', function () {
    ewcApproval($this->generator, $this->gestor, 'PENDING');
    // En la cadena, pendiente hasta que respondan los dos.
    ewcApproval($this->generator, $this->gestor, 'APPROVED', $this->subgestor, 'PENDING');
    ewcApproval($this->generator, $this->gestor, 'APPROVED');
    ewcApproval($this->generator, $this->gestor, 'REJECTED');
    ewcApproval($this->generator, $this->gestor, 'APPROVED', $this->subgestor, 'APPROVED');
    // De otro Generador: no cuenta.
    ewcApproval(scrOrganization('GENERATOR'), $this->gestor, 'PENDING');

    expect(ewcCard($this, $this->generatorUser))->toBe([
        'key' => 'evaluations_waiting',
        'module' => 'RESIDUOS',
        'label' => 'Evaluaciones en espera',
        'status' => 'ok',
        'count' => 2,
        'breakdown' => [],
        'href' => '/admin/treatment-approvals?technical_status=PENDING&perspective=owner',
    ])->and(ewcListingTotal($this, $this->generatorUser))->toBe(2);
});

test('spec 017 T027 edge case: con doble perspectiva (Generador y Gestor) solo cuenta lo propio como dueño; perspective=owner deja fuera las que evalúa', function () {
    $dual = $this->gestor;
    \App\Models\OrganizationBusinessRole::query()->create([
        'organization_id' => $dual->id,
        'business_role_id' => \App\Models\BusinessRole::query()->where('code', 'GENERATOR')->value('id'),
        'assigned_at' => now(), 'is_active' => true,
    ]);
    $dual->enableAllSidebarModulesByDefault();
    $dualUser = scrUser($dual->id);
    ewcApproval($dual, scrOrganization('GESTOR'), 'PENDING');
    // La que evalúa como Gestor (residuo de otro): no es "en espera" para él.
    ewcApproval($this->generator, $dual, 'PENDING');

    expect(ewcCard($this, $dualUser)['count'])->toBe(1)
        ->and(ewcListingTotal($this, $dualUser))->toBe(1)
        ->and($this->actingAs($dualUser)->getJson('/api/admin/treatment-approvals?technical_status=PENDING')->assertOk()->json('total'))->toBe(2);
});

test('spec 017 T027: perspective solo acepta owner; un Gestor puro y el staff no reciben la tarjeta', function () {
    $this->actingAs($this->generatorUser)->getJson('/api/admin/treatment-approvals?perspective=gestor')->assertUnprocessable()->assertJsonValidationErrors('perspective');

    $this->gestor->enableAllSidebarModulesByDefault();
    $staff = actorWithSeededRoles(['ADMINISTRADOR'], Organization::query()->where('is_platform_tenant', true)->value('id'));

    expect(ewcCard($this, scrUser($this->gestor->id)))->toBeNull()
        ->and(ewcCard($this, $staff))->toBeNull();
});
