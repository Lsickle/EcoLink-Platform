<?php

use App\Models\UnloadReception;
use App\Models\UnloadReceptionGroup;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\UnloadReceptionScenario;

// Spec 015 (US2, T015, FR-002, decisión 2, contracts §1 "declare"): la
// tripulación (o Logística) confirma lo que descarga de cada grupo. Por
// defecto el total; una parte con motivo (US4 completa el remanente); nunca
// más de lo cargado. OPEN -> DECLARED.

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    $this->r = UnloadReceptionScenario::make($this);
    $this->m = $this->r->m;
    $this->s = $this->m->s;
});

function urdPost($test, array $groups, ?int $version = null, $actor = null)
{
    $route = $test->m->route->fresh();
    $stop = $test->m->unload;
    $reception = $test->r->receptionFor($stop);

    return $test->actingAs($actor ?? $test->s->driverUser)->postJson("/api/admin/collection-routes/{$route->id}/stops/{$stop->id}/reception/declare", [
        'expected_version' => $version ?? $reception->version,
        'groups' => $groups,
    ]);
}

function urdGroup($test): UnloadReceptionGroup
{
    return $test->r->receptionFor($test->m->unload)->groups()->sole();
}

test('FR-002, decisión 2: declarar el total deja la recepción DECLARED, sin remanente, con autor y hora del servidor', function () {
    $this->r->loadOnlyA(100);
    $this->r->openReception($this->m->unload)->assertOk();
    $group = urdGroup($this);

    $this->freezeSecond();
    $response = urdPost($this, [['id' => $group->id, 'declared_unload_kg' => 100]])->assertOk()
        ->assertJsonPath('reception.status', 'DECLARED')
        ->assertJsonPath('reception.version', 2)
        ->assertJsonPath('reception.groups.0.declared_unload_kg', '100.000')
        ->assertJsonPath('reception.groups.0.remaining_kg', '0.000')
        ->assertJsonPath('reception.groups.0.partial_reason', null)
        ->assertJsonPath('reception.permissions.can_declare', false);

    $reception = $this->r->receptionFor($this->m->unload);
    expect($reception->status)->toBe(UnloadReception::STATUS_DECLARED)
        ->and($reception->declared_by)->toBe($this->s->driverUser->id)
        ->and($reception->declared_at->toJSON())->toBe(now()->toJSON())
        ->and($response->json('reception.declared_at'))->toBe(now()->toJSON());
});

test('FR-002: Logística del transportador también declara (ayudante declare() con el total)', function () {
    $this->r->loadAll();

    $this->r->declare($this->m->unload, [], $this->s->gestorUser)->assertOk()->assertJsonPath('reception.status', 'DECLARED');
});

test('FR-002, US4-3: declarar más de lo cargado -> 422 DECLARED_EXCEEDS_LOADED y sigue OPEN', function () {
    $this->r->loadOnlyA(100);
    $this->r->openReception($this->m->unload)->assertOk();

    urdPost($this, [['id' => urdGroup($this)->id, 'declared_unload_kg' => 100.001]])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'DECLARED_EXCEEDS_LOADED');

    expect($this->r->receptionFor($this->m->unload)->status)->toBe('OPEN');
});

test('FR-002, US4-1: parcial sin motivo -> 422 PARTIAL_REASON_REQUIRED; con motivo se acepta y calcula remaining_kg', function () {
    $this->r->loadOnlyA(100);
    $this->r->openReception($this->m->unload)->assertOk();
    $group = urdGroup($this);

    urdPost($this, [['id' => $group->id, 'declared_unload_kg' => 60]])
        ->assertUnprocessable()->assertJsonPath('code', 'PARTIAL_REASON_REQUIRED');
    urdPost($this, [['id' => $group->id, 'declared_unload_kg' => 60, 'partial_reason' => '   ']])
        ->assertUnprocessable()->assertJsonPath('code', 'PARTIAL_REASON_REQUIRED');

    urdPost($this, [['id' => $group->id, 'declared_unload_kg' => 60, 'partial_reason' => 'Tambor con fuga']])->assertOk()
        ->assertJsonPath('reception.groups.0.declared_unload_kg', '60.000')
        ->assertJsonPath('reception.groups.0.remaining_kg', '40.000')
        ->assertJsonPath('reception.groups.0.partial_reason', 'Tambor con fuga');
});

test('contracts §1: un grupo de otra recepción -> 422 GROUP_NOT_IN_RECEPTION; si falta un grupo -> 422 GROUPS_MISSING', function () {
    $this->r->loadOnlyA(100);
    $this->r->openReception($this->m->unload)->assertOk();
    $foreign = UnloadReceptionGroup::factory()->create();

    urdPost($this, [['id' => urdGroup($this)->id, 'declared_unload_kg' => 100], ['id' => $foreign->id, 'declared_unload_kg' => 1]])
        ->assertUnprocessable()->assertJsonPath('code', 'GROUP_NOT_IN_RECEPTION');

    urdPost($this, [['id' => $foreign->id, 'declared_unload_kg' => 1]])
        ->assertUnprocessable()->assertJsonPath('code', 'GROUP_NOT_IN_RECEPTION');

    urdPost($this, [])->assertUnprocessable()->assertJsonValidationErrors('groups');

    // Un grupo repetido -> 422 (cada grupo una sola vez).
    urdPost($this, [['id' => urdGroup($this)->id, 'declared_unload_kg' => 100], ['id' => urdGroup($this)->id, 'declared_unload_kg' => 100]])
        ->assertUnprocessable()->assertJsonValidationErrors('groups');
});

