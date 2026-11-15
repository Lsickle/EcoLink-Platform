<?php

use App\Models\TransportPersonnel;
use App\Models\TransportRoute;
use App\Models\TransportRouteStop;
use App\Models\UnloadReception;
use App\Models\UnloadReceptionGroup;
use App\Models\UnloadRequest;
use App\Models\UnloadRequestStatus;
use App\Models\Vehicle;
use App\Models\WorkflowTransition;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CollectionRouteScenario;
use Tests\Support\ManifestLoadScenario;
use Tests\Support\UnloadReceptionScenario;

// Spec 015 (T038a, hallazgos de la prueba en navegador):
//   - B1 / aclaración 18: un descargue sin recolecciones propias que recibe
//     un remanente no tenía Solicitud de Descargue (422 y el recorrido
//     trabado). Al abrir la recepción se crea la UR de esa planta y
//     recorrido, con las líneas del remanente, y se liga a la parada.
//   - Aclaración 17: la UR de una planta que opera en EcoLink pasa a RECEIVED
//     ("Recibida") al cerrarse todas sus recepciones del recorrido, sin
//     aprobación previa.

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    $this->r = UnloadReceptionScenario::make($this);
    $this->m = $this->r->m;
    $this->s = $this->m->s;
    // Dos residuos en kg (60 + 40), mismo tratamiento y gestor (G).
    $this->twoItems = $this->s->approvedRequest($this->s->generatorA, $this->s->branchA, 'DIRECT', [['KG', 60], ['KG', 40]]);
});

/**
 * Recorrido propio de G puesto En ruta con esas paradas (`$stops` recibe el
 * escenario y devuelve los payloads).
 *
 * @return array{route: TransportRoute, stops: list<TransportRouteStop>, driver: \App\Models\User}
 */
function urrRoute($test, array $stops): array
{
    $s = $test->s;
    $vehicle = Vehicle::factory()->create(['organization_id' => $s->gestor->id, 'branch_id' => $s->base->id, 'max_load_capacity' => 5000, 'capacity_unit' => 'KG', 'max_volume_m3' => 20]);
    $driver = TransportPersonnel::factory()->create(['organization_id' => $s->gestor->id]);
    $driverUser = CollectionRouteScenario::crewAccount($driver);

    $route = $s->createRoute($test, $s->gestorUser, $s->routePayload($stops, [
        'vehicle_id' => $vehicle->id, 'transport_personnel_id' => $driver->id, 'assistant_personnel_id' => null,
    ]));
    $route = $s->confirmRoute($test, $s->gestorUser, $route);
    $s->depart($test, $s->gestorUser, $route)->assertOk();

    return ['route' => $route->fresh(), 'stops' => TransportRouteStop::query()->where('transport_route_id', $route->id)->orderBy('stop_sequence')->get()->all(), 'driver' => $driverUser];
}

function urrCollect($test, TransportRouteStop $stop, array $quantities, $driver): void
{
    $test->m->collect($stop, $quantities, $driver);
    ManifestLoadScenario::signCollected($test, $stop, $driver);
    ManifestLoadScenario::departAll($test, $driver, $stop);
}

/** Cierra el descargue en PLATFORM (parcial con motivo si `$declared` es menor). */
function urrClose($test, TransportRouteStop $stop, $driver, ?float $declared = null): UnloadReception
{
    $opened = $test->r->openReception($stop, $driver)->assertOk()->json('reception');
    $group = $opened['groups'][0];
    $value = $declared === null ? [] : [$group['id'] => ['declared_unload_kg' => $declared, 'partial_reason' => 'Tambor con fuga']];
    $test->r->declare($stop, $value, $driver)->assertOk();
    $reception = $test->r->receptionFor($stop);
    $test->r->weigh($reception)->assertOk();
    $test->r->signAsReceiver($reception)->assertOk();
    $test->r->signAsCarrier($reception, $driver)->assertOk();

    return $reception->fresh();
}

function urrStatus(UnloadRequest $unloadRequest): ?string
{
    return $unloadRequest->fresh()->unloadRequestStatus?->code;
}

