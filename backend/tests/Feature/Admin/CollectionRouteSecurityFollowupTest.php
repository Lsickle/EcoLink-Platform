<?php

use App\Models\Branch;
use App\Models\BranchTreatment;
use App\Models\CancellationReason;
use App\Models\GestorCarrierAuthorization;
use App\Models\PlantReceptionSchedule;
use App\Models\PlantReceptionScheduleNotification;
use App\Models\RespelStatus;
use App\Models\ServiceItemStatus;
use App\Models\ServiceStatus;
use App\Models\TransportPersonnel;
use App\Models\TransportRoute;
use App\Models\TransportRouteStop;
use App\Models\UnloadRequest;
use App\Models\UnloadRequestStatus;
use App\Models\Vehicle;
use App\Models\Waste;
use App\Models\WasteTreatmentApproval;
use App\Notifications\ReceptionScheduleNotification;
use App\Services\CollectionRouteLifecycle;
use App\Services\PlantReceptionSchedulePresenter;
use App\Services\PlantReceptionScheduleService;
use App\Services\UnloadRequestAutomationService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\CollectionRouteScenario;
use Tests\Support\ManifestLoadScenario;
use Tests\Support\UnloadReceptionScenario;

// Spec 012: segunda pasada de la revisión de seguridad (2026-11-09).
// Aislamiento entre organizaciones (D4, D9, D10, research R16).

beforeEach(function () {
    Notification::fake();
    $this->s = CollectionRouteScenario::make($this);
    $this->plantUser = actorWithSeededRoles(['OPERACIONES'], $this->s->gestor->id);
});

/** UR del recorrido (aprobada) con cita Programada. */
function sfuApprovedRouteRequest($test, array $stops, bool $subgestor = false): array
{
    $actor = $subgestor ? $test->s->subgestorUser : $test->s->gestorUser;
    $payload = $subgestor ? $test->s->subgestorRoutePayload($stops) : $test->s->routePayload($stops);
    $route = $test->s->confirmRoute($test, $actor, $test->s->createRoute($test, $actor, $payload));

    $unloadRequest = UnloadRequest::query()->where('transport_route_id', $route->id)->sole();
    $unloadRequest->forceFill(['unload_request_status_id' => UnloadRequestStatus::query()->where('code', 'APPROVED')->value('id')])->save();

    $schedule = PlantReceptionSchedule::factory()->create([
        'tenant_organization_id' => $unloadRequest->tenant_organization_id,
        'unload_request_id' => $unloadRequest->id, 'receiving_branch_id' => $unloadRequest->receiving_branch_id,
        'status' => PlantReceptionSchedule::STATUS_SCHEDULED,
        'scheduled_start_at' => now()->addDays(2)->setTime(13, 0), 'scheduled_end_at' => now()->addDays(2)->setTime(14, 0),
    ]);

    return [$route, $unloadRequest->fresh(), $schedule->fresh()];
}

/** PDOException como la de PostgreSQL: 40P01 por mensaje, 40001 por SQLSTATE. */
function sfuConcurrencyError(string $sqlState): PDOException
{
    $exception = new PDOException($sqlState === '40P01'
        ? 'SQLSTATE[40P01]: Deadlock detected: 7 ERROR:  deadlock detected'
        : 'SQLSTATE[40001]: Serialization failure: 7 ERROR:  could not serialize access due to concurrent update');
    (new ReflectionProperty(Exception::class, 'code'))->setValue($exception, $sqlState);

    return $exception;
}

function sfuRouteAction($test, TransportRoute $route, string $path, array $body = [], $actor = null)
{
    // Spec 014 (FR-006, T023): las acciones del punto exigen la llegada.
    ManifestLoadScenario::arriveBeforeOutcome($test, $route, $path, $actor ?? $test->s->gestorUser);

    return $test->actingAs($actor ?? $test->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/{$path}", [
        'expected_version' => $route->fresh()->version, ...$body,
    ]);
}

function sfuCancelRequest($test, $user, $serviceRequest)
{
    return $test->actingAs($user)->postJson("/api/admin/service-requests/{$serviceRequest->id}/cancel", [
        'cancellation_reason_id' => CancellationReason::query()->where('code', 'OTHER')->value('id'),
        'cancellation_details' => 'Ya no necesitamos la recolección.',
    ]);
}