test('contracts §1: con dos grupos reales, declarar solo uno -> 422 GROUPS_MISSING', function () {
    // Segundo tratamiento del Gestor en P1 para el residuo de B: dos grupos.
    $this->r->loadAll();
    $reception = $this->r->openReception($this->m->unload)->assertOk()->json('reception');

    if (count($reception['groups']) < 2) {
        $second = \App\Models\BranchTreatment::factory()->create(['organization_id' => $this->s->gestor->id, 'branch_id' => $this->s->plant1->id]);
        $approvalIds = \App\Models\WasteServiceRequestItem::query()->where('service_request_id', $this->s->requestB->id)->pluck('waste_treatment_approval_id');
        \App\Models\WasteTreatmentApproval::query()->whereIn('id', $approvalIds)->update(['branch_treatment_id' => $second->id]);
        $reception = $this->r->openReception($this->m->unload)->assertOk()->json('reception');
    }

    expect($reception['groups'])->toHaveCount(2);

    urdPost($this, [['id' => $reception['groups'][0]['id'], 'declared_unload_kg' => (float) $reception['groups'][0]['loaded_weight_kg']]])
        ->assertUnprocessable()->assertJsonPath('code', 'GROUPS_MISSING');
});

test('contracts §1: recepción que ya no está OPEN -> 422 RECEPTION_NOT_OPEN', function () {
    $this->r->loadOnlyA(100);
    $this->r->declare($this->m->unload)->assertOk();
    $group = urdGroup($this);

    urdPost($this, [['id' => $group->id, 'declared_unload_kg' => 100]])
        ->assertUnprocessable()->assertJsonPath('code', 'RECEPTION_NOT_OPEN');
});

test('contracts: 409 si la versión de la recepción no coincide', function () {
    $this->r->loadOnlyA(100);
    $this->r->openReception($this->m->unload)->assertOk();

    urdPost($this, [['id' => urdGroup($this)->id, 'declared_unload_kg' => 100]], 7)
        ->assertStatus(409)
        ->assertJsonPath('current_version', 1);

    expect($this->r->receptionFor($this->m->unload)->status)->toBe('OPEN');
});

test('R7 (014): la planta, otra tripulación y el Generador no declaran (403)', function () {
    $this->r->loadOnlyA(100);
    $this->r->openReception($this->m->unload)->assertOk();
    $body = [['id' => urdGroup($this)->id, 'declared_unload_kg' => 100]];

    urdPost($this, $body, null, $this->s->otherDriverUser)->assertForbidden();
    urdPost($this, $body, null, $this->s->generatorAUser)->assertForbidden();
    urdPost($this, $body, null, $this->s->subgestorUser)->assertForbidden();

    expect($this->r->receptionFor($this->m->unload)->status)->toBe('OPEN');
});

test('sin recepción abierta (nunca se consultó) -> 422 RECEPTION_NOT_OPEN', function () {
    $this->r->loadOnlyA(100);

    urdPost2($this)->assertUnprocessable()->assertJsonPath('code', 'RECEPTION_NOT_OPEN');
});

function urdPost2($test)
{
    $route = $test->m->route->fresh();

    return $test->actingAs($test->s->driverUser)->postJson("/api/admin/collection-routes/{$route->id}/stops/{$test->m->unload->id}/reception/declare", [
        'expected_version' => 1, 'groups' => [['id' => 1, 'declared_unload_kg' => 1]],
    ]);
}

test('hallazgo US1: desde DECLARED, correct-quantities de las recolecciones de ese descargue -> 422 RECEPTION_DECLARED', function () {
    $this->r->loadOnlyA(100);
    $this->r->declare($this->m->unload)->assertOk();
    $route = $this->m->route->fresh();

    $this->actingAs($this->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/stops/{$this->m->pickupA->id}/correct-quantities", [
        'expected_version' => $route->version,
        'reason' => 'Pesaje en báscula',
        'confirm_void' => true,
        'items' => $this->m->items($this->m->pickupA, [90]),
    ])->assertUnprocessable()->assertJsonPath('code', 'RECEPTION_DECLARED');
});

test('con la recepción OPEN, correct-quantities sigue permitido y la siguiente consulta recalcula el grupo', function () {
    $this->r->loadOnlyA(100);
    $this->r->openReception($this->m->unload)->assertOk()->assertJsonPath('reception.groups.0.loaded_weight_kg', '100.000');
    $route = $this->m->route->fresh();

    $this->actingAs($this->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/stops/{$this->m->pickupA->id}/correct-quantities", [
        'expected_version' => $route->version,
        'reason' => 'Pesaje en báscula',
        'confirm_void' => true,
        'items' => $this->m->items($this->m->pickupA, [90]),
    ])->assertOk();
    // RN-193: el manifiesto de reemplazo también se firma antes de descargar.
    $this->m->signBoth($this->m->manifestFor($this->m->pickupA));

    $this->r->openReception($this->m->unload)->assertOk()->assertJsonPath('reception.groups.0.loaded_weight_kg', '90.000');
});
