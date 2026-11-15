<?php

use App\Models\BusinessRole;
use App\Models\Organization;
use App\Models\OrganizationBusinessRole;
use App\Models\UnloadReceptionGroup;
use App\Services\UnloadTolerance;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CollectionRouteScenario;
use Tests\Support\UnloadReceptionScenario;

// Spec 015 (US5, T013, T014, FR-009, FR-012, research R5, contracts §3):
// tolerancia de descargue por gestor, en la fila del rol que trata residuos.

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    $this->r = UnloadReceptionScenario::make($this);
    $this->s = $this->r->m->s;
    $this->gestorRole = BusinessRole::query()->where('code', 'GESTOR')->firstOrFail();
});

function utUri(Organization $organization, BusinessRole $role): string
{
    return "/api/admin/organizations/{$organization->id}/business-roles/{$role->id}/unload-tolerance";
}

function utStored(Organization $organization, BusinessRole $role): ?string
{
    return OrganizationBusinessRole::query()->where('organization_id', $organization->id)->where('business_role_id', $role->id)->sole()->unload_tolerance_percent;
}

test('FR-009: el ADMINISTRADOR de un gestor que opera en EcoLink fija su tolerancia; NULL la quita', function () {
    $admin = actorWithSeededRoles(['ADMINISTRADOR'], $this->s->gestor->id);

    $this->actingAs($admin)->putJson(utUri($this->s->gestor, $this->gestorRole), ['unload_tolerance_percent' => 2.5])
        ->assertOk()
        ->assertJsonPath('unload_tolerance_percent', '2.50');

    expect(utStored($this->s->gestor, $this->gestorRole))->toBe('2.50');

    $this->actingAs($admin)->putJson(utUri($this->s->gestor, $this->gestorRole), ['unload_tolerance_percent' => null])
        ->assertOk()
        ->assertJsonPath('unload_tolerance_percent', null);

    expect(utStored($this->s->gestor, $this->gestorRole))->toBeNull();
});

test('FR-009: el staff de EcoLink fija la de un gestor de referencia; el ADMINISTRADOR de ese gestor no', function () {
    ['organization' => $reference] = $this->r->referenceGestor();
    $referenceAdmin = actorWithSeededRoles(['ADMINISTRADOR'], $reference->id);

    $this->actingAs($referenceAdmin)->putJson(utUri($reference, $this->gestorRole), ['unload_tolerance_percent' => 3])->assertForbidden();
    expect(utStored($reference, $this->gestorRole))->toBeNull();

    $this->actingAs($this->s->staffUser())->putJson(utUri($reference, $this->gestorRole), ['unload_tolerance_percent' => 3])
        ->assertOk()
        ->assertJsonPath('unload_tolerance_percent', '3.00');
    expect(utStored($reference, $this->gestorRole))->toBe('3.00');

    $this->actingAs($this->s->staffUser())->putJson(utUri($this->s->gestor, $this->gestorRole), ['unload_tolerance_percent' => 1])->assertOk();
});

test('FR-009: otra organización, o un rol sin organizations.update_unload_tolerance de la misma, reciben 403', function () {
    $otherAdmin = actorWithSeededRoles(['ADMINISTRADOR'], CollectionRouteScenario::organization('GESTOR')->id);

    $this->actingAs($otherAdmin)->putJson(utUri($this->s->gestor, $this->gestorRole), ['unload_tolerance_percent' => 2])->assertForbidden();
    $this->actingAs($this->s->gestorUser)->putJson(utUri($this->s->gestor, $this->gestorRole), ['unload_tolerance_percent' => 2])->assertForbidden();
    $this->actingAs($this->r->plantUser())->putJson(utUri($this->s->gestor, $this->gestorRole), ['unload_tolerance_percent' => 2])->assertForbidden();

    expect(utStored($this->s->gestor, $this->gestorRole))->toBeNull();
});

test('US5-4: valores fuera de 0-100 o no numéricos -> 422', function (mixed $value) {
    $this->actingAs($this->s->staffUser())->putJson(utUri($this->s->gestor, $this->gestorRole), ['unload_tolerance_percent' => $value])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('unload_tolerance_percent');
})->with([-0.01, 100.01, 'abc']);

