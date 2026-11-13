<?php

use App\Models\Branch;
use App\Models\CancellationReason;
use App\Models\GestorCarrierAuthorization;
use App\Models\Organization;
use App\Models\PlantReceptionSchedule;
use App\Models\PlantReceptionScheduleNotification;
use App\Models\ServiceStatus;
use App\Models\TransportPersonnel;
use App\Models\TransportRoute;
use App\Models\TransportRouteStop;
use App\Models\UnloadRequest;
use App\Models\UnloadRequestStatus;
use App\Models\Vehicle;
use App\Notifications\ReceptionScheduleNotification;
use App\Services\UnloadRequestAutomationService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Support\CollectionRouteScenario;
use Tests\Support\ManifestLoadScenario;

// Spec 012: correcciones de la revisión de seguridad (2026-11-09) y de los
// cambios pedidos después (MEDIO 3, organization_id para EcoLink).
// Aislamiento entre organizaciones (D4, D9, D10, research R16).

beforeEach(function () {
    Notification::fake();
    $this->s = CollectionRouteScenario::make($this);
    // Razones sociales fijas con apóstrofo y "&": con faker ("O'Connell") el
    // ALTO 1 fallaba a veces; los correos se comparan con `mailText()`.
    $this->s->generatorC->forceFill(['legal_name' => "O'Brien & Cía. S.A.S."])->save();
    $this->s->gestor->forceFill(['legal_name' => "Gestor D'Ambiente S.A."])->save();
});

/** Recorrido del Subgestor con UN solo Generador de cadena (C) que baja en P1 del Gestor; UR aprobada y cita Programada. */
function srfChainRoute($test): array
{
    $route = $test->s->createRoute($test, $test->s->subgestorUser, $test->s->subgestorRoutePayload([
        $test->s->pickupPayload($test->s->requestC),
        $test->s->unloadPayload($test->s->plant1),
    ]));
    $route = $test->s->confirmRoute($test, $test->s->subgestorUser, $route);

    $unloadRequest = UnloadRequest::query()->where('transport_route_id', $route->id)->sole();
    $unloadRequest->forceFill(['unload_request_status_id' => UnloadRequestStatus::query()->where('code', 'APPROVED')->value('id')])->save();

    PlantReceptionSchedule::factory()->create([
        'tenant_organization_id' => $unloadRequest->tenant_organization_id,
        'unload_request_id' => $unloadRequest->id, 'receiving_branch_id' => $test->s->plant1->id,
        'status' => PlantReceptionSchedule::STATUS_SCHEDULED,
        'scheduled_start_at' => now()->addDays(2)->setTime(13, 0), 'scheduled_end_at' => now()->addDays(2)->setTime(14, 0),
    ]);

    return [$route, $unloadRequest->fresh()];
}

function srfRouteAction($test, TransportRoute $route, string $path, array $body = [], $actor = null)
{
    // Spec 014 (FR-006, T023): las acciones del punto exigen la llegada.
    ManifestLoadScenario::arriveBeforeOutcome($test, $route, $path, $actor ?? $test->s->subgestorUser);

    return $test->actingAs($actor ?? $test->s->subgestorUser)->postJson("/api/admin/collection-routes/{$route->id}/{$path}", [
        'expected_version' => $route->fresh()->version, ...$body,
    ]);
}

