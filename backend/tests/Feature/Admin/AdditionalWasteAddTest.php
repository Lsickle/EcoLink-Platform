<?php

use App\Models\BranchTreatment;
use App\Models\PlantReceptionSchedule;
use App\Models\SecurityLog;
use App\Models\ServiceItemStatus;
use App\Models\TransportRouteStop;
use App\Models\TransportScheduleItem;
use App\Models\UnloadRequest;
use App\Models\UnloadRequestItem;
use App\Models\UnloadRequestStatus;
use App\Models\WasteServiceRequestItem;
use App\Notifications\AdditionalWasteAddedNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AdditionalWaste;
use Tests\Support\ManifestLoadScenario;

// Spec 014 (US5, T040, FR-028, FR-030, FR-031, FR-032, contracts §3,
// research R10/R11): agregar en el punto un residuo adicional del Generador.

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    Carbon::setTestNow('2026-11-12 15:00:00 UTC');
    $this->m = ManifestLoadScenario::make($this);
    $this->s = $this->m->s;
});

afterEach(fn () => Carbon::setTestNow());

function awaUnloadRequest($test): UnloadRequest
{
    return UnloadRequest::query()->findOrFail($test->m->unload->fresh()->unload_request_id);
}

test('FR-030: crea el ítem de la solicitud, el de la programación y la línea de la Solicitud de Descargue, marcados', function () {
    $approval = AdditionalWaste::approval($this->s, $this->s->generatorA);
    $version = $this->m->route->fresh()->version;
    $previousSequence = (int) $this->s->requestA->items()->max('item_sequence');

    $response = AdditionalWaste::add($this, $this->s->gestorUser, $this->m->pickupA, $approval->id, $this->m->unload->id)->assertCreated();

    $item = WasteServiceRequestItem::query()->where('service_request_id', $this->s->requestA->id)->where('waste_treatment_approval_id', $approval->id)->sole();
    expect($item->item_status_id)->toBe(ServiceItemStatus::query()->where('code', 'ACCEPTED')->value('id'))
        ->and($item->item_sequence)->toBe($previousSequence + 1)
        ->and($item->waste_id)->toBe($approval->waste_id)
        ->and($item->waste_name_snapshot)->toBe($approval->waste->name)
        ->and($item->waste_code_snapshot)->toBe($approval->waste->code)
        ->and($item->treatment_snapshot)->toBe($approval->branchTreatment->treatment->name)
        ->and($item->estimated_quantity)->toBeNull()
        ->and($item->tenant_organization_id)->toBe($this->s->requestA->tenant_organization_id)
        ->and($item->added_on_site_at->toIso8601ZuluString())->toBe('2026-11-12T15:00:00Z')
        ->and($item->added_on_site_by)->toBe($this->s->gestorUser->id)
        ->and($item->added_on_site_stop_id)->toBe($this->m->pickupA->id)
        ->and($item->on_site_plant_warning)->toBeFalse()
        ->and($item->withdrawn_at)->toBeNull();

    $scheduleItem = TransportScheduleItem::query()->where('waste_service_request_item_id', $item->id)->sole();
    expect($scheduleItem->transport_schedule_id)->toBe($this->m->pickupA->transport_schedule_id)
        ->and($scheduleItem->is_active)->toBeTrue()
        ->and((float) $scheduleItem->scheduled_quantity)->toBe(0.0)
        ->and((float) $scheduleItem->estimated_weight_kg)->toBe(0.0)
        ->and($scheduleItem->waste_id)->toBe($approval->waste_id);

    $line = UnloadRequestItem::query()->where('transport_schedule_item_id', $scheduleItem->id)->sole();
    expect($line->unload_request_id)->toBe(awaUnloadRequest($this)->id)
        ->and($line->origin_branch_id)->toBe($this->s->branchA->id)
        ->and($line->generator_organization_id)->toBe($this->s->generatorA->id)
        ->and($line->waste_id)->toBe($approval->waste_id)
        ->and($line->is_active)->toBeTrue()
        ->and($line->line_number)->toBe((int) UnloadRequestItem::query()->where('unload_request_id', $line->unload_request_id)->max('line_number'));

    expect($response->json('warnings'))->toBe([])
        ->and($response->json('collection_route.version'))->toBe($version + 1);

    $presented = collect($response->json('collection_route.stops.0.items'))->keyBy('waste_service_request_item_id');
    expect($presented[$item->id]['added_on_site'])->toBeTrue()
        ->and($presented->except($item->id)->pluck('added_on_site')->unique()->all())->toBe([false]);

    expect(SecurityLog::query()->where('event_type', 'COLLECTION_ROUTE_ADDITIONAL_WASTE_ADDED')->sole()->metadata)
        ->toMatchArray(['transport_route_id' => $this->m->route->id, 'stop_id' => $this->m->pickupA->id, 'waste_service_request_item_id' => $item->id]);
});

