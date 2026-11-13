<?php

use App\Models\TransportRouteStop;
use App\Models\PlantReceptionSchedule;
use App\Models\TransportSchedule;
use App\Models\TransportStatus;
use App\Models\UnloadRequest;
use App\Models\UnloadRequestStatus;
use Illuminate\Support\Facades\Notification;
use Tests\Support\CollectionRouteScenario;
use Tests\Support\ManifestLoadScenario;

// Spec 012 (FR-018, D9, research R3, T056): el Generador ve en su Solicitud
// de Cargue sus recolecciones, sin el resto del recorrido. Aislamiento:
// revisión de seguridad.

beforeEach(function () {
    Notification::fake();
    $this->s = CollectionRouteScenario::make($this);
});

function scvCollections($test, $actor, $serviceRequest): ?array
{
    return $test->actingAs($actor)->getJson("/api/admin/service-requests/{$serviceRequest->id}")->assertOk()->json('service_request.collections');
}

test('FR-018: directo -- fecha, franja, estado, placa, conductor, residuos, planta y la recepción programada', function () {
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA, [
            'pickup_window_start' => now()->addDay()->setTime(13, 0)->toIso8601ZuluString(),
            'pickup_window_end' => now()->addDay()->setTime(14, 0)->toIso8601ZuluString(),
        ]),
        $this->s->pickupPayload($this->s->requestB),
        $this->s->unloadPayload($this->s->plant1),
    ]));

    // Borrador: no se muestra.
    expect(scvCollections($this, $this->s->generatorAUser, $this->s->requestA))->toBe([]);

    $this->s->confirmRoute($this, $this->s->gestorUser, $route);
    $unloadRequest = UnloadRequest::query()->where('transport_route_id', $route->id)->sole();
    $unloadRequest->forceFill(['unload_request_status_id' => UnloadRequestStatus::query()->where('code', 'APPROVED')->value('id')])->save();
    PlantReceptionSchedule::factory()->create([
        'unload_request_id' => $unloadRequest->id, 'receiving_branch_id' => $this->s->plant1->id,
        'status' => PlantReceptionSchedule::STATUS_SCHEDULED, 'scheduled_date' => now()->addDay()->toDateString(),
    ]);

    $collections = scvCollections($this, $this->s->generatorAUser, $this->s->requestA);

    expect($collections)->toHaveCount(1);
    $collection = $collections[0];
    expect($collection['status'])->toBe('CONFIRMED')
        ->and($collection['date'])->toBe(now()->addDay()->toDateString())
        ->and($collection['pickup_window_start'])->toBe(now()->addDay()->setTime(13, 0)->toJSON())
        ->and($collection['vehicle'])->toBe(['plate_number' => $this->s->vehicle->plate_number])
        ->and($collection['driver'])->toBe(['full_name' => $this->s->driver->person->full_name])
        ->and($collection['items'])->toHaveCount(1)
        ->and($collection['plant'])->toBe(['name' => 'Planta Mosquera', 'address' => $this->s->plant1->address])
        ->and($collection['reception']['status'])->toBe('SCHEDULED');

    $json = json_encode($collections);
    expect($json)->not->toContain($route->route_code)
        ->not->toContain($this->s->requestB->request_code)
        ->not->toContain('Sede B');
});

test('D9: en la cadena, sin nombre ni dirección de la planta, sin flow_type ni Gestor', function () {
    $route = $this->s->createRoute($this, $this->s->subgestorUser, $this->s->subgestorRoutePayload([
        $this->s->pickupPayload($this->s->requestC),
        $this->s->unloadPayload($this->s->plant1),
    ]));
    $this->s->confirmRoute($this, $this->s->subgestorUser, $route);

    $response = $this->actingAs($this->s->generatorCUser)->getJson("/api/admin/service-requests/{$this->s->requestC->id}")->assertOk();
    $collection = $response->json('service_request.collections.0');

    expect($collection)->not->toHaveKey('plant')
        ->and($collection['status'])->toBe('CONFIRMED')
        ->and($response->json('service_request'))->not->toHaveKey('flow_type');

    $json = json_encode($response->json('service_request.collections'));
    expect($json)->not->toContain('Planta Mosquera')
        ->not->toContain((string) $this->s->plant1->address)
        ->not->toContain($this->s->gestor->legal_name);
});

test('FR-018: estados de ejecución (No recogido con motivo) y programaciones viejas', function () {
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA),
        $this->s->unloadPayload($this->s->plant1),
    ]));
    $route = $this->s->confirmRoute($this, $this->s->gestorUser, $route);
    $this->actingAs($this->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/start", ['expected_version' => $route->version])->assertOk();
    $stopId = $route->stops()->where('stop_type', 'PICKUP')->value('id');
    // Spec 014 (FR-006, T023): primero la llegada.
    ManifestLoadScenario::ensureArrived($this, TransportRouteStop::query()->findOrFail($stopId), $this->s->gestorUser);
    $this->actingAs($this->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/stops/{$stopId}/not-collected", ['expected_version' => $route->fresh()->version, 'reason' => 'No había nadie.'])->assertOk();

    $collection = scvCollections($this, $this->s->generatorAUser, $this->s->requestA)[0];
    expect($collection['status'])->toBe('NOT_COLLECTED')
        ->and($collection['not_collected_reason'])->toBe('No había nadie.');

    // Programación vieja (pantalla del Calendario), ya confirmada.
    $old = TransportSchedule::factory()->create([
        'waste_service_request_id' => $this->s->requestB->id, 'organization_id' => $this->s->gestor->id,
        'source_branch_id' => $this->s->branchB->id, 'destination_branch_id' => $this->s->plant2->id,
        'vehicle_id' => $this->s->vehicle->id, 'transport_personnel_id' => $this->s->driver->id,
    ]);
    $old->forceFill(['transport_status_id' => TransportStatus::query()->where('code', 'CONF')->value('id')])->save();

    $oldCollection = scvCollections($this, $this->s->generatorBUser, $this->s->requestB)[0];
    expect($oldCollection['transport_schedule_id'])->toBe($old->id)
        ->and($oldCollection['status'])->toBe('CONFIRMED')
        ->and($oldCollection['plant']['name'])->toBe('Planta Funza');
});

test('solo el Generador dueño recibe collections', function () {
    $this->actingAs(actorWithSeededRoles(['ADMINISTRADOR'], $this->s->gestor->id))->getJson("/api/admin/service-requests/{$this->s->requestA->id}")
        ->assertOk()->assertJsonMissingPath('service_request.collections');
});
