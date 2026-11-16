<?php

use App\Models\ManifestLoadSignature;
use App\Models\Organization;
use App\Models\SecurityLog;
use App\Models\TransportPersonnel;
use App\Models\TransportRoute;
use App\Models\TransportRouteCheckpoint;
use App\Models\TransportRouteSegment;
use App\Models\TransportRouteStop;
use App\Models\TransportSchedule;
use App\Models\TransportStatus;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\WorkflowLog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\CollectionRouteScenario;
use Tests\Support\ManifestLoadScenario;

// Spec 016 (US1, US4; T006, T007; FR-001, FR-002, FR-009 a FR-012, FR-016,
// RN-100; research R1, R2, R9; contracts "POST /collection-routes/{route}/reassign").

function rraReassign($test, User $actor, TransportRoute $route, array $payload, ?int $version = null): TestResponse
{
    return $test->actingAs($actor)->postJson("/api/admin/collection-routes/{$route->id}/reassign", [
        'expected_version' => $version ?? $route->fresh()->version, ...$payload,
    ]);
}

/** Programaciones de las recolecciones del recorrido, por parada. */
function rraSchedules(TransportRoute $route)
{
    return TransportSchedule::query()->whereIn('id', TransportRouteStop::query()->where('transport_route_id', $route->id)->whereNotNull('transport_schedule_id')->select('transport_schedule_id'))->get();
}

function rraSmallVehicle(Organization $organization, float $kg = 100): Vehicle
{
    return Vehicle::factory()->create(['organization_id' => $organization->id, 'max_load_capacity' => $kg, 'capacity_unit' => 'KG', 'max_volume_m3' => null]);
}