/** El Generador C no ve la planta en ningún lado: ni detalle, ni listado, ni correo de cita cancelada. */
function srfAssertPlantHiddenFromGeneratorC($test, UnloadRequest $unloadRequest): void
{
    $plantName = 'Planta Mosquera';
    $address = (string) $test->s->plant1->address;

    // Decisión (R16): sin líneas activas, el Generador pierde el acceso.
    $test->actingAs($test->s->generatorCUser)->getJson("/api/admin/unload-requests/{$unloadRequest->id}")->assertForbidden();
    $test->actingAs($test->s->generatorCUser)->getJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule")->assertForbidden();

    $index = $test->actingAs($test->s->generatorCUser)->getJson('/api/admin/unload-requests')->assertOk();
    expect(collect($index->json('data'))->pluck('id'))->not->toContain($unloadRequest->id)
        ->and($index->getContent())->not->toContain($plantName);

    $notification = PlantReceptionScheduleNotification::query()
        ->whereHas('schedule', fn ($query) => $query->where('unload_request_id', $unloadRequest->id))
        ->where('kind', PlantReceptionScheduleNotification::KIND_CANCELLED)
        ->sole();
    $recipients = $notification->recipients()->where('recipient_organization_id', $test->s->generatorC->id)->get();

    expect($recipients)->not->toBeEmpty();

    foreach ($recipients as $recipient) {
        $mail = mailText((string) (new ReceptionScheduleNotification($recipient))->toMail(new stdClass)->render());

        expect($mail)->not->toContain($plantName)
            ->not->toContain($address)
            ->not->toContain($test->s->gestor->legal_name)
            ->toContain($test->s->generatorC->legal_name);
    }
}

test('ALTO 1 (D9): la cabecera de una UR de recorrido nunca guarda origin_branch_id, aunque haya una sola sede', function () {
    [, $unloadRequest] = srfChainRoute($this);

    expect($unloadRequest->origin_branch_id)->toBeNull()
        ->and($unloadRequest->items()->pluck('origin_branch_id')->unique()->all())->toBe([$this->s->branchC->id]);
});

test('ALTO 1 (D9, R16): No recogido en la cadena -> el Generador no recibe la vista completa ni ve la planta en la API o en el correo', function () {
    [$route, $unloadRequest] = srfChainRoute($this);
    $pickup = TransportRouteStop::query()->where('transport_route_id', $route->id)->where('stop_type', 'PICKUP')->sole();

    srfRouteAction($this, $route, 'start')->assertOk();
    srfRouteAction($this, $route, "stops/{$pickup->id}/not-collected", ['reason' => 'No había nadie.'])->assertOk();

    expect($unloadRequest->fresh()->unloadRequestStatus->code)->toBe('CANCELLED');
    srfAssertPlantHiddenFromGeneratorC($this, $unloadRequest);
});

test('ALTO 1 (D9, R16): el Generador de la cadena cancela su solicitud -> sin vista completa ni planta en la API o en el correo', function () {
    [, $unloadRequest] = srfChainRoute($this);

    $this->actingAs($this->s->generatorCUser)->postJson("/api/admin/service-requests/{$this->s->requestC->id}/cancel", [
        'cancellation_reason_id' => CancellationReason::query()->where('code', 'OTHER')->value('id'),
        'cancellation_details' => 'Ya no necesitamos la recolección.',
    ])->assertOk();

    expect($unloadRequest->fresh()->unloadRequestStatus->code)->toBe('CANCELLED');
    srfAssertPlantHiddenFromGeneratorC($this, $unloadRequest);
});

test('BAJO 6 (D9): sin flow_type en la solicitud, el Generador se trata como de cadena (falla cerrado)', function () {
    [, $unloadRequest] = srfChainRoute($this);
    $this->s->requestC->forceFill(['flow_type' => null])->save();

    $view = $this->actingAs($this->s->generatorCUser)->getJson("/api/admin/unload-requests/{$unloadRequest->id}")->assertOk()->json('unload_request');

    expect($view)->not->toHaveKeys(['receiving_branch', 'receiving_branch_id'])
        ->and(json_encode($view))->not->toContain('Planta Mosquera');
});