test('T038a M1: el 422 nombra el atributo en español ("porcentaje de tolerancia")', function () {
    $message = $this->actingAs($this->s->staffUser())->putJson(utUri($this->s->gestor, $this->gestorRole), ['unload_tolerance_percent' => 100.01])
        ->assertUnprocessable()
        ->json('errors.unload_tolerance_percent.0');

    expect($message)->toContain('porcentaje de tolerancia')->not->toContain('unload tolerance percent');
});

test('los extremos 0 y 100 se aceptan', function () {
    $this->actingAs($this->s->staffUser())->putJson(utUri($this->s->gestor, $this->gestorRole), ['unload_tolerance_percent' => 0])->assertOk();
    expect(utStored($this->s->gestor, $this->gestorRole))->toBe('0.00');

    $this->actingAs($this->s->staffUser())->putJson(utUri($this->s->gestor, $this->gestorRole), ['unload_tolerance_percent' => 100])->assertOk();
    expect(utStored($this->s->gestor, $this->gestorRole))->toBe('100.00');
});

test('solo el rol que trata residuos o el del Subgestor: otro rol -> 422; un rol que la organización no tiene -> 422', function () {
    $generatorRole = BusinessRole::query()->where('code', 'GENERATOR')->firstOrFail();

    $this->actingAs($this->s->staffUser())->putJson(utUri($this->s->generatorA, $generatorRole), ['unload_tolerance_percent' => 2])
        ->assertUnprocessable()->assertJsonValidationErrors('business_role_id');
    $this->actingAs($this->s->staffUser())->putJson(utUri($this->s->generatorA, $this->gestorRole), ['unload_tolerance_percent' => 2])
        ->assertUnprocessable()->assertJsonValidationErrors('business_role_id');
});

test('T014a (aclaración 10): el ADMINISTRADOR del Subgestor y el staff fijan la tolerancia del rol Subgestor; otros no', function () {
    $subgestorRole = BusinessRole::query()->where('code', 'SUBGESTOR')->firstOrFail();
    $subgestorAdmin = actorWithSeededRoles(['ADMINISTRADOR'], $this->s->subgestor->id);

    $this->actingAs($subgestorAdmin)->putJson(utUri($this->s->subgestor, $subgestorRole), ['unload_tolerance_percent' => 1.5])
        ->assertOk()
        ->assertJsonPath('unload_tolerance_percent', '1.50');
    expect(utStored($this->s->subgestor, $subgestorRole))->toBe('1.50');

    $this->actingAs($this->s->staffUser())->putJson(utUri($this->s->subgestor, $subgestorRole), ['unload_tolerance_percent' => 2])->assertOk();
    expect(utStored($this->s->subgestor, $subgestorRole))->toBe('2.00');

    // LOGÍSTICA del Subgestor (sin organizations.update_unload_tolerance) y el ADMINISTRADOR del Gestor: 403.
    $this->actingAs($this->s->subgestorUser)->putJson(utUri($this->s->subgestor, $subgestorRole), ['unload_tolerance_percent' => 3])->assertForbidden();
    $this->actingAs(actorWithSeededRoles(['ADMINISTRADOR'], $this->s->gestor->id))->putJson(utUri($this->s->subgestor, $subgestorRole), ['unload_tolerance_percent' => 3])->assertForbidden();
    $this->actingAs($this->s->staffUser())->putJson(utUri($this->s->subgestor, $subgestorRole), ['unload_tolerance_percent' => 100.5])
        ->assertUnprocessable()->assertJsonValidationErrors('unload_tolerance_percent');

    expect(utStored($this->s->subgestor, $subgestorRole))->toBe('2.00');

    $this->actingAs($this->s->staffUser())->getJson("/api/admin/organizations/{$this->s->subgestor->id}")
        ->assertOk()
        ->assertJsonPath('organization.subgestor_unload_tolerance_percent', '2.00');
});