function sfuUnloadBranchIds($test, array $serviceRequestIds): array
{
    return collect($test->actingAs($test->s->subgestorUser)->getJson('/api/admin/collection-routes/unload-branches?'.http_build_query(['service_request_ids' => $serviceRequestIds]))
        ->assertOk()->json('data'))->pluck('id')->all();
}

// --- MEDIO 1: generator_organization desde la cabecera ---------------------

test('MEDIO 1: la migración de limpieza deja sin origin_branch_id las UR de recorrido y no toca las demás', function () {
    [, $unloadRequest] = sfuApprovedRouteRequest($this, [$this->s->pickupPayload($this->s->requestA), $this->s->unloadPayload($this->s->plant1)]);
    $unloadRequest->forceFill(['origin_branch_id' => $this->s->branchA->id])->save();
    $legacy = UnloadRequest::factory()->create(['origin_branch_id' => $this->s->branchA->id]);

    (require database_path('migrations/2026_11_10_000008_clear_origin_branch_on_route_unload_requests.php'))->up();

    expect($unloadRequest->fresh()->origin_branch_id)->toBeNull()
        ->and($legacy->fresh()->origin_branch_id)->toBe($this->s->branchA->id);
});

test('MEDIO 1: UR de recorrido vieja con la cabecera llena -> el Generador B no ve la razón social de A en show, index, calendario, cita ni correo', function () {
    [, $unloadRequest, $schedule] = sfuApprovedRouteRequest($this, [
        $this->s->pickupPayload($this->s->requestA),
        $this->s->pickupPayload($this->s->requestB),
        $this->s->unloadPayload($this->s->plant1),
    ]);
    $unloadRequest->forceFill(['origin_branch_id' => $this->s->branchA->id])->save();
    $nameA = e($this->s->generatorA->legal_name);
    $userB = $this->s->generatorBUser;

    expect($this->actingAs($userB)->getJson("/api/admin/unload-requests/{$unloadRequest->id}")->assertOk()->getContent())->not->toContain($nameA)
        ->and($this->actingAs($userB)->getJson('/api/admin/unload-requests')->assertOk()->getContent())->not->toContain($nameA)
        ->and($this->actingAs($userB)->getJson("/api/admin/plant-reception-schedules?receiving_branch_id={$this->s->plant1->id}")->getContent())->not->toContain($nameA);

    $cita = $this->actingAs($userB)->getJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule")->assertOk()->json('plant_reception_schedule');
    expect($cita['unload_request']['generator_organization'])->toBeNull()
        ->and(json_encode($cita))->not->toContain($this->s->generatorA->legal_name);

    $notification = PlantReceptionScheduleService::notify($schedule, $this->plantUser);
    $recipient = $notification->recipients()->where('recipient_organization_id', $this->s->generatorB->id)->firstOrFail();
    $mail = mailText((string) (new ReceptionScheduleNotification($recipient))->toMail(new stdClass)->render());

    expect($mail)->toContain($this->s->generatorB->legal_name)->not->toContain($nameA)
        ->and($notification->recipients()->pluck('recipient_organization_id')->filter()->unique()->sort()->values()->all())
        ->toBe(collect([$this->s->generatorA->id, $this->s->generatorB->id])->sort()->values()->all());
});

test('MEDIO 1: en la cita de una UR de recorrido, la planta ve el Generador de las líneas (uno) o ninguno (varios); el transportador ninguno', function () {
    [, $single, $singleSchedule] = sfuApprovedRouteRequest($this, [$this->s->pickupPayload($this->s->requestA), $this->s->unloadPayload($this->s->plant1)]);
    $single->forceFill(['origin_branch_id' => $this->s->branchB->id])->save();

    $view = $this->actingAs($this->plantUser)->getJson("/api/admin/unload-requests/{$single->id}/reception-schedule")->assertOk()->json('plant_reception_schedule');
    expect($view['unload_request']['generator_organization'])->toBe(['id' => $this->s->generatorA->id, 'legal_name' => $this->s->generatorA->legal_name])
        ->and($view['unload_request']['is_route_request'])->toBeTrue();

    [, $grouped] = sfuApprovedRouteRequest($this, [
        $this->s->pickupPayload($this->s->requestC),
        $this->s->unloadPayload($this->s->plant1),
    ], subgestor: true);
    $grouped->forceFill(['origin_branch_id' => $this->s->branchC->id])->save();

    $carrierView = $this->actingAs($this->s->subgestorUser)->getJson("/api/admin/unload-requests/{$grouped->id}/reception-schedule")->assertOk()->json('plant_reception_schedule');
    expect($carrierView['unload_request']['generator_organization'])->toBeNull();
});