test('BAJO 5 (D9): el Generador de la cadena no puede enumerar la planta con el filtro receiving_branch_id ni la recibe en la cita', function () {
    [, $unloadRequest] = srfChainRoute($this);

    foreach ([$this->s->plant1->id, $this->s->plant2->id, 999999] as $branchId) {
        $rows = collect($this->actingAs($this->s->generatorCUser)->getJson("/api/admin/unload-requests?receiving_branch_id={$branchId}")->assertOk()->json('data'));
        $row = $rows->firstWhere('id', $unloadRequest->id);

        expect($row)->not->toBeNull()
            ->and($row)->not->toHaveKeys(['receiving_branch', 'receiving_branch_id']);
    }

    // La planta sigue filtrando normalmente.
    $plantUser = actorWithSeededRoles(['OPERACIONES'], $this->s->gestor->id);
    expect(collect($this->actingAs($plantUser)->getJson("/api/admin/unload-requests?receiving_branch_id={$this->s->plant2->id}")->json('data'))->pluck('id'))
        ->not->toContain($unloadRequest->id);

    $schedule = $this->actingAs($this->s->generatorCUser)->getJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule")->assertOk()->json('plant_reception_schedule');
    expect($schedule)->not->toBeNull()
        ->and($schedule)->not->toHaveKey('receiving_branch_id');
});

test('MEDIO 2: una solicitud que ya no está APROBADA no entra en syncForRoute', function () {
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA),
        $this->s->pickupPayload($this->s->requestB),
        $this->s->unloadPayload($this->s->plant1),
    ]));

    // La cancelación entró justo antes (la carrera): la solicitud ya no está aprobada.
    $this->s->requestA->forceFill(['service_status_id' => ServiceStatus::query()->whereNull('organization_id')->where('code', 'CANCELLED')->value('id')])->save();

    DB::transaction(fn () => UnloadRequestAutomationService::syncForRoute($route, $this->s->gestorUser, authorizeActor: false));

    $unloadRequest = UnloadRequest::query()->where('transport_route_id', $route->id)->sole();
    expect($unloadRequest->items()->where('is_active', true)->pluck('generator_organization_id')->unique()->values()->all())->toBe([$this->s->generatorB->id]);
});

test('MEDIO 2: confirmar revalida la solicitud ya bloqueada (422) y un deadlock o fallo de serialización responde 409', function () {
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA),
        $this->s->unloadPayload($this->s->plant1),
    ]));

    DB::listen(function ($query) {
        if (str_contains($query->sql, 'waste_service_requests') && str_contains($query->sql, 'for update')) {
            throw new QueryException('pgsql', $query->sql, [], new PDOException('SQLSTATE[40P01]: Deadlock detected: 7 ERROR:  deadlock detected'));
        }
    });

    $this->actingAs($this->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/confirm", ['expected_version' => $route->fresh()->version])
        ->assertStatus(409);

    expect($route->fresh()->statusCode())->toBe('BOR');
});

test('BAJO 4: revocar la Modalidad 3 corta la ejecución (En ruta y Recogido)', function () {
    $carrier = CollectionRouteScenario::organization('TRANSPORTER');
    $vehicle = Vehicle::factory()->create(['organization_id' => $carrier->id]);
    $driver = TransportPersonnel::factory()->create(['organization_id' => $carrier->id]);
    // Spec 014 (T066, aclaración 30): la ficha necesita su cuenta activa para confirmar.
    CollectionRouteScenario::crewAccount($driver);
    $base = Branch::factory()->create(['organization_id' => $carrier->id]);
    $actor = actorWithSeededRoles(['LOGÍSTICA'], $carrier->id);
    $authorization = GestorCarrierAuthorization::factory()->create(['gestor_organization_id' => $this->s->gestor->id, 'carrier_organization_id' => $carrier->id, 'is_active' => true]);

    $route = $this->s->createRoute($this, $actor, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA),
        $this->s->pickupPayload($this->s->requestB),
        $this->s->unloadPayload($base),
    ], ['vehicle_id' => $vehicle->id, 'transport_personnel_id' => $driver->id, 'assistant_personnel_id' => null, 'start_branch_id' => $base->id]));
    $route = $this->s->confirmRoute($this, $actor, $route);
    [$pickupA, $pickupB] = TransportRouteStop::query()->where('transport_route_id', $route->id)->where('stop_type', 'PICKUP')->orderBy('stop_sequence')->get()->all();

    $authorization->forceFill(['is_active' => false])->save();
    srfRouteAction($this, $route, 'start', [], $actor)->assertUnprocessable()->assertJsonValidationErrors('stops.0.service_request_id');
    expect($route->fresh()->statusCode())->toBe('CONF');

    $authorization->forceFill(['is_active' => true])->save();
    srfRouteAction($this, $route, 'start', [], $actor)->assertOk();
    $authorization->forceFill(['is_active' => false])->save();

    srfRouteAction($this, $route, "stops/{$pickupA->id}/collect", [
        'items' => $pickupA->transportSchedule->items->map(fn ($item) => ['transport_schedule_item_id' => $item->id, 'actual_quantity' => 1])->all(),
    ], $actor)->assertUnprocessable()->assertJsonValidationErrors('stop');

    // Segunda pasada (BAJO 6): "No recogido" sí se permite con la autorización
    // revocada (CollectionRouteSecurityFollowupTest).
    expect($pickupA->fresh()->execution_status)->toBe('PENDING')
        ->and($pickupB->fresh()->execution_status)->toBe('PENDING');
});