test('FR-031: si la planta del tratamiento no es la del descargue, se agrega con la advertencia PLANT_NOT_TREATMENT_BRANCH guardada', function () {
    $plant2Treatment = BranchTreatment::factory()->create(['organization_id' => $this->s->gestor->id, 'branch_id' => $this->s->plant2->id]);
    $approval = AdditionalWaste::approval($this->s, $this->s->generatorA, treatment: $plant2Treatment);

    $response = AdditionalWaste::add($this, $this->s->gestorUser, $this->m->pickupA, $approval->id, $this->m->unload->id)->assertCreated();

    expect(collect($response->json('warnings'))->pluck('code')->all())->toContain('PLANT_NOT_TREATMENT_BRANCH')
        ->and(WasteServiceRequestItem::query()->where('waste_treatment_approval_id', $approval->id)->sole()->on_site_plant_warning)->toBeTrue();
});

test('FR-032: una Solicitud de Descargue Aprobada sigue Aprobada con su cita y se avisa a LOGÍSTICA y ADMINISTRADOR de la planta', function () {
    $unloadRequest = awaUnloadRequest($this);
    $approvedAt = Carbon::parse('2026-11-12 14:00:00 UTC');
    $unloadRequest->forceFill(['unload_request_status_id' => UnloadRequestStatus::query()->where('code', 'APPROVED')->value('id'), 'decided_at' => $approvedAt])->save();
    $reception = PlantReceptionSchedule::factory()->scheduled()->create([
        'tenant_organization_id' => $this->s->gestor->id, 'unload_request_id' => $unloadRequest->id, 'receiving_branch_id' => $this->s->plant1->id,
    ]);
    $admin = actorWithSeededRoles(['ADMINISTRADOR'], $this->s->gestor->id);
    $inactive = actorWithSeededRoles(['LOGÍSTICA'], $this->s->gestor->id);
    $inactive->forceFill(['is_active' => false])->save();
    $conductor = actorWithSeededRoles(['CONDUCTOR_AUXILIAR'], $this->s->gestor->id);
    $otherOrganization = actorWithSeededRoles(['ADMINISTRADOR'], $this->s->subgestor->id);
    $approval = AdditionalWaste::approval($this->s, $this->s->generatorA);
    // Nombre fijo: el de faker puede traer apóstrofes u otros caracteres que el
    // correo (Markdown) y `e()` escapan distinto, y el test fallaba al azar.
    $this->s->generatorA->forceFill(['legal_name' => 'Generador A Pruebas S.A.S.'])->save();

    AdditionalWaste::add($this, $this->s->gestorUser, $this->m->pickupA, $approval->id, $this->m->unload->id)->assertCreated();

    $fresh = $unloadRequest->fresh(['unloadRequestStatus']);
    expect($fresh->unloadRequestStatus->code)->toBe('APPROVED')
        ->and($fresh->decided_at->equalTo($approvedAt))->toBeTrue()
        ->and($reception->fresh()->is_active)->toBeTrue()
        ->and($reception->fresh()->status)->toBe(PlantReceptionSchedule::STATUS_SCHEDULED);

    Notification::assertSentTo([$this->s->gestorUser, $admin], AdditionalWasteAddedNotification::class);
    Notification::assertNotSentTo([$inactive, $conductor, $otherOrganization, $this->s->generatorAUser], AdditionalWasteAddedNotification::class);

    $notification = null;
    Notification::assertSentTo($admin, AdditionalWasteAddedNotification::class, function (AdditionalWasteAddedNotification $sent) use (&$notification) {
        $notification = $sent;

        return true;
    });
    expect($notification)->toBeInstanceOf(Illuminate\Contracts\Queue\ShouldQueue::class);
    $html = (string) $notification->toMail($admin)->render();
    expect($html)->toContain($unloadRequest->request_number)
        ->toContain(e($approval->waste->name))
        ->toContain('Generador A Pruebas S.A.S.')
        ->toContain('Sede A');
});

test('FR-032: con la Solicitud de Descargue Enviada no se envía aviso', function () {
    $approval = AdditionalWaste::approval($this->s, $this->s->generatorA);

    AdditionalWaste::add($this, $this->s->gestorUser, $this->m->pickupA, $approval->id, $this->m->unload->id)->assertCreated();

    expect(awaUnloadRequest($this)->unloadRequestStatus->code)->toBe('SUBMITTED');
    Notification::assertNothingSentTo($this->s->gestorUser);
});

