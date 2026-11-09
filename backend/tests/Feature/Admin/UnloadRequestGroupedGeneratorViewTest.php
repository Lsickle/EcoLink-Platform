<?php

use App\Models\PlantReceptionSchedule;
use App\Models\UnloadRequest;
use App\Models\UnloadRequestStatus;
use Illuminate\Support\Facades\Notification;
use Tests\Support\CollectionRouteScenario;

// Spec 012 (FR-018a, D4, D9, SC-004, research R16, T058): cada Generador
// incluido en una Solicitud de Descargue agrupada ve SOLO lo suyo.
// Aislamiento entre organizaciones: revisión de seguridad obligatoria.

beforeEach(function () {
    Notification::fake();
    $this->s = CollectionRouteScenario::make($this);
});

function ugDirectGrouped($test): UnloadRequest
{
    $route = $test->s->createRoute($test, $test->s->gestorUser, $test->s->routePayload([
        $test->s->pickupPayload($test->s->requestA),
        $test->s->pickupPayload($test->s->requestB),
        $test->s->unloadPayload($test->s->plant1),
    ]));
    $test->s->confirmRoute($test, $test->s->gestorUser, $route);

    return UnloadRequest::query()->where('transport_route_id', $route->id)->sole();
}

test('D4: cada Generador ve la UR con SOLO sus líneas y su sede, sin totales, recorrido, notas, metadata ni auditoría', function () {
    $unloadRequest = ugDirectGrouped($this);
    $unloadRequest->forceFill(['transport_discrepancy_notes' => 'Nota interna del transportador'])->save();

    $view = $this->actingAs($this->s->generatorAUser)->getJson("/api/admin/unload-requests/{$unloadRequest->id}")->assertOk()->json('unload_request');

    expect($view['items'])->toHaveCount(1)
        ->and($view['origin_branch']['id'])->toBe($this->s->branchA->id)
        ->and($view['origin_organization']['id'])->toBe($this->s->generatorA->id)
        ->and($view['receiving_branch']['name'])->toBe('Planta Mosquera')
        ->and($view)->not->toHaveKeys(['transport_route', 'transport_route_id', 'transport_discrepancy_notes', 'metadata', 'created_by', 'updated_by', 'decided_by', 'intermediary_decided_by', 'total_quantity', 'items_count']);

    $json = json_encode($view);
    expect($json)->not->toContain('Sede B')
        ->not->toContain($this->s->generatorB->legal_name)
        ->not->toContain('Nota interna');

    $viewB = $this->actingAs($this->s->generatorBUser)->getJson("/api/admin/unload-requests/{$unloadRequest->id}")->assertOk()->json('unload_request');
    expect($viewB['items'])->toHaveCount(2)
        ->and(json_encode($viewB))->not->toContain('Sede A');
});

test('D4: en el listado cada Generador ve la UR filtrada a lo suyo', function () {
    $unloadRequest = ugDirectGrouped($this);

    $rows = collect($this->actingAs($this->s->generatorAUser)->getJson('/api/admin/unload-requests')->assertOk()->json('data'));
    $row = $rows->firstWhere('id', $unloadRequest->id);

    expect($row)->not->toBeNull()
        ->and($row['origin_organization']['id'])->toBe($this->s->generatorA->id)
        ->and($row)->not->toHaveKeys(['total_quantity', 'transport_route_id'])
        ->and(json_encode($row))->not->toContain($this->s->generatorB->legal_name);
});

test('un Generador no incluido: fuera del listado y 403', function () {
    $unloadRequest = ugDirectGrouped($this);
    $outsider = actorWithSeededRoles(['ADMINISTRADOR'], CollectionRouteScenario::organization('GENERATOR')->id);

    $this->actingAs($outsider)->getJson("/api/admin/unload-requests/{$unloadRequest->id}")->assertForbidden();
    expect(collect($this->actingAs($outsider)->getJson('/api/admin/unload-requests')->json('data'))->pluck('id'))->not->toContain($unloadRequest->id);
});

test('D9: en la cadena el Generador no ve la sede receptora (ni nombre, ni dirección, ni organización); solo la recepción', function () {
    $route = $this->s->createRoute($this, $this->s->subgestorUser, $this->s->subgestorRoutePayload([
        $this->s->pickupPayload($this->s->requestC),
        $this->s->unloadPayload($this->s->plant1),
    ]));
    $this->s->confirmRoute($this, $this->s->subgestorUser, $route);
    $unloadRequest = UnloadRequest::query()->where('transport_route_id', $route->id)->sole();
    $unloadRequest->forceFill(['unload_request_status_id' => UnloadRequestStatus::query()->where('code', 'APPROVED')->value('id')])->save();
    PlantReceptionSchedule::factory()->create([
        'unload_request_id' => $unloadRequest->id, 'receiving_branch_id' => $this->s->plant1->id,
        'status' => PlantReceptionSchedule::STATUS_SCHEDULED,
    ]);

    $view = $this->actingAs($this->s->generatorCUser)->getJson("/api/admin/unload-requests/{$unloadRequest->id}")->assertOk()->json('unload_request');

    expect($view)->not->toHaveKeys(['receiving_branch', 'receiving_branch_id', 'target_organization', 'pending_decider_organization_id'])
        ->and($view['active_reception_schedule']['status'])->toBe('SCHEDULED')
        ->and(array_keys($view['active_reception_schedule']))->toEqualCanonicalizing(['status', 'scheduled_date', 'scheduled_start_at', 'scheduled_end_at']);

    $json = json_encode($view);
    expect($json)->not->toContain('Planta Mosquera')
        ->not->toContain((string) $this->s->plant1->address)
        ->not->toContain($this->s->gestor->legal_name);
});

test('transportador y receptora ven todas las líneas; el Generador no tiene acciones (403)', function () {
    $unloadRequest = ugDirectGrouped($this);
    $plantUser = actorWithSeededRoles(['OPERACIONES'], $this->s->gestor->id);

    expect($this->actingAs($this->s->gestorUser)->getJson("/api/admin/unload-requests/{$unloadRequest->id}")->assertOk()->json('unload_request.items'))->toHaveCount(3)
        ->and($this->actingAs($plantUser)->getJson("/api/admin/unload-requests/{$unloadRequest->id}")->assertOk()->json('unload_request.items'))->toHaveCount(3);

    $this->actingAs($this->s->generatorAUser)->postJson("/api/admin/unload-requests/{$unloadRequest->id}/approve")->assertForbidden();
    $this->actingAs($this->s->generatorAUser)->postJson("/api/admin/unload-requests/{$unloadRequest->id}/reject", ['reason' => 'No me gusta'])->assertForbidden();
    $this->actingAs($this->s->generatorAUser)->postJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule", [
        'scheduled_date' => now()->addDays(2)->toDateString(), 'scheduled_start_at' => now()->addDays(2)->setTime(8, 0)->toIso8601String(), 'scheduled_end_at' => now()->addDays(2)->setTime(9, 0)->toIso8601String(),
    ])->assertForbidden();
});