test('el detalle de la organización expone la tolerancia del rol que trata residuos', function () {
    $this->r->setTolerance($this->s->gestor, '2.00');

    $this->actingAs($this->s->staffUser())->getJson("/api/admin/organizations/{$this->s->gestor->id}")
        ->assertOk()
        ->assertJsonPath('organization.gestor_unload_tolerance_percent', '2.00');

    $this->actingAs($this->s->staffUser())->getJson("/api/admin/organizations/{$this->s->generatorA->id}")
        ->assertOk()
        ->assertJsonPath('organization.gestor_unload_tolerance_percent', null);
});

test('R5: la tolerancia aplicable es la del gestor del grupo; NULL vale 0', function () {
    $group = UnloadReceptionGroup::factory()->make(['gestor_organization_id' => $this->s->gestor->id]);

    expect(UnloadTolerance::forGroup($group, $this->s->gestor->id))
        ->toBe(['tolerance_percent' => '0.00', 'tolerance_source_organization_id' => $this->s->gestor->id]);

    $this->r->setTolerance($this->s->gestor, '2.50');

    expect(UnloadTolerance::forGroup($group, $this->s->gestor->id))
        ->toBe(['tolerance_percent' => '2.50', 'tolerance_source_organization_id' => $this->s->gestor->id]);
});

test('R5: si la receptora es otra organización, se toma la de la receptora', function () {
    $this->r->setTolerance($this->s->gestor, '2.50');
    ['organization' => $reference] = $this->r->referenceGestor('4.00');
    $group = UnloadReceptionGroup::factory()->make(['gestor_organization_id' => $this->s->gestor->id]);

    expect(UnloadTolerance::forGroup($group, $reference->id))
        ->toBe(['tolerance_percent' => '4.00', 'tolerance_source_organization_id' => $reference->id])
        // El Subgestor sin tolerancia configurada: 0.
        ->and(UnloadTolerance::forGroup($group, $this->s->subgestor->id))
        ->toBe(['tolerance_percent' => '0.00', 'tolerance_source_organization_id' => $this->s->subgestor->id]);
});

test('T014a (aclaración 10): si la receptora es el Subgestor, se aplica la tolerancia de su rol Subgestor', function () {
    $this->r->setTolerance($this->s->gestor, '2.50');
    OrganizationBusinessRole::query()->where('organization_id', $this->s->subgestor->id)
        ->whereIn('business_role_id', BusinessRole::query()->where('code', 'SUBGESTOR')->select('id'))
        ->sole()->forceFill(['unload_tolerance_percent' => '1.25'])->save();
    $group = UnloadReceptionGroup::factory()->make(['gestor_organization_id' => $this->s->gestor->id]);

    expect(UnloadTolerance::forGroup($group, $this->s->subgestor->id))
        ->toBe(['tolerance_percent' => '1.25', 'tolerance_source_organization_id' => $this->s->subgestor->id])
        ->and(UnloadTolerance::configuredFor($this->s->subgestor->id))->toBe('1.25');
});

test('R5: exceeds() compara el valor absoluto y la igualdad queda dentro', function () {
    expect(UnloadTolerance::exceeds('2.00', '2.00'))->toBeFalse()
        ->and(UnloadTolerance::exceeds('-2.00', '2.00'))->toBeFalse()
        ->and(UnloadTolerance::exceeds('2.01', '2.00'))->toBeTrue()
        ->and(UnloadTolerance::exceeds('-3.00', '2.00'))->toBeTrue()
        ->and(UnloadTolerance::exceeds('0.01', '0.00'))->toBeTrue();
});

test('T029 (T9), regresión: el ADMINISTRADOR con el permiso de tolerancia no edita la organización (PUT /organizations/{id} sigue siendo solo del staff)', function () {
    $admin = actorWithSeededRoles(['ADMINISTRADOR'], $this->s->gestor->id);
    expect($admin->hasPermission('organizations.update_unload_tolerance'))->toBeTrue();

    $this->actingAs($admin)->putJson("/api/admin/organizations/{$this->s->gestor->id}", ['legal_name' => 'Otro nombre'])->assertForbidden();
    expect($this->s->gestor->fresh()->legal_name)->not->toBe('Otro nombre');
});

// Spec 015 (US5, contracts §3): tolerancia propia de la organización del usuario.