test('agregado A: la cita de una UR vieja (sin recorrido) informa is_route_request = false', function () {
    $unloadRequest = UnloadRequest::factory()->create([
        'origin_branch_id' => $this->s->branchA->id, 'receiving_branch_id' => $this->s->plant1->id,
        'unload_request_status_id' => UnloadRequestStatus::query()->where('code', 'APPROVED')->value('id'),
    ]);
    $schedule = PlantReceptionSchedule::factory()->create([
        'tenant_organization_id' => $unloadRequest->tenant_organization_id,
        'unload_request_id' => $unloadRequest->id, 'receiving_branch_id' => $this->s->plant1->id,
        'status' => PlantReceptionSchedule::STATUS_SCHEDULED,
    ]);

    expect(PlantReceptionSchedulePresenter::present($schedule->fresh(), $this->plantUser)['unload_request']['is_route_request'])->toBeFalse();
});

test('agregado B: show trae sede y Generador por línea al transportador y a la planta; el Generador A no recibe las líneas de B', function () {
    [, $unloadRequest] = sfuApprovedRouteRequest($this, [
        $this->s->pickupPayload($this->s->requestA),
        $this->s->pickupPayload($this->s->requestB),
        $this->s->unloadPayload($this->s->plant1),
    ]);

    foreach ([$this->s->gestorUser, $this->plantUser] as $actor) {
        $items = collect($this->actingAs($actor)->getJson("/api/admin/unload-requests/{$unloadRequest->id}")->assertOk()->json('unload_request.items'));

        expect($items->pluck('origin_branch.name')->unique()->sort()->values()->all())->toBe(['Sede A', 'Sede B'])
            ->and($items->pluck('generator_organization.legal_name')->unique()->sort()->values()->all())
            ->toBe(collect([$this->s->generatorA->legal_name, $this->s->generatorB->legal_name])->sort()->values()->all());
    }

    $viewA = $this->actingAs($this->s->generatorAUser)->getJson("/api/admin/unload-requests/{$unloadRequest->id}")->assertOk();
    $content = $viewA->getContent();

    // Hallazgo de navegador 2026-11-09 (7): cada línea del Generador trae su
    // PROPIA sede (`origin_branch: {id, name}`); nunca la de otro Generador
    // ni `generator_organization`.
    $itemsA = collect($viewA->json('unload_request.items'));
    expect($content)->not->toContain('Sede B')->not->toContain($this->s->generatorB->legal_name)
        ->and($itemsA)->not->toBeEmpty()
        ->and($itemsA->every(fn (array $item) => $item['origin_branch'] === ['id' => $this->s->branchA->id, 'name' => 'Sede A']))->toBeTrue()
        ->and($itemsA->every(fn (array $item) => ! array_key_exists('generator_organization', $item)))->toBeTrue();
});

// --- BAJO 2 y 3: cancelación del Generador -----------------------------------

test('BAJO 2: la cancelación del Generador bloquea los recorridos en orden de transport_route_id', function () {
    $routeA = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestB, ['items' => [['waste_service_request_item_id' => $this->s->requestB->items()->orderBy('item_sequence')->first()->id, 'scheduled_quantity' => 300]]]),
        $this->s->unloadPayload($this->s->plant1),
    ]));
    $routeB = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestB, ['items' => [['waste_service_request_item_id' => $this->s->requestB->items()->orderBy('item_sequence')->skip(1)->first()->id, 'scheduled_quantity' => 2]]]),
        $this->s->unloadPayload($this->s->plant1),
    ], ['vehicle_id' => $this->s->vehicle->id, 'transport_personnel_id' => $this->s->otherDriver->id, 'assistant_personnel_id' => null, 'departure_at' => now()->addDays(3)->setTime(12, 0)->toIso8601ZuluString()]));

    $locked = [];
    $stopQueries = [];
    DB::listen(function ($query) use (&$locked, &$stopQueries) {
        if (str_contains($query->sql, 'from "transport_routes"') && str_contains($query->sql, 'for update')) {
            $locked[] = (int) end($query->bindings);
        }

        if (str_starts_with($query->sql, 'select "id", "transport_route_id" from "transport_route_stops"')) {
            $stopQueries[] = $query->sql;
        }
    });

    sfuCancelRequest($this, $this->s->generatorBUser, $this->s->requestB)->assertOk();

    // El orden lo fija la consulta (sin ORDER BY, PostgreSQL no garantiza ninguno).
    expect($stopQueries)->toHaveCount(1)
        ->and($stopQueries[0])->toEndWith('order by "transport_route_id" asc, "id" asc')
        ->and(array_values(array_unique($locked)))->toBe([$routeA->id, $routeB->id]);
});

