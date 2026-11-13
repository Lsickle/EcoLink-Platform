<?php

use App\Models\SecurityLog;
use App\Models\TransportScheduleItem;
use App\Models\UnloadRequestItem;
use App\Models\WasteServiceRequest;
use App\Models\WasteServiceRequestItem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AdditionalWaste;
use Tests\Support\ManifestLoadScenario;

// Spec 014 (US5, T042, FR-035): antes de Recogido, Logística retira con
// motivo un residuo agregado en el punto. Queda en el historial; sale de la
// carga y de la Solicitud de Descargue sin borrarse.

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    Carbon::setTestNow('2026-11-12 15:00:00 UTC');
    $this->m = ManifestLoadScenario::make($this);
    $this->s = $this->m->s;
    $approval = AdditionalWaste::approval($this->s, $this->s->generatorA);
    AdditionalWaste::add($this, $this->s->gestorUser, $this->m->pickupA, $approval->id, $this->m->unload->id)->assertCreated();
    $this->added = WasteServiceRequestItem::query()->where('waste_treatment_approval_id', $approval->id)->sole();
    $this->scheduleItem = TransportScheduleItem::query()->where('waste_service_request_item_id', $this->added->id)->sole();
});

afterEach(fn () => Carbon::setTestNow());

test('FR-035: retirar con motivo deja withdrawn_*, desactiva el ítem de la programación y la línea de descargue sin borrarlos', function () {
    Carbon::setTestNow('2026-11-12 15:10:00 UTC');

    $response = AdditionalWaste::withdraw($this, $this->s->gestorUser, $this->m->pickupA, $this->added->id, 'El Generador ya no lo tenía listo.')->assertOk();

    $item = $this->added->fresh();
    expect($item->withdrawn_at->toIso8601ZuluString())->toBe('2026-11-12T15:10:00Z')
        ->and($item->withdrawn_by)->toBe($this->s->gestorUser->id)
        ->and($item->withdrawal_reason)->toBe('El Generador ya no lo tenía listo.')
        ->and($item->trashed())->toBeFalse();

    $scheduleItem = TransportScheduleItem::withTrashed()->findOrFail($this->scheduleItem->id);
    expect($scheduleItem->is_active)->toBeFalse()->and($scheduleItem->trashed())->toBeFalse();

    $line = UnloadRequestItem::withTrashed()->where('transport_schedule_item_id', $this->scheduleItem->id)->sole();
    expect($line->is_active)->toBeFalse()->and($line->trashed())->toBeFalse();

    expect(collect($response->json('collection_route.stops.0.items'))->pluck('waste_service_request_item_id'))->not->toContain($this->added->id);
    expect(SecurityLog::query()->where('event_type', 'COLLECTION_ROUTE_ADDITIONAL_WASTE_WITHDRAWN')->sole()->metadata)
        ->toMatchArray(['waste_service_request_item_id' => $this->added->id]);

    // Sigue visible como retirado para el Generador.
    $shown = collect($this->actingAs($this->s->generatorAUser)->getJson("/api/admin/service-requests/{$this->s->requestA->id}")->assertOk()->json('service_request.items'))
        ->firstWhere('id', $this->added->id);
    expect($shown['withdrawn'])->toBe(['at' => '2026-11-12T15:10:00.000000Z', 'reason' => 'El Generador ya no lo tenía listo.'])
        ->and($shown['added_on_site'])->not->toBeNull();

    // "Recogido" ya solo exige los residuos que quedan.
    $this->m->collect($this->m->pickupA, [120]);

    // No vuelve a pendientes por programar.
    expect(WasteServiceRequest::query()->whereKey($this->s->requestA->id)->withUnscheduledItems()->exists())->toBeFalse()
        ->and($this->s->requestA->fresh()->schedulingCounts())->toBe([1, 0]);
});

test('FR-035: sin motivo -> 422', function () {
    AdditionalWaste::withdraw($this, $this->s->gestorUser, $this->m->pickupA, $this->added->id, null)->assertUnprocessable()->assertJsonValidationErrors('reason');
});

test('FR-035: con manifiesto -> 422 MANIFEST_EXISTS', function () {
    $this->m->collect($this->m->pickupA, [120, 10]);

    AdditionalWaste::withdraw($this, $this->s->gestorUser, $this->m->pickupA, $this->added->id)->assertUnprocessable()->assertJsonPath('code', 'MANIFEST_EXISTS');
    expect($this->added->fresh()->withdrawn_at)->toBeNull();
});

test('FR-035: un ítem que no se agregó en sitio -> 422; uno ya retirado -> 422; de otra solicitud -> 404', function () {
    $original = $this->s->requestA->items()->whereNull('added_on_site_at')->sole();
    AdditionalWaste::withdraw($this, $this->s->gestorUser, $this->m->pickupA, $original->id)->assertUnprocessable()->assertJsonPath('code', 'NOT_ADDED_ON_SITE');

    AdditionalWaste::withdraw($this, $this->s->gestorUser, $this->m->pickupA, $this->added->id)->assertOk();
    AdditionalWaste::withdraw($this, $this->s->gestorUser, $this->m->pickupA, $this->added->id)->assertUnprocessable()->assertJsonPath('code', 'ALREADY_WITHDRAWN');

    AdditionalWaste::withdraw($this, $this->s->gestorUser, $this->m->pickupB, $this->added->id)->assertNotFound();
});

test('FR-035: el residuo retirado no se puede volver a programar en otro recorrido', function () {
    AdditionalWaste::withdraw($this, $this->s->gestorUser, $this->m->pickupA, $this->added->id)->assertOk();

    $this->actingAs($this->s->gestorUser)->postJson('/api/admin/collection-routes', $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA, ['items' => [['waste_service_request_item_id' => $this->added->id, 'scheduled_quantity' => 1]]]),
        $this->s->unloadPayload($this->s->plant1),
    ]))->assertUnprocessable();
});