test('US5 (tolerancia propia): el ADMINISTRADOR de un gestor operativo ve sus roles con tolerancia y puede editarlos', function () {
    $this->r->setTolerance($this->s->gestor, '2.50');
    $admin = actorWithSeededRoles(['ADMINISTRADOR'], $this->s->gestor->id);

    $this->actingAs($admin)->getJson('/api/admin/my-organization/unload-tolerances')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.business_role_id', $this->gestorRole->id)
        ->assertJsonPath('data.0.code', 'GESTOR')
        ->assertJsonPath('data.0.name', $this->gestorRole->name)
        ->assertJsonPath('data.0.unload_tolerance_percent', '2.50')
        ->assertJsonPath('data.0.can_edit', true);
});

test('US5 (tolerancia propia, T014a): el ADMINISTRADOR del Subgestor ve el rol SUBGESTOR editable; no ve roles sin tolerancia', function () {
    $subgestorRole = BusinessRole::query()->where('code', 'SUBGESTOR')->firstOrFail();
    $admin = actorWithSeededRoles(['ADMINISTRADOR'], $this->s->subgestor->id);

    $this->actingAs($admin)->getJson('/api/admin/my-organization/unload-tolerances')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.business_role_id', $subgestorRole->id)
        ->assertJsonPath('data.0.unload_tolerance_percent', null)
        ->assertJsonPath('data.0.can_edit', true);

    $this->actingAs(actorWithSeededRoles(['ADMINISTRADOR'], $this->s->generatorA->id))->getJson('/api/admin/my-organization/unload-tolerances')
        ->assertOk()
        ->assertJsonCount(0, 'data');
});

test('US5 (tolerancia propia): un gestor de referencia ve su tolerancia sin poder editarla (solo el staff)', function () {
    ['organization' => $reference] = $this->r->referenceGestor('3.00');

    $this->actingAs(actorWithSeededRoles(['ADMINISTRADOR'], $reference->id))->getJson('/api/admin/my-organization/unload-tolerances')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.unload_tolerance_percent', '3.00')
        ->assertJsonPath('data.0.can_edit', false);
});

test('US5 (tolerancia propia): sin organizations.update_unload_tolerance o siendo staff -> 403; un rol inactivo no aparece', function () {
    $this->actingAs($this->s->gestorUser)->getJson('/api/admin/my-organization/unload-tolerances')->assertForbidden();
    $this->actingAs($this->r->plantUser())->getJson('/api/admin/my-organization/unload-tolerances')->assertForbidden();
    $this->actingAs($this->s->staffUser())->getJson('/api/admin/my-organization/unload-tolerances')->assertForbidden();

    OrganizationBusinessRole::query()->where('organization_id', $this->s->gestor->id)->where('business_role_id', $this->gestorRole->id)->update(['is_active' => false]);

    $this->actingAs(actorWithSeededRoles(['ADMINISTRADOR'], $this->s->gestor->id))->getJson('/api/admin/my-organization/unload-tolerances')
        ->assertOk()
        ->assertJsonCount(0, 'data');
});

test('revisión spec 015 (hallazgo 8): configuredFor() hace una sola consulta si la organización trata residuos, y forGroup() memoiza por organización', function () {
    $this->r->setTolerance($this->s->gestor, '2.50');
    $group = UnloadReceptionGroup::factory()->make(['gestor_organization_id' => $this->s->gestor->id]);

    Illuminate\Support\Facades\DB::flushQueryLog();
    Illuminate\Support\Facades\DB::enableQueryLog();
    expect(UnloadTolerance::configuredFor($this->s->gestor->id))->toBe('2.50');
    expect(Illuminate\Support\Facades\DB::getQueryLog())->toHaveCount(1);

    Illuminate\Support\Facades\DB::flushQueryLog();
    $memo = [];
    foreach (range(1, 3) as $ignored) {
        expect(UnloadTolerance::forGroup($group, $this->s->gestor->id, $memo)['tolerance_percent'])->toBe('2.50');
    }
    expect(Illuminate\Support\Facades\DB::getQueryLog())->toHaveCount(1);
    Illuminate\Support\Facades\DB::disableQueryLog();
});