test('BAJO 2: un deadlock o fallo de serialización al cancelar la solicitud responde 409 y no la cancela', function (string $sqlState) {
    $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([$this->s->pickupPayload($this->s->requestA), $this->s->unloadPayload($this->s->plant1)]));

    DB::listen(function ($query) use ($sqlState) {
        if (str_contains($query->sql, 'from "transport_routes"') && str_contains($query->sql, 'for update')) {
            throw new QueryException('pgsql', $query->sql, [], sfuConcurrencyError($sqlState));
        }
    });

    $response = sfuCancelRequest($this, $this->s->generatorAUser, $this->s->requestA)->assertStatus(409);

    // En la suite la transacción va anidada y Laravel no revierte el savepoint
    // ante un error de concurrencia (en producción PostgreSQL revierte todo).
    expect($response->json())->not->toHaveKey('collection_route')
        ->and($response->json('message'))->toContain('al mismo tiempo');
})->with(['deadlock' => '40P01', 'serialización' => '40001']);

test('BAJO 3: si la parada se quitó mientras el Generador cancelaba, se salta sin error', function () {
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([$this->s->pickupPayload($this->s->requestA), $this->s->unloadPayload($this->s->plant1)]));
    $stop = TransportRouteStop::query()->where('transport_route_id', $route->id)->where('stop_type', 'PICKUP')->sole();

    // Entre la lectura de las paradas y el bloqueo del recorrido, Logística la quita.
    $removed = false;
    DB::listen(function ($query) use (&$removed, $stop) {
        if (! $removed && str_contains($query->sql, 'from "transport_routes"') && str_contains($query->sql, 'for update')) {
            $removed = true;
            TransportRouteStop::query()->whereKey($stop->id)->delete();
        }
    });

    $notices = DB::transaction(fn () => CollectionRouteLifecycle::removeCancelledServiceRequest($this->s->requestA->fresh(), $this->s->generatorAUser));

    expect($removed)->toBeTrue()->and($notices)->toBe([]);
});

// --- BAJO 4: syncForRoute con estados posteriores -----------------------------

test('BAJO 4: una solicitud Programada o En ejecución sigue en la UR; Rechazada o Cancelada sale', function (string $code, bool $stays) {
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA),
        $this->s->pickupPayload($this->s->requestB),
        $this->s->unloadPayload($this->s->plant1),
    ]));
    $this->s->requestA->forceFill(['service_status_id' => ServiceStatus::query()->whereNull('organization_id')->where('code', $code)->value('id')])->save();

    DB::transaction(fn () => UnloadRequestAutomationService::syncForRoute($route, $this->s->gestorUser, authorizeActor: false));

    $generators = UnloadRequest::query()->where('transport_route_id', $route->id)->sole()
        ->items()->where('is_active', true)->pluck('generator_organization_id')->unique()->all();

    expect(in_array($this->s->generatorA->id, $generators, true))->toBe($stays)
        ->and($generators)->toContain($this->s->generatorB->id);
})->with([
    'SCHEDULED' => ['SCHEDULED', true],
    'IN_EXECUTION' => ['IN_EXECUTION', true],
    'REJECTED' => ['REJECTED', false],
    'CANCELLED' => ['CANCELLED', false],
]);

// --- BAJO 5: sedes del Gestor en la cadena ------------------------------------