test('MEDIO 3: en la cadena solo se ofrecen las sedes del Gestor que figuran en la evaluación de los residuos', function () {
    $ids = collect($this->actingAs($this->s->subgestorUser)->getJson('/api/admin/collection-routes/unload-branches?'.http_build_query(['service_request_ids' => [$this->s->requestC->id]]))
        ->assertOk()->json('data'))->pluck('id')->all();

    expect($ids)->toEqualCanonicalizing([$this->s->subgestorPlant->id, $this->s->subgestorBase->id, $this->s->plant1->id]);
});

test('MEDIO 3: guardar con una sede del Gestor que no está en la evaluación (una oficina) -> 422; con la planta de la evaluación, sí', function () {
    $office = Branch::factory()->create(['organization_id' => $this->s->gestor->id, 'name' => 'Oficina Gestor']);

    foreach ([$office, $this->s->plant2] as $branch) {
        $this->actingAs($this->s->subgestorUser)->postJson('/api/admin/collection-routes', $this->s->subgestorRoutePayload([
            $this->s->pickupPayload($this->s->requestC),
            $this->s->unloadPayload($branch),
        ]))->assertUnprocessable()->assertJsonValidationErrors('stops.1.unload_branch_id');
    }

    $this->actingAs($this->s->subgestorUser)->postJson('/api/admin/collection-routes', $this->s->subgestorRoutePayload([
        $this->s->pickupPayload($this->s->requestC),
        $this->s->unloadPayload($this->s->plant1),
    ]))->assertCreated();
});

test('MEDIO 3: sin sede del Gestor identificable en la evaluación, no se ofrece ninguna del Gestor', function () {
    $this->s->requestC->items()->update(['waste_treatment_approval_id' => null]);

    $ids = collect($this->actingAs($this->s->subgestorUser)->getJson('/api/admin/collection-routes/unload-branches?'.http_build_query(['service_request_ids' => [$this->s->requestC->id]]))
        ->assertOk()->json('data'))->pluck('id')->all();

    expect($ids)->toEqualCanonicalizing([$this->s->subgestorPlant->id, $this->s->subgestorBase->id]);
});

test('EcoLink ve el organization_id de quien programa en el detalle; la vista de solo lectura del Gestor no', function () {
    $staff = actorWithSeededRoles(['ADMINISTRADOR'], Organization::query()->where('is_platform_tenant', true)->value('id'));
    [$route] = srfChainRoute($this);

    $this->actingAs($staff)->getJson("/api/admin/collection-routes/{$route->id}")->assertOk()
        ->assertJsonPath('collection_route.organization_id', $this->s->subgestor->id);

    expect($this->actingAs($this->s->gestorUser)->getJson("/api/admin/collection-routes/{$route->id}")->assertOk()->json('collection_route'))
        ->not->toHaveKey('organization_id');

    expect($this->actingAs($this->s->subgestorUser)->getJson("/api/admin/collection-routes/{$route->id}")->assertOk()->json('collection_route'))
        ->not->toHaveKey('organization_id');
});
