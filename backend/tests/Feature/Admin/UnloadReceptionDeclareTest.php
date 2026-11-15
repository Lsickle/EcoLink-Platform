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

test('revisión spec 015 (hallazgo 2): declarar exige el recorrido En ruta -> 422 ROUTE_NOT_EXECUTING y sigue OPEN', function () {
    $this->r->loadOnlyA(100);
    $this->r->openReception($this->m->unload)->assertOk();
    $group = urdGroup($this);
    $this->m->route->forceFill(['transport_status_id' => App\Models\TransportStatus::query()->where('code', 'FIN')->value('id')])->save();

    // Logística (la tripulación deja de ver un recorrido FIN sin hora de fin).
    urdPost($this, [['id' => $group->id, 'declared_unload_kg' => 100]], null, $this->s->gestorUser)
        ->assertUnprocessable()
        ->assertJsonPath('code', 'ROUTE_NOT_EXECUTING')
        ->assertJsonValidationErrors('status');

    expect($this->r->receptionFor($this->m->unload)->status)->toBe('OPEN');
});

test('revisión spec 015 (hallazgo 2): declarar exige la parada pendiente -> 422 STOP_NOT_PENDING', function () {
    $this->r->loadOnlyA(100);
    $this->r->openReception($this->m->unload)->assertOk();
    $group = urdGroup($this);
    $this->m->unload->forceFill(['execution_status' => App\Models\TransportRouteStop::STATUS_SKIPPED])->save();

    urdPost($this, [['id' => $group->id, 'declared_unload_kg' => 100]])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'STOP_NOT_PENDING')
        ->assertJsonValidationErrors('stop');

    expect($this->r->receptionFor($this->m->unload)->status)->toBe('OPEN');
});

/** Recoge A (120 kg) y B (300 kg + un residuo sin peso), firma, sale y llega al descargue. */
function urdLoadWithMissingWeight($test): void
{
    foreach ([[$test->m->pickupA, [120]], [$test->m->pickupB, [300, null]]] as [$stop, $weights]) {
        $test->m->collect($stop);
        $items = App\Models\TransportScheduleItem::query()->where('transport_schedule_id', $stop->transport_schedule_id)->where('is_active', true)->orderBy('id')->get();
        foreach ($items as $index => $item) {
            $item->forceFill(['actual_weight_kg' => $weights[$index]])->save();
        }
        $test->m->signBoth($test->m->manifestFor($stop));
        Tests\Support\ManifestLoadScenario::departAll($test, $test->s->gestorUser, $stop);
    }

    Tests\Support\ManifestLoadScenario::ensureArrived($test, $test->m->unload, $test->s->driverUser);
}

test('revisión spec 015 (hallazgo 3): con residuos sin peso en el grupo (missing_weight_count > 0) se puede declarar más de lo cargado con peso', function () {
    urdLoadWithMissingWeight($this);
    $this->r->openReception($this->m->unload)->assertOk();
    $group = urdGroup($this);
    expect($group->missing_weight_count)->toBe(1)
        ->and((string) $group->loaded_weight_kg)->toBe('420.000');

    urdPost($this, [['id' => $group->id, 'declared_unload_kg' => 450]])->assertOk()
        ->assertJsonPath('reception.status', 'DECLARED')
        ->assertJsonPath('reception.groups.0.declared_unload_kg', '450.000')
        ->assertJsonPath('reception.groups.0.remaining_kg', '0.000')
        ->assertJsonPath('reception.groups.0.partial_reason', null);

    // Los ítems con peso bajan completos (ninguno pasa de lo suyo); el sin peso queda en NULL.
    $items = urdGroup($this)->items()->orderBy('id')->get();
    foreach ($items as $item) {
        expect($item->unloaded_weight_kg === null ? null : (string) $item->unloaded_weight_kg)
            ->toBe($item->loaded_weight_kg === null ? null : (string) $item->loaded_weight_kg);
    }
});

test('revisión spec 015 (hallazgo 3): con missing_weight_count > 0, declarar menos de lo cargado sigue exigiendo motivo', function () {
    urdLoadWithMissingWeight($this);
    $this->r->openReception($this->m->unload)->assertOk();

    urdPost($this, [['id' => urdGroup($this)->id, 'declared_unload_kg' => 400]])
        ->assertUnprocessable()->assertJsonPath('code', 'PARTIAL_REASON_REQUIRED');
});