test('BAJO 5: no se ofrece ni se acepta la sede del Gestor si la evaluación no es válida, el tratamiento está inactivo o el ítem no está Aceptado', function (string $case) {
    $item = $this->s->requestC->items()->sole();
    $approval = WasteTreatmentApproval::query()->findOrFail($item->waste_treatment_approval_id);

    match ($case) {
        'evaluación rechazada' => $approval->forceFill(['technical_status_id' => RespelStatus::query()->where('code', 'TECH_REJECTED')->value('id')])->save(),
        'evaluación vencida' => $approval->forceFill(['valid_until' => now()->subDay()->toDateString()])->save(),
        'evaluación inactiva' => $approval->forceFill(['is_active' => false])->save(),
        'tratamiento inactivo' => BranchTreatment::query()->whereKey($this->s->plant1Treatment->id)->update(['is_active' => false]),
        'ítem no aceptado' => $item->forceFill(['item_status_id' => ServiceItemStatus::query()->where('code', '!=', 'ACCEPTED')->value('id')])->save(),
    };

    expect(sfuUnloadBranchIds($this, [$this->s->requestC->id]))->not->toContain($this->s->plant1->id);

    if ($case !== 'ítem no aceptado') {
        $this->actingAs($this->s->subgestorUser)->postJson('/api/admin/collection-routes', $this->s->subgestorRoutePayload([
            $this->s->pickupPayload($this->s->requestC),
            $this->s->unloadPayload($this->s->plant1),
        ]))->assertUnprocessable()->assertJsonValidationErrors('stops.1.unload_branch_id');
    }
})->with(['evaluación rechazada', 'evaluación vencida', 'evaluación inactiva', 'tratamiento inactivo', 'ítem no aceptado']);

test('BAJO 5: al guardar solo cuentan los ítems que van en el recorrido', function () {
    // Segundo ítem Aceptado de C, evaluado en P2; el recorrido solo lleva el primero.
    $plant2Treatment = BranchTreatment::factory()->create(['organization_id' => $this->s->gestor->id, 'branch_id' => $this->s->plant2->id]);
    $first = $this->s->requestC->items()->sole();
    $waste = Waste::factory()->create(['organization_id' => $this->s->generatorC->id, 'status' => Waste::STATUS_APPROVED]);
    $approval = WasteTreatmentApproval::factory()->viable()->create([
        'organization_id' => $this->s->gestor->id, 'waste_id' => $waste->id,
        'branch_treatment_id' => $plant2Treatment->id, 'forwarded_by_organization_id' => $this->s->subgestor->id,
    ]);
    $approval->forceFill(['intermediary_technical_status' => 'APPROVED'])->save();
    $second = $first->replicate();
    $second->forceFill(['uuid' => (string) Str::uuid(), 'item_sequence' => 2, 'waste_id' => $waste->id, 'waste_treatment_approval_id' => $approval->id])->save();

    expect(sfuUnloadBranchIds($this, [$this->s->requestC->id]))->toContain($this->s->plant2->id);

    $this->actingAs($this->s->subgestorUser)->postJson('/api/admin/collection-routes', $this->s->subgestorRoutePayload([
        $this->s->pickupPayload($this->s->requestC, ['items' => [['waste_service_request_item_id' => $first->id, 'scheduled_quantity' => 0.5]]]),
        $this->s->unloadPayload($this->s->plant2),
    ]))->assertUnprocessable()->assertJsonValidationErrors('stops.1.unload_branch_id');
});

// --- BAJO 6: Modalidad 3 revocada en plena ruta -------------------------------

test('BAJO 6: con la Modalidad 3 revocada se puede marcar No recogido, descargar lo recogido y finalizar; Recogido sigue bloqueado', function () {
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
    $unload = TransportRouteStop::query()->where('transport_route_id', $route->id)->where('stop_type', 'UNLOAD')->sole();
    $collectBody = fn (TransportRouteStop $stop) => ['items' => $stop->transportSchedule->items->map(fn ($item) => ['transport_schedule_item_id' => $item->id, 'actual_quantity' => 1])->all()];

    sfuRouteAction($this, $route, 'start', [], $actor)->assertOk();
    sfuRouteAction($this, $route, "stops/{$pickupA->id}/collect", $collectBody($pickupA), $actor)->assertOk();

    $authorization->forceFill(['is_active' => false])->save();

    sfuRouteAction($this, $route, "stops/{$pickupB->id}/collect", $collectBody($pickupB), $actor)->assertUnprocessable()->assertJsonValidationErrors('stop');
    sfuRouteAction($this, $route, "stops/{$pickupB->id}/not-collected", ['reason' => 'Autorización revocada.'], $actor)->assertOk();
    // Spec 013 (RN-193): el descargue exige el manifiesto firmado.
    Storage::fake('manifests');
    ManifestLoadScenario::signCollected($this, $pickupA, $actor);
// Spec 015 (FR-016, T012, T023): el descargue se cierra en la recepción del punto (declarar, pesar y firmar).
    UnloadReceptionScenario::unload($this, $unload, $actor);
    // Spec 014 (FR-010): la salida del último punto finaliza (ya no hay "Finalizar").
    ManifestLoadScenario::departAll($this, $actor, $pickupA, $pickupB, $unload);

    expect($pickupB->fresh()->execution_status)->toBe('NOT_COLLECTED')
        ->and($route->fresh()->statusCode())->toBe('FIN');
});

