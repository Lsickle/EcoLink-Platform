<?php

use App\Models\TransportRoute;
use App\Models\TransportScheduleItem;
use App\Models\WasteQuantityEvent;
use App\Models\WasteServiceRequestItem;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ManifestLoadScenario;

// Spec 028 Clarification 21 (decisión del usuario 2026-11-28; contracts §5;
// FR-024): el transportador corrige la cargada desde la parada de recolección
// de su recorrido, donde ya ve los residuos que cargó. Solo la etapa LOADED,
// con motivo, por el ADMINISTRADOR de la organización del recorrido o el
// staff; y lee el historial de esa etapa. No se expone nada más de la
// solicitud.

beforeEach(function () {
    Storage::fake('manifests');
    $this->m = ManifestLoadScenario::make($this);
    $this->m->collect($this->m->pickupA);
    $this->route = $this->m->route->fresh();
    $this->scheduleItem = TransportScheduleItem::query()->where('transport_schedule_id', $this->m->pickupA->transport_schedule_id)->orderBy('id')->firstOrFail();
    $this->item = WasteServiceRequestItem::query()->findOrFail($this->scheduleItem->waste_service_request_item_id);
    $this->admin = actorWithSeededRoles(['ADMINISTRADOR'], $this->route->organization_id);
    $this->base = "/api/admin/collection-routes/{$this->route->id}/stops/{$this->m->pickupA->id}/items/{$this->scheduleItem->id}";
});

test('spec 028 Clarification 21: el Administrador del transportador corrige la cargada desde la parada, con motivo', function () {
    $response = $this->actingAs($this->admin)->postJson("{$this->base}/loaded-correction", ['value_kg' => '118.25', 'reason' => 'Báscula del vehículo descalibrada.'])
        ->assertOk();

    expect($response->json('data'))->toBe(['transport_schedule_item_id' => $this->scheduleItem->id, 'loaded_kg' => '118.250'])
        ->and($this->item->fresh()->getRawOriginal('loaded_kg'))->toBe('118.250')
        ->and(WasteQuantityEvent::query()->where('subject_id', $this->item->id)->where('source', 'MANUAL')->sole()->only(['stage', 'reason', 'user_id']))
        ->toBe(['stage' => 'LOADED', 'reason' => 'Báscula del vehículo descalibrada.', 'user_id' => $this->admin->id]);

    $history = $this->actingAs($this->admin)->getJson("{$this->base}/loaded-history")->assertOk()->json('data');

    expect(collect($history)->pluck('source')->all())->toBe(['COLLECTION', 'MANUAL'])
        ->and(collect($history)->pluck('stage')->unique()->values()->all())->toBe(['LOADED'])
        ->and($history[1]['user'])->not->toBeNull();
});

test('spec 028 Clarification 21: motivo obligatorio y validación de la cantidad', function () {
    $this->actingAs($this->admin)->postJson("{$this->base}/loaded-correction", ['value_kg' => '10', 'reason' => '  '])
        ->assertUnprocessable()->assertJsonPath('code', 'REASON_REQUIRED');
    $this->actingAs($this->admin)->postJson("{$this->base}/loaded-correction", ['value_kg' => '-1', 'reason' => 'x'])
        ->assertUnprocessable()->assertJsonValidationErrors('value_kg');
});

test('spec 028 Clarification 21: solo el ADMINISTRADOR del recorrido o el staff; residuos de la parada; sin datos de la solicitud', function () {
    $body = ['value_kg' => '10', 'reason' => 'Ajuste.'];

    // Sin el permiso (Logística del transportador) → 403.
    $this->actingAs($this->m->s->gestorUser)->postJson("{$this->base}/loaded-correction", $body)->assertForbidden();
    // De otra organización: no ve el recorrido → 403 "No tiene acceso".
    $this->actingAs(actorWithSeededRoles(['ADMINISTRADOR'], $this->m->s->generatorA->id))->postJson("{$this->base}/loaded-correction", $body)->assertForbidden();
    $this->actingAs(actorWithSeededRoles(['ADMINISTRADOR'], $this->m->s->generatorA->id))->getJson("{$this->base}/loaded-history")->assertForbidden();

    // Un ítem que no es de la parada, o la parada de descargue → 404.
    $other = TransportScheduleItem::query()->where('transport_schedule_id', $this->m->pickupB->transport_schedule_id)->firstOrFail();
    $this->actingAs($this->admin)->postJson("/api/admin/collection-routes/{$this->route->id}/stops/{$this->m->pickupA->id}/items/{$other->id}/loaded-correction", $body)->assertNotFound();
    $this->actingAs($this->admin)->postJson("/api/admin/collection-routes/{$this->route->id}/stops/{$this->m->unload->id}/items/{$this->scheduleItem->id}/loaded-correction", $body)->assertNotFound();

    $response = $this->actingAs($this->admin)->postJson("{$this->base}/loaded-correction", $body)->assertOk();

    expect(array_keys($response->json('data')))->toBe(['transport_schedule_item_id', 'loaded_kg'])
        ->and(WasteQuantityEvent::query()->where('source', 'MANUAL')->count())->toBe(1);
});

test('spec 028 revisión de seguridad: una parada de otro recorrido no se alcanza por la URL de un recorrido propio (IDOR) → 404', function () {
    $ownRoute = TransportRoute::factory()->create(['organization_id' => $this->route->organization_id]);
    $url = "/api/admin/collection-routes/{$ownRoute->id}/stops/{$this->m->pickupA->id}/items/{$this->scheduleItem->id}";

    $this->actingAs($this->admin)->postJson("{$url}/loaded-correction", ['value_kg' => '10', 'reason' => 'Ajuste.'])->assertNotFound();
    $this->actingAs($this->admin)->getJson("{$url}/loaded-history")->assertNotFound();
    expect(WasteQuantityEvent::query()->where('subject_id', $this->item->id)->where('source', 'MANUAL')->exists())->toBeFalse();
});

test('spec 028 B4: solo en una parada Recogida (o Descargada); can_correct_loaded en la vista del recorrido', function () {
    $pending = TransportScheduleItem::query()->where('transport_schedule_id', $this->m->pickupB->transport_schedule_id)->firstOrFail();

    $this->actingAs($this->admin)->postJson("/api/admin/collection-routes/{$this->route->id}/stops/{$this->m->pickupB->id}/items/{$pending->id}/loaded-correction", [
        'value_kg' => '10', 'reason' => 'Ajuste.',
    ])->assertUnprocessable()->assertJsonPath('code', 'STOP_NOT_COLLECTED');

    $items = fn ($actor) => collect($this->actingAs($actor)->getJson("/api/admin/collection-routes/{$this->route->id}")->assertOk()->json('collection_route.stops'))
        ->flatMap(fn (array $stop) => collect($stop['items'] ?? [])->map(fn (array $item) => [$stop['id'], $item['id'], $item['can_correct_loaded']]));

    expect($items($this->admin)->all())->toContain([$this->m->pickupA->id, $this->scheduleItem->id, true])
        ->and($items($this->admin)->filter(fn ($row) => $row[0] === $this->m->pickupB->id)->pluck(2)->unique()->values()->all())->toBe([false])
        ->and($items($this->m->s->gestorUser)->pluck(2)->unique()->values()->all())->toBe([false]);
});