test('T038a B1, aclaración 18: parcial en U1 y U2 sin recolecciones propias de la misma receptora -> se crea la UR al abrir, la planta pesa, se firma y el recorrido finaliza', function () {
    ['route' => $route, 'stops' => [$pickup, $unload1, $unload2], 'driver' => $driver] = urrRoute($this, [
        $this->s->pickupPayload($this->twoItems),
        $this->s->unloadPayload($this->s->plant1),
        $this->s->unloadPayload($this->s->plant2),
    ]);
    expect($unload2->unload_request_id)->toBeNull();

    urrCollect($this, $pickup, [60, 40], $driver);
    urrClose($this, $unload1, $driver, 70);
    ManifestLoadScenario::departAll($this, $driver, $unload1);

    $group = $this->r->openReception($unload2, $driver)->assertOk()->json('reception.groups.0');
    expect($group['loaded_weight_kg'])->toBe('30.000')
        ->and($group['remainder_kg'])->toBe('30.000');

    $unloadRequest = UnloadRequest::query()->where('transport_route_id', $route->id)->where('receiving_branch_id', $this->s->plant2->id)->where('is_active', true)->sole();
    $collected = $pickup->transportSchedule->items()->orderBy('id')->get();

    expect((int) $unload2->fresh()->unload_request_id)->toBe($unloadRequest->id)
        ->and($this->r->receptionFor($unload2)->unload_request_id)->toBe($unloadRequest->id)
        ->and(urrStatus($unloadRequest))->toBe('SUBMITTED')
        ->and($unloadRequest->tenant_organization_id)->toBe($route->organization_id)
        ->and($unloadRequest->carrier_organization_id)->toBe($route->organization_id)
        ->and($unloadRequest->service_modality)->toBe(UnloadRequest::MODALITY_COLLECTION)
        ->and($unloadRequest->vehicle_id)->toBe($route->vehicle_id)
        ->and($unloadRequest->request_number)->toStartWith("SOL-{$route->organization_id}-");

    $lines = $unloadRequest->items()->where('is_active', true)->orderBy('line_number')->get();
    expect($lines->pluck('transport_schedule_item_id')->map(fn ($id) => (int) $id)->all())->toBe($collected->pluck('id')->all())
        ->and($lines->pluck('requested_quantity')->map(fn ($kg) => number_format((float) $kg, 3, '.', ''))->all())->toBe(['18.000', '12.000'])
        ->and($lines->pluck('unit_of_measure')->unique()->all())->toBe(['KG'])
        ->and($lines->pluck('generator_organization_id')->unique()->map(fn ($id) => (int) $id)->all())->toBe([$this->s->generatorA->id]);

    // La planta ve la recepción declarada en su listado y la pesa (firma y cierre en urrClose).
    $this->r->declare($unload2, [], $driver)->assertOk();
    $reception = $this->r->receptionFor($unload2);
    $this->r->listReceptions()->assertOk()->assertJsonFragment(['id' => $reception->id]);
    $this->r->weigh($reception)->assertOk();
    $this->r->signAsReceiver($reception)->assertOk();
    $this->r->signAsCarrier($reception, $driver)->assertOk();
    ManifestLoadScenario::departAll($this, $driver, $unload2);

    expect($route->fresh()->statusCode())->toBe('FIN')
        ->and(UnloadReceptionGroup::query()->where('pending_unload', true)->exists())->toBeFalse()
        ->and(urrStatus($unloadRequest))->toBe('RECEIVED');
});

test('T038a B1: si la planta ya tiene UR en el recorrido, se reutiliza y se le agregan las líneas del remanente', function () {
    $second = $this->s->approvedRequest($this->s->generatorB, $this->s->branchB, 'DIRECT', [['KG', 50]]);
    ['route' => $route, 'stops' => [$pickup1, $unload1, $pickup2, $unload2], 'driver' => $driver] = urrRoute($this, [
        $this->s->pickupPayload($this->twoItems),
        $this->s->unloadPayload($this->s->plant1),
        $this->s->pickupPayload($second),
        $this->s->unloadPayload($this->s->plant2),
    ]);
    $plant2Request = UnloadRequest::query()->where('transport_route_id', $route->id)->where('receiving_branch_id', $this->s->plant2->id)->where('is_active', true)->sole();

    urrCollect($this, $pickup1, [60, 40], $driver);
    urrClose($this, $unload1, $driver, 70);
    ManifestLoadScenario::departAll($this, $driver, $unload1);
    urrCollect($this, $pickup2, [50], $driver);

    $this->r->openReception($unload2, $driver)->assertOk();

    expect(UnloadRequest::query()->where('transport_route_id', $route->id)->where('receiving_branch_id', $this->s->plant2->id)->where('is_active', true)->count())->toBe(1)
        ->and($this->r->receptionFor($unload2)->unload_request_id)->toBe($plant2Request->id);

    $itemIds = $plant2Request->items()->where('is_active', true)->pluck('transport_schedule_item_id')->map(fn ($id) => (int) $id)->sort()->values()->all();
    $expected = collect([...$pickup1->transportSchedule->items()->pluck('id'), ...$pickup2->transportSchedule->items()->pluck('id')])->sort()->values()->all();
    expect($itemIds)->toBe($expected);

    // Volver a abrir no duplica las líneas.
    $this->r->openReception($unload2, $driver)->assertOk();
    expect($plant2Request->items()->where('is_active', true)->count())->toBe(count($expected));
});