describe('US1 -- Confirmado (T006)', function () {
    beforeEach(function () {
        Notification::fake();
        $this->s = CollectionRouteScenario::make($this);
        $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
            $this->s->pickupPayload($this->s->requestA),
            $this->s->pickupPayload($this->s->requestB),
            $this->s->unloadPayload($this->s->plant1),
        ]));
        $this->route = $this->s->confirmRoute($this, $this->s->gestorUser, $route);
    });

    test('FR-001: cambia el conductor sin crear tramo, sigue Confirmado y actualiza las copias en las programaciones', function () {
        $version = $this->route->fresh()->version;

        $response = rraReassign($this, $this->s->gestorUser, $this->route, ['transport_personnel_id' => $this->s->otherDriver->id])
            ->assertOk()
            ->assertJsonPath('collection_route.status.code', 'CONF')
            ->assertJsonPath('collection_route.driver.id', $this->s->otherDriver->id)
            ->assertJsonPath('collection_route.assistant.id', $this->s->assistant->id)
            ->assertJsonPath('collection_route.segments', []);

        $route = $this->route->fresh();
        expect($response->json('warnings'))->toBeArray()
            ->and($route->transport_personnel_id)->toBe($this->s->otherDriver->id)
            ->and($route->vehicle_id)->toBe($this->s->vehicle->id)
            ->and($route->version)->toBe($version + 1)
            ->and(TransportRouteSegment::query()->where('transport_route_id', $route->id)->count())->toBe(0);

        foreach (rraSchedules($route) as $schedule) {
            expect($schedule->transport_personnel_id)->toBe($this->s->otherDriver->id)
                ->and($schedule->vehicle_id)->toBe($this->s->vehicle->id)
                ->and($schedule->assistant_personnel_id)->toBe($this->s->assistant->id)
                ->and($schedule->transportStatus->code)->toBe('CONF');
        }

        // FR-016, RN-100: queda quién, cuándo y por qué.
        $log = SecurityLog::query()->where('event_type', 'COLLECTION_ROUTE_REASSIGNED')->sole();
        expect($log->user_id)->toBe($this->s->gestorUser->id)
            ->and($log->metadata['transport_route_id'])->toBe($route->id)
            ->and($log->metadata['before']['transport_personnel_id'])->toBe($this->s->driver->id)
            ->and($log->metadata['after']['transport_personnel_id'])->toBe($this->s->otherDriver->id)
            ->and($log->metadata['segment_id'])->toBeNull();
    });

    test('FR-001: cambia el vehículo y quita el auxiliar (null); lo que no se envía no cambia; motivo opcional', function () {
        $replacement = Vehicle::factory()->create(['organization_id' => $this->s->gestor->id, 'max_load_capacity' => 5000, 'capacity_unit' => 'KG']);

        rraReassign($this, $this->s->gestorUser, $this->route, ['vehicle_id' => $replacement->id, 'assistant_personnel_id' => null, 'reason' => 'Mantenimiento'])
            ->assertOk()
            ->assertJsonPath('collection_route.vehicle.id', $replacement->id)
            ->assertJsonPath('collection_route.assistant', null);

        $route = $this->route->fresh();
        expect($route->assistant_personnel_id)->toBeNull()
            ->and($route->transport_personnel_id)->toBe($this->s->driver->id);

        foreach (rraSchedules($route) as $schedule) {
            expect($schedule->vehicle_id)->toBe($replacement->id)
                ->and($schedule->assistant_personnel_id)->toBeNull();
        }

        expect(SecurityLog::query()->where('event_type', 'COLLECTION_ROUTE_REASSIGNED')->sole()->metadata['reason'])->toBe('Mantenimiento');
    });

    test('FR-002: valida los recursos como al planificar', function () {
        $foreignVehicle = Vehicle::factory()->create(['organization_id' => $this->s->subgestor->id]);
        $inactiveDriver = TransportPersonnel::factory()->create(['organization_id' => $this->s->gestor->id, 'is_active' => false]);

        rraReassign($this, $this->s->gestorUser, $this->route, ['vehicle_id' => $foreignVehicle->id])->assertUnprocessable()->assertJsonValidationErrors('vehicle_id');
        rraReassign($this, $this->s->gestorUser, $this->route, ['vehicle_id' => $this->s->vehicleOutOfService->id])->assertUnprocessable()->assertJsonValidationErrors('vehicle_id');
        rraReassign($this, $this->s->gestorUser, $this->route, ['transport_personnel_id' => $inactiveDriver->id])->assertUnprocessable()->assertJsonValidationErrors('transport_personnel_id');
        rraReassign($this, $this->s->gestorUser, $this->route, ['transport_personnel_id' => $this->s->subgestorDriver->id])->assertUnprocessable()->assertJsonValidationErrors('transport_personnel_id');
        rraReassign($this, $this->s->gestorUser, $this->route, ['assistant_personnel_id' => $this->s->driver->id])->assertUnprocessable()->assertJsonValidationErrors('assistant_personnel_id');

        expect($this->route->fresh()->vehicle_id)->toBe($this->s->vehicle->id)
            ->and(SecurityLog::query()->where('event_type', 'COLLECTION_ROUTE_REASSIGNED')->count())->toBe(0);
    });

    test('FR-002 / spec 014: un conductor sin cuenta activa -> 422 CREW_ACCOUNT_REQUIRED con missing_crew; nada cambia', function () {
        $withoutAccount = TransportPersonnel::factory()->create(['organization_id' => $this->s->gestor->id]);

        rraReassign($this, $this->s->gestorUser, $this->route, ['transport_personnel_id' => $withoutAccount->id])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'CREW_ACCOUNT_REQUIRED')
            ->assertJsonPath('errors.crew.0', fn (string $message) => str_starts_with($message, 'La tripulación asignada necesita cuenta activa') && ! str_contains($message, 'poner en ruta'))
            ->assertJsonPath('missing_crew.0.role', 'CONDUCTOR')
            ->assertJsonPath('missing_crew.0.transport_personnel_id', $withoutAccount->id);

        expect($this->route->fresh()->transport_personnel_id)->toBe($this->s->driver->id)
            ->and(rraSchedules($this->route)->every(fn ($schedule) => $schedule->transport_personnel_id === $this->s->driver->id))->toBeTrue();
    });

    test('contracts: nada que cambiar -> 422 NOTHING_TO_CHANGE', function () {
        rraReassign($this, $this->s->gestorUser, $this->route, [])->assertUnprocessable()->assertJsonPath('code', 'NOTHING_TO_CHANGE');
        rraReassign($this, $this->s->gestorUser, $this->route, [
            'vehicle_id' => $this->s->vehicle->id, 'transport_personnel_id' => $this->s->driver->id, 'assistant_personnel_id' => $this->s->assistant->id,
        ])->assertUnprocessable()->assertJsonPath('code', 'NOTHING_TO_CHANGE');
    });

    test('FR-002: advertencia de capacidad contra lo programado, sin bloquear', function () {
        $small = rraSmallVehicle($this->s->gestor);

        $response = rraReassign($this, $this->s->gestorUser, $this->route, ['vehicle_id' => $small->id])->assertOk();

        expect(collect($response->json('warnings'))->pluck('code')->all())->toContain('CAPACITY_EXCEEDED_KG')
            ->and($this->route->fresh()->vehicle_id)->toBe($small->id);
    });

    test('R8: 409 si la versión no coincide', function () {
        rraReassign($this, $this->s->gestorUser, $this->route, ['transport_personnel_id' => $this->s->otherDriver->id], $this->route->fresh()->version - 1)
            ->assertStatus(409)
            ->assertJsonPath('collection_route.id', $this->route->id);

        expect($this->route->fresh()->transport_personnel_id)->toBe($this->s->driver->id);
    });

    test('R2: la tripulación recibe 403 y otra organización también; el staff de EcoLink puede (aclaración 26 de la 014)', function () {
        rraReassign($this, $this->s->driverUser, $this->route, ['transport_personnel_id' => $this->s->otherDriver->id])->assertForbidden();
        rraReassign($this, $this->s->subgestorUser, $this->route, ['transport_personnel_id' => $this->s->otherDriver->id])->assertForbidden();
        rraReassign($this, actorWithSeededRoles(['ADMINISTRADOR'], $this->s->generatorA->id), $this->route, ['transport_personnel_id' => $this->s->otherDriver->id])->assertForbidden();

        expect($this->route->fresh()->transport_personnel_id)->toBe($this->s->driver->id);

        rraReassign($this, $this->s->staffUser(), $this->route, ['transport_personnel_id' => $this->s->otherDriver->id])->assertOk();
        expect($this->route->fresh()->transport_personnel_id)->toBe($this->s->otherDriver->id);
    });

    test('US1-5 / FR-012: el conductor que sale deja de ver el recorrido y el que entra lo ve', function () {
        $this->actingAs($this->s->driverUser)->getJson("/api/admin/collection-routes/{$this->route->id}")->assertOk();
        $this->actingAs($this->s->otherDriverUser)->getJson("/api/admin/collection-routes/{$this->route->id}")->assertForbidden();

        rraReassign($this, $this->s->gestorUser, $this->route, ['transport_personnel_id' => $this->s->otherDriver->id])->assertOk();

        $this->actingAs($this->s->driverUser)->getJson("/api/admin/collection-routes/{$this->route->id}")->assertForbidden();
        $this->actingAs($this->s->otherDriverUser)->getJson("/api/admin/collection-routes/{$this->route->id}")->assertOk();

        $assigned = fn (User $user) => collect($this->actingAs($user)->getJson('/api/admin/collection-routes?scope=assigned')->assertOk()->json('data'))->pluck('id')->all();
        expect($assigned($this->s->driverUser))->not->toContain($this->route->id)
            ->and($assigned($this->s->otherDriverUser))->toContain($this->route->id);
    });
});