test('422: NOT_ELIGIBLE, ALREADY_IN_STOP, INVALID_UNLOAD_STOP y MANIFEST_EXISTS', function () {
    $otherGenerator = AdditionalWaste::approval($this->s, $this->s->generatorB);
    AdditionalWaste::add($this, $this->s->gestorUser, $this->m->pickupA, $otherGenerator->id)->assertUnprocessable()->assertJsonPath('code', 'NOT_ELIGIBLE');

    $existing = $this->s->requestA->items()->sole()->waste_treatment_approval_id;
    AdditionalWaste::add($this, $this->s->gestorUser, $this->m->pickupA, $existing)->assertUnprocessable()->assertJsonPath('code', 'ALREADY_IN_STOP');

    $approval = AdditionalWaste::approval($this->s, $this->s->generatorA);
    AdditionalWaste::add($this, $this->s->gestorUser, $this->m->pickupA, $approval->id, $this->m->pickupB->id)->assertUnprocessable()->assertJsonPath('code', 'INVALID_UNLOAD_STOP');
    $this->m->withChainFlow();
    AdditionalWaste::add($this, $this->s->gestorUser, $this->m->pickupA, $approval->id, $this->m->chainUnload->id)->assertUnprocessable()->assertJsonPath('code', 'INVALID_UNLOAD_STOP');

    $this->m->collect($this->m->pickupA);
    AdditionalWaste::add($this, $this->s->gestorUser, $this->m->pickupA, $approval->id, $this->m->unload->id)->assertUnprocessable()->assertJsonPath('code', 'MANIFEST_EXISTS');

    expect(WasteServiceRequestItem::query()->whereNotNull('added_on_site_at')->exists())->toBeFalse();
});

test('FR-028: Conductor/Auxiliar -> 403 (también asignado al recorrido)', function () {
    $conductor = actorWithSeededRoles(['CONDUCTOR_AUXILIAR'], $this->s->gestor->id);
    $this->s->driver->forceFill(['user_id' => $conductor->id])->save();
    $approval = AdditionalWaste::approval($this->s, $this->s->generatorA);

    AdditionalWaste::add($this, $conductor, $this->m->pickupA, $approval->id, $this->m->unload->id)->assertForbidden();
    AdditionalWaste::withdraw($this, $conductor, $this->m->pickupA, $this->s->requestA->items()->sole()->id)->assertForbidden();
});

test('recorrido no En ruta -> 422 ROUTE_NOT_EXECUTING', function () {
    $route = $this->s->confirmRoute($this, $this->s->gestorUser, $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->approvedRequest($this->s->generatorA, $this->s->branchA, 'DIRECT', [['KG', 10]])),
        $this->s->unloadPayload($this->s->plant1),
    ])));
    [$pickup, $unload] = TransportRouteStop::query()->where('transport_route_id', $route->id)->orderBy('stop_sequence')->get()->all();
    $approval = AdditionalWaste::approval($this->s, $this->s->generatorA);

    AdditionalWaste::add($this, $this->s->gestorUser, $pickup, $approval->id, $unload->id)->assertUnprocessable()->assertJsonPath('code', 'ROUTE_NOT_EXECUTING');
});

test('FR-016 (012): la advertencia de capacidad viaja en la respuesta y no bloquea', function () {
    $this->s->vehicle->forceFill(['max_load_capacity' => 100])->save();
    $approval = AdditionalWaste::approval($this->s, $this->s->generatorA);

    $response = AdditionalWaste::add($this, $this->s->gestorUser, $this->m->pickupA, $approval->id, $this->m->unload->id)->assertCreated();

    expect(collect($response->json('warnings'))->pluck('code')->all())->toContain('CAPACITY_EXCEEDED_KG');
});

test('409 con la versión vieja; 422 sin campos', function () {
    $approval = AdditionalWaste::approval($this->s, $this->s->generatorA);

    AdditionalWaste::add($this, $this->s->gestorUser, $this->m->pickupA, $approval->id, $this->m->unload->id, version: 1)->assertConflict();
    $this->actingAs($this->s->gestorUser)->postJson(AdditionalWaste::uri($this->m->route, $this->m->pickupA), [])
        ->assertUnprocessable()->assertJsonValidationErrors(['expected_version', 'waste_treatment_approval_id', 'unload_stop_id']);
});

test('FR-030: si la recolección no tenía descargue asignado, queda con el elegido', function () {
    $this->m->pickupA->forceFill(['unload_stop_id' => null])->save();
    $approval = AdditionalWaste::approval($this->s, $this->s->generatorA);

    AdditionalWaste::add($this, $this->s->gestorUser, $this->m->pickupA->fresh(), $approval->id, $this->m->unload->id)->assertCreated();

    expect($this->m->pickupA->fresh()->unload_stop_id)->toBe($this->m->unload->id);
});

test('presentador: can_add_additional_waste solo para Logística en una recolección pendiente sin manifiesto', function () {
    $route = $this->actingAs($this->s->gestorUser)->getJson("/api/admin/collection-routes/{$this->m->route->id}")->assertOk()->json('collection_route');

    expect($route['stops'][0]['permissions']['can_add_additional_waste'])->toBeTrue()
        ->and($route['stops'][2]['permissions']['can_add_additional_waste'])->toBeFalse();

    // Revisión US6 (M1): la cuenta ligada es de la misma persona que la ficha.
    $conductor = $this->s->driverUser;
    expect($this->actingAs($conductor)->getJson("/api/admin/collection-routes/{$this->m->route->id}")->assertOk()->json('collection_route.stops.0.permissions.can_add_additional_waste'))->toBeFalse();

    $this->m->collect($this->m->pickupA);
    expect($this->actingAs($this->s->gestorUser)->getJson("/api/admin/collection-routes/{$this->m->route->id}")->json('collection_route.stops.0.permissions.can_add_additional_waste'))->toBeFalse();
});