test('T038a B1: un descargue sin recolecciones propias y sin remanente sigue respondiendo 422 sin crear UR', function () {
    ['route' => $route, 'stops' => [$pickup, $unload1, $unload2], 'driver' => $driver] = urrRoute($this, [
        $this->s->pickupPayload($this->twoItems),
        $this->s->unloadPayload($this->s->plant1),
        $this->s->unloadPayload($this->s->plant2),
    ]);
    urrCollect($this, $pickup, [60, 40], $driver);
    urrClose($this, $unload1, $driver);
    ManifestLoadScenario::departAll($this, $driver, $unload1);
    ManifestLoadScenario::ensureArrived($this, $unload2, $driver);

    $this->r->openReception($unload2, $driver)->assertUnprocessable()->assertJsonValidationErrors('stop');

    expect(UnloadRequest::query()->where('transport_route_id', $route->id)->where('receiving_branch_id', $this->s->plant2->id)->exists())->toBeFalse();
});

test('T038a, aclaración 17: el catálogo tiene RECEIVED (final) y transiciones automáticas desde SUBMITTED, INTERMEDIARY_APPROVED y APPROVED', function () {
    $received = UnloadRequestStatus::query()->where('code', 'RECEIVED')->sole();
    expect($received->name)->toBe('Recibida')
        ->and($received->is_final)->toBeTrue();

    foreach (['SUBMITTED', 'INTERMEDIARY_APPROVED', 'APPROVED'] as $from) {
        $transition = WorkflowTransition::query()->where('from_status_code', $from)->where('to_status_code', 'RECEIVED')->sole();
        expect($transition->is_automatic)->toBeTrue()
            ->and($transition->roles()->count())->toBe(0);
    }
});

test('T038a, aclaración 17: al cerrar la recepción de una planta de EcoLink la UR pasa a RECEIVED sin aprobarla y no queda pendiente de decidir', function () {
    ['route' => $route, 'stops' => [$pickup, $unload], 'driver' => $driver] = urrRoute($this, [
        $this->s->pickupPayload($this->twoItems),
        $this->s->unloadPayload($this->s->plant1),
    ]);
    $unloadRequest = UnloadRequest::query()->where('transport_route_id', $route->id)->where('is_active', true)->sole();
    expect(urrStatus($unloadRequest))->toBe('SUBMITTED');

    urrCollect($this, $pickup, [60, 40], $driver);
    urrClose($this, $unload, $driver);

    expect(urrStatus($unloadRequest))->toBe('RECEIVED')
        ->and($unloadRequest->fresh()->pendingDeciderOrganizationId())->toBeNull();

    $this->actingAs($this->r->plantUser())->getJson('/api/admin/unload-requests?status=SUBMITTED')->assertOk()
        ->assertJsonMissing(['id' => $unloadRequest->id]);
});

test('T038a, aclaración 17: una UR ya Aprobada también pasa a RECEIVED', function () {
    ['route' => $route, 'stops' => [$pickup, $unload], 'driver' => $driver] = urrRoute($this, [
        $this->s->pickupPayload($this->twoItems),
        $this->s->unloadPayload($this->s->plant1),
    ]);
    $unloadRequest = UnloadRequest::query()->where('transport_route_id', $route->id)->where('is_active', true)->sole();
    $unloadRequest->forceFill(['unload_request_status_id' => UnloadRequestStatus::query()->where('code', 'APPROVED')->value('id')])->save();

    urrCollect($this, $pickup, [60, 40], $driver);
    urrClose($this, $unload, $driver);

    expect(urrStatus($unloadRequest))->toBe('RECEIVED');
});