test('contracts: en BOR, FIN o CANC -> 422 ROUTE_NOT_REASSIGNABLE', function (string $status) {
    $s = CollectionRouteScenario::make($this);
    $route = $s->createRoute($this, $s->gestorUser, $s->routePayload([$s->unloadPayload($s->plant1)]));

    if ($status !== 'BOR') {
        $route->forceFill(['transport_status_id' => TransportStatus::query()->where('code', $status)->value('id')])->save();
    }

    rraReassign($this, $s->gestorUser, $route, ['transport_personnel_id' => $s->otherDriver->id, 'reason' => 'Ausencia'])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'ROUTE_NOT_REASSIGNABLE');

    expect($route->fresh()->transport_personnel_id)->toBe($s->driver->id);
})->with(['BOR', 'FIN', 'CANC']);

describe('US4 -- En ruta sin cambio de vehículo (T007)', function () {
    beforeEach(function () {
        Notification::fake();
        Storage::fake('manifests');
        $this->m = ManifestLoadScenario::make($this);
        $this->s = $this->m->s;
        $this->route = $this->m->route;
    });

    test('FR-009: el motivo es obligatorio en ruta', function () {
        rraReassign($this, $this->s->gestorUser, $this->route, ['transport_personnel_id' => $this->s->otherDriver->id])
            ->assertUnprocessable()->assertJsonValidationErrors('reason');

        expect($this->route->fresh()->transport_personnel_id)->toBe($this->s->driver->id)
            ->and(TransportRouteSegment::query()->where('transport_route_id', $this->route->id)->count())->toBe(1);
    });

    test('FR-009 / FR-011: crea un tramo CREW_CHANGE con la hora del servidor, sigue En ruta y queda en el WorkflowLog', function () {
        Carbon::setTestNow(now()->addMinutes(30)->startOfSecond());

        $response = rraReassign($this, $this->s->gestorUser, $this->route, ['transport_personnel_id' => $this->s->otherDriver->id, 'reason' => 'Conductor incapacitado'])
            ->assertOk()
            ->assertJsonPath('collection_route.status.code', 'EJEC')
            ->assertJsonPath('collection_route.segments.1.kind', 'CREW_CHANGE')
            ->assertJsonPath('collection_route.segments.1.driver.id', $this->s->otherDriver->id)
            ->assertJsonPath('collection_route.segments.1.reason', 'Conductor incapacitado');

        $segments = TransportRouteSegment::query()->where('transport_route_id', $this->route->id)->orderBy('sequence')->get();
        $segment = $segments->last();
        expect($segments)->toHaveCount(2)
            ->and($segments->first()->kind)->toBe('START')
            ->and($segment->sequence)->toBe(2)
            ->and($segment->kind)->toBe('CREW_CHANGE')
            ->and((int) $segment->vehicle_id)->toBe($this->s->vehicle->id)
            ->and((int) $segment->transport_personnel_id)->toBe($this->s->otherDriver->id)
            ->and((int) $segment->assistant_personnel_id)->toBe($this->s->assistant->id)
            ->and($segment->recorded_by)->toBe($this->s->gestorUser->id)
            ->and($segment->started_at->equalTo(now()))->toBeTrue();

        $log = WorkflowLog::query()->where('process_type', 'TRANSPORT_ROUTE')->where('process_id', $this->route->id)->where('event_code', 'TRANSPORT_ROUTE_SEGMENT')->sole();
        expect($log->previous_status)->toBe('EJEC')
            ->and($log->new_status)->toBe('EJEC')
            ->and($log->user_id)->toBe($this->s->gestorUser->id)
            ->and($log->metadata['segment_id'])->toBe($segment->id)
            ->and($log->metadata['kind'])->toBe('CREW_CHANGE');

        expect(SecurityLog::query()->where('event_type', 'COLLECTION_ROUTE_REASSIGNED')->sole()->metadata['segment_id'])->toBe($segment->id);

        // Las programaciones pendientes toman el conductor nuevo.
        foreach (rraSchedules($this->route) as $schedule) {
            expect($schedule->transport_personnel_id)->toBe($this->s->otherDriver->id);
        }

        Carbon::setTestNow();
    });

    test('FR-010 / FR-012: las marcas y firmas anteriores conservan su autor; el nuevo registra a su nombre y el que sale ya no ejecuta', function () {
        // El conductor A llega, se recoge, firma en sitio y sale del punto.
        $this->s->arrive($this, $this->s->driverUser, $this->route, $this->m->pickupA)->assertOk();
        $manifestA = $this->m->signBoth($this->m->collect($this->m->pickupA));
        $this->s->depart($this, $this->s->driverUser, $this->route, $this->m->pickupA)->assertOk();
        $collectedSchedule = $this->m->pickupA->fresh()->transport_schedule_id;
        $marksBefore = TransportRouteCheckpoint::query()->where('transport_route_stop_id', $this->m->pickupA->id)->pluck('recorded_by', 'id')->all();
        $signaturesBefore = ManifestLoadSignature::query()->where('manifest_load_id', $manifestA->id)->pluck('person_id', 'id')->all();
        $hashBefore = $manifestA->fresh()->document_hash;

        rraReassign($this, $this->s->gestorUser, $this->route, ['transport_personnel_id' => $this->s->otherDriver->id, 'reason' => 'Conductor enfermo'])->assertOk();

        expect(TransportRouteCheckpoint::query()->where('transport_route_stop_id', $this->m->pickupA->id)->pluck('recorded_by', 'id')->all())->toBe($marksBefore)
            ->and(array_values(array_unique($marksBefore)))->toBe([$this->s->driverUser->id])
            ->and(ManifestLoadSignature::query()->where('manifest_load_id', $manifestA->id)->pluck('person_id', 'id')->all())->toBe($signaturesBefore)
            ->and(ManifestLoadSignature::query()->where('manifest_load_id', $manifestA->id)->where('signer_role', 'DRIVER')->value('person_id'))->toBe($this->s->driver->person_id)
            ->and($manifestA->fresh()->document_hash)->toBe($hashBefore)
            // La programación ya recogida conserva el conductor con que se recogió.
            ->and(TransportSchedule::query()->find($collectedSchedule)->transport_personnel_id)->toBe($this->s->driver->id);

        // El que sale ya no ejecuta; el que entra registra a su nombre.
        $this->s->arrive($this, $this->s->driverUser, $this->route, $this->m->pickupB)->assertForbidden();
        $this->s->arrive($this, $this->s->otherDriverUser, $this->route, $this->m->pickupB)->assertOk();

        expect(TransportRouteCheckpoint::query()->where('transport_route_stop_id', $this->m->pickupB->id)->sole()->recorded_by)->toBe($this->s->otherDriverUser->id);

        $manifestB = $this->m->signBoth($this->m->collect($this->m->pickupB));
        $driverSignature = ManifestLoadSignature::query()->where('manifest_load_id', $manifestB->id)->where('signer_role', 'DRIVER')->sole();
        expect($driverSignature->person_id)->toBe($this->s->otherDriver->person_id)
            ->and($driverSignature->recorded_by)->toBe($this->s->otherDriverUser->id)
            ->and($manifestB->transport_personnel_id)->toBe($this->s->otherDriver->id);
    });

    test('R2: cambio de vehículo en ruta -> tramo TRANSFER y advertencia contra lo a bordo', function () {
        $this->m->collect($this->m->pickupA);
        $small = rraSmallVehicle($this->s->gestor, 50);

        $response = rraReassign($this, $this->s->gestorUser, $this->route, ['vehicle_id' => $small->id, 'reason' => 'Vehículo varado'])->assertOk();

        expect(TransportRouteSegment::query()->where('transport_route_id', $this->route->id)->orderByDesc('sequence')->first()->kind)->toBe('TRANSFER')
            ->and(collect($response->json('warnings'))->pluck('code')->all())->toContain('CAPACITY_EXCEEDED_KG');
    });
});