// --- Tests faltantes (7) -----------------------------------------------------

test('7: en la delegada, el correo de cita cancelada al Generador con líneas inactivas oculta la planta', function () {
    [, $unloadRequest] = sfuApprovedRouteRequest($this, [
        $this->s->pickupPayload($this->s->requestCDelegated),
        $this->s->unloadPayload($this->s->subgestorPlant),
    ], subgestor: true);

    sfuCancelRequest($this, $this->s->generatorCUser, $this->s->requestCDelegated)->assertOk();

    expect($unloadRequest->fresh()->unloadRequestStatus->code)->toBe('CANCELLED');

    $notification = PlantReceptionScheduleNotification::query()
        ->whereHas('schedule', fn ($query) => $query->where('unload_request_id', $unloadRequest->id))
        ->where('kind', PlantReceptionScheduleNotification::KIND_CANCELLED)
        ->sole();
    $recipients = $notification->recipients()->where('recipient_organization_id', $this->s->generatorC->id)->get();

    expect($recipients)->not->toBeEmpty();

    foreach ($recipients as $recipient) {
        $mail = mailText((string) (new ReceptionScheduleNotification($recipient))->toMail(new stdClass)->render());

        expect($mail)->not->toContain('Acopio Subgestor')
            ->not->toContain((string) $this->s->subgestorPlant->address)
            ->toContain($this->s->generatorC->legal_name);
    }
});

test('7: organization_id no aparece para el tenant que programa en index ni en las respuestas 409', function () {
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([$this->s->pickupPayload($this->s->requestA), $this->s->unloadPayload($this->s->plant1)]));

    $rows = $this->actingAs($this->s->gestorUser)->getJson('/api/admin/collection-routes')->assertOk()->json('data');
    expect($rows)->not->toBeEmpty();
    foreach ($rows as $row) {
        expect($row)->not->toHaveKey('organization_id');
    }

    $conflict = $this->actingAs($this->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/confirm", ['expected_version' => $route->version - 1])
        ->assertStatus(409);
    // Solo la cabecera: `stops.*.unload_branch.organization_id` es el dueño de la planta, no quien programa.
    expect($conflict->json('collection_route'))->not->toBeNull()->not->toHaveKey('organization_id');

    DB::listen(function ($query) {
        if (str_contains($query->sql, 'waste_service_requests') && str_contains($query->sql, 'for update')) {
            throw new QueryException('pgsql', $query->sql, [], sfuConcurrencyError('40001'));
        }
    });

    $deadlock = $this->actingAs($this->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/confirm", ['expected_version' => $route->fresh()->version])
        ->assertStatus(409);
    expect($deadlock->getContent())->not->toContain('organization_id');
});

test('7: el Generador del flujo directo sigue pudiendo filtrar por receiving_branch_id y ve la planta', function () {
    [, $unloadRequest] = sfuApprovedRouteRequest($this, [$this->s->pickupPayload($this->s->requestA), $this->s->unloadPayload($this->s->plant1)]);

    $rows = collect($this->actingAs($this->s->generatorAUser)->getJson("/api/admin/unload-requests?receiving_branch_id={$this->s->plant1->id}")->assertOk()->json('data'));
    $row = $rows->firstWhere('id', $unloadRequest->id);

    expect($row)->not->toBeNull()
        ->and($row['receiving_branch']['id'] ?? null)->toBe($this->s->plant1->id);

    expect(collect($this->actingAs($this->s->generatorAUser)->getJson("/api/admin/unload-requests?receiving_branch_id={$this->s->plant2->id}")->assertOk()->json('data'))->pluck('id'))
        ->not->toContain($unloadRequest->id);
});