test('T038a, aclaración 17: con dos descargues en la misma planta la UR pasa a RECEIVED solo al cerrar el último', function () {
    $second = $this->s->approvedRequest($this->s->generatorB, $this->s->branchB, 'DIRECT', [['KG', 50]]);
    ['route' => $route, 'stops' => [$pickup1, $unload1, $pickup2, $unload2], 'driver' => $driver] = urrRoute($this, [
        $this->s->pickupPayload($this->twoItems),
        $this->s->unloadPayload($this->s->plant1),
        $this->s->pickupPayload($second),
        $this->s->unloadPayload($this->s->plant1),
    ]);
    $unloadRequest = UnloadRequest::query()->where('transport_route_id', $route->id)->where('is_active', true)->sole();

    urrCollect($this, $pickup1, [60, 40], $driver);
    urrClose($this, $unload1, $driver);
    ManifestLoadScenario::departAll($this, $driver, $unload1);
    expect(urrStatus($unloadRequest))->toBe('SUBMITTED');

    urrCollect($this, $pickup2, [50], $driver);
    urrClose($this, $unload2, $driver);

    expect(urrStatus($unloadRequest))->toBe('RECEIVED');
});

function urrNotCollected($test, TransportRouteStop $stop, $driver): void
{
    ManifestLoadScenario::ensureArrived($test, $stop, $driver);
    $route = TransportRoute::query()->findOrFail($stop->transport_route_id);
    $test->actingAs($test->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/stops/{$stop->id}/not-collected", [
        'expected_version' => $route->version, 'reason' => 'Cerrado.',
    ])->assertOk();
}

test('T038a, aclaración 17 (caso borde): si el último descargue pendiente de la UR queda SKIPPED después de cerrar los demás, la UR pasa a RECEIVED', function () {
    $second = $this->s->approvedRequest($this->s->generatorB, $this->s->branchB, 'DIRECT', [['KG', 50]]);
    ['route' => $route, 'stops' => [$pickup1, $unload1, $pickup2, $unload2], 'driver' => $driver] = urrRoute($this, [
        $this->s->pickupPayload($this->twoItems),
        $this->s->unloadPayload($this->s->plant1),
        $this->s->pickupPayload($second),
        $this->s->unloadPayload($this->s->plant1),
    ]);
    $unloadRequest = UnloadRequest::query()->where('transport_route_id', $route->id)->where('is_active', true)->sole();

    urrCollect($this, $pickup1, [60, 40], $driver);
    urrClose($this, $unload1, $driver);
    ManifestLoadScenario::departAll($this, $driver, $unload1);
    expect(urrStatus($unloadRequest))->toBe('SUBMITTED');

    urrNotCollected($this, $pickup2, $driver);

    expect($unload2->fresh()->execution_status)->toBe(TransportRouteStop::STATUS_SKIPPED)
        ->and(urrStatus($unloadRequest))->toBe('RECEIVED');
});

test('T038a, aclaración 17 (caso borde): si todos los descargues de la UR quedan SKIPPED sin cerrar ninguna recepción, la UR no pasa a RECEIVED (se cancela por quedarse sin líneas)', function () {
    $second = $this->s->approvedRequest($this->s->generatorB, $this->s->branchB, 'DIRECT', [['KG', 50]]);
    ['route' => $route, 'stops' => [$pickup1, $unload1, $pickup2, $unload2], 'driver' => $driver] = urrRoute($this, [
        $this->s->pickupPayload($this->twoItems),
        $this->s->unloadPayload($this->s->plant1),
        $this->s->pickupPayload($second),
        $this->s->unloadPayload($this->s->plant1),
    ]);
    $unloadRequest = UnloadRequest::query()->where('transport_route_id', $route->id)->where('is_active', true)->sole();

    urrNotCollected($this, $pickup1, $driver);
    expect($unload1->fresh()->execution_status)->toBe(TransportRouteStop::STATUS_SKIPPED)
        ->and(urrStatus($unloadRequest))->toBe('SUBMITTED');

    urrNotCollected($this, $pickup2, $driver);

    expect($unload2->fresh()->execution_status)->toBe(TransportRouteStop::STATUS_SKIPPED)
        ->and(urrStatus($unloadRequest))->not->toBe('RECEIVED')
        ->and(urrStatus($unloadRequest))->toBe('CANCELLED');
});
