<?php

use App\Models\Branch;
use App\Models\BranchTreatment;
use App\Models\User;
use App\Models\WasteTreatmentExecution;
use App\Policies\WasteTreatmentExecutionPolicy;
use Illuminate\Support\Facades\Gate;
use Tests\Support\CertificateScenario;

// Spec 025 (T005; research R5; FR-015, FR-017, Clarification 5): solo el
// gestor dueño (organización activa con el rol de negocio que trata
// residuos) ve y gestiona sus tratamientos; para los demás, el 404 idéntico.

beforeEach(function () {
    $this->s = CertificateScenario::make($this);
    $this->execution = WasteTreatmentExecution::factory()->forBranchTreatment($this->s->branchTreatments['A'], $this->s->gestorOperations)->create();
});

function trt25Ability(User $actor, string $ability, WasteTreatmentExecution $execution): int
{
    $response = Gate::forUser($actor)->inspect($ability, $execution);

    return $response->allowed() ? 200 : ($response->status() ?? 403);
}

test('spec 025 FR-017 Clarification 5: OPERACIONES, TECNICO_AMBIENTAL y ADMINISTRADOR del gestor ven y gestionan', function (string $actor) {
    $user = $this->s->{$actor};

    expect(trt25Ability($user, 'view', $this->execution))->toBe(200)
        ->and(trt25Ability($user, 'manage', $this->execution))->toBe(200)
        ->and(WasteTreatmentExecutionPolicy::actsAsGestor($user))->toBeTrue()
        ->and(WasteTreatmentExecutionPolicy::mayCloseBalance($user))->toBeTrue();
})->with(['gestorOperations', 'gestorTechnician', 'gestorAdmin']);

test('spec 025 FR-017: LOGÍSTICA del gestor no tiene el permiso (403, ve que existe por ser su organización)', function () {
    expect(trt25Ability($this->s->gestorLogistics, 'view', $this->execution))->toBe(403)
        ->and(trt25Ability($this->s->gestorLogistics, 'manage', $this->execution))->toBe(403)
        ->and(WasteTreatmentExecutionPolicy::mayCloseBalance($this->s->gestorLogistics))->toBeFalse();
});

test('spec 025 FR-017: otro gestor, el generador y el Subgestor reciben 404', function (string $actor) {
    $user = $this->s->{$actor};

    expect(trt25Ability($user, 'view', $this->execution))->toBe(404)
        ->and(trt25Ability($user, 'manage', $this->execution))->toBe(404);
})->with(['gestor2Admin', 'generatorAdmin', 'subgestorAdmin', 'strangerAdmin']);

// Decisión 1 (2026-11-27): el staff de EcoLink consulta en solo lectura (antes, 404).
test('spec 025 FR-017 decisión 1: el staff ve (200) y no gestiona (403); no opera como gestor', function () {
    expect(trt25Ability($this->s->staff, 'view', $this->execution))->toBe(200)
        ->and(trt25Ability($this->s->staff, 'manage', $this->execution))->toBe(403)
        ->and(WasteTreatmentExecutionPolicy::readsAll($this->s->staff))->toBeTrue()
        ->and(WasteTreatmentExecutionPolicy::actsAsGestor($this->s->staff))->toBeFalse()
        ->and(WasteTreatmentExecutionPolicy::mayCloseBalance($this->s->staff))->toBeFalse();
});

test('spec 025 FR-017: una organización sin el rol de negocio que trata residuos no actúa como gestor', function () {
    // M3 (revisión de seguridad): la base exige sede y habilitación de la misma organización.
    $subgestorPlant = Branch::factory()->create(['organization_id' => $this->s->subgestor->id]);
    $subgestorTreatment = BranchTreatment::factory()->create(['organization_id' => $this->s->subgestor->id, 'branch_id' => $subgestorPlant->id, 'treatment_id' => $this->s->treatmentA->id]);
    $execution = WasteTreatmentExecution::factory()->forBranchTreatment($subgestorTreatment, $this->s->subgestorOperations)->create();

    expect(trt25Ability($this->s->subgestorOperations, 'view', $execution))->toBe(404)
        ->and(WasteTreatmentExecutionPolicy::actsAsGestor($this->s->subgestorOperations))->toBeFalse();
});

test('spec 025 FR-017: con la organización inactiva, 404', function () {
    $this->s->gestor->forceFill(['is_active' => false])->save();

    expect(trt25Ability($this->s->gestorAdmin->fresh(), 'view', $this->execution))->toBe(404);
});
