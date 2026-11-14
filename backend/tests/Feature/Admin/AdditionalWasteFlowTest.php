<?php

use App\Models\TransportScheduleItem;
use App\Models\UnloadReception;
use App\Models\UnloadRequestItem;
use App\Models\WasteServiceRequestItem;
use App\Services\ManifestLoadPdfRenderer;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\Support\AdditionalWaste;
use Tests\Support\ManifestLoadScenario;
use Tests\Support\PdfText;
use Tests\Support\UnloadReceptionScenario;

// Spec 014 (US5, T041, T047, FR-033, FR-034, FR-036): el residuo agregado en
// el punto se carga con su peso real, entra al manifiesto con su marca, se
// descarga con su peso y el Generador lo ve en su solicitud.

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    Carbon::setTestNow('2026-11-12 15:00:00 UTC');
    $this->m = ManifestLoadScenario::make($this);
    $this->s = $this->m->s;
    $this->approval = AdditionalWaste::approval($this->s, $this->s->generatorA);
    AdditionalWaste::add($this, $this->s->gestorUser, $this->m->pickupA, $this->approval->id, $this->m->unload->id)->assertCreated();
    $this->added = WasteServiceRequestItem::query()->where('waste_treatment_approval_id', $this->approval->id)->sole();
    $this->addedScheduleItem = TransportScheduleItem::query()->where('waste_service_request_item_id', $this->added->id)->sole();
    $this->original = TransportScheduleItem::query()->where('transport_schedule_id', $this->m->pickupA->transport_schedule_id)->whereKeyNot($this->addedScheduleItem->id)->sole();
});

afterEach(fn () => Carbon::setTestNow());

/** @return list<array{transport_schedule_item_id: int, actual_quantity: float}> */
function awfItems($test, float $original, ?float $added): array
{
    return array_values(array_filter([
        ['transport_schedule_item_id' => $test->original->id, 'actual_quantity' => $original],
        $added === null ? null : ['transport_schedule_item_id' => $test->addedScheduleItem->id, 'actual_quantity' => $added],
    ]));
}

function awfCollect($test, array $items)
{
    ManifestLoadScenario::ensureArrived($test, $test->m->pickupA, $test->s->gestorUser);
    $route = $test->m->route->fresh();

    return $test->actingAs($test->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/stops/{$test->m->pickupA->id}/collect", [
        'expected_version' => $route->version, 'items' => $items,
    ]);
}

test('FR-033: Recogido exige la cantidad real del residuo agregado', function () {
    awfCollect($this, awfItems($this, 120, null))->assertUnprocessable()->assertJsonValidationErrors('items');

    awfCollect($this, awfItems($this, 120, 35))->assertOk();

    expect((float) $this->addedScheduleItem->fresh()->actual_quantity)->toBe(35.0)
        ->and((float) $this->addedScheduleItem->fresh()->actual_weight_kg)->toBe(35.0);
});

test('FR-033: el manifiesto trae la línea con added_on_site en la instantánea y la marca en el PDF', function () {
    awfCollect($this, awfItems($this, 120, 35))->assertOk();
    $manifest = $this->m->manifestFor($this->m->pickupA);

    $lines = collect($manifest->content_snapshot['lines']);
    $addedLine = $lines->firstWhere('waste.name', $this->approval->waste->name);
    $otherLine = $lines->first(fn (array $line) => $line['waste']['name'] !== $this->approval->waste->name);

    expect($lines)->toHaveCount(2)
        ->and($addedLine['added_on_site'])->toBeTrue()
        ->and($otherLine)->not->toHaveKey('added_on_site');

    $show = $this->actingAs($this->s->gestorUser)->getJson("/api/admin/manifest-loads/{$manifest->id}")->assertOk();
    expect(collect($show->json('manifest_load.items'))->pluck('added_on_site')->sort()->values()->all())->toBe([false, true]);

    $signed = $this->m->signBoth($manifest);
    $pdf = $this->actingAs($this->s->gestorUser)->get("/api/admin/manifest-loads/{$signed->id}/pdf")->assertOk()->getContent();
    $text = PdfText::extract($pdf);
    if ($text !== null) {
        expect($text)->toContain('Incluido en sitio a solicitud del Generador');
    }

    $html = ManifestLoadPdfRenderer::renderHtml($manifest->content_snapshot, [], str_repeat('a', 64));
    expect(substr_count($html, 'Incluido en sitio a solicitud del Generador'))->toBe(1);
});

test('FR-033 / edge case: con cantidad 0 el residuo agregado no entra al manifiesto', function () {
    awfCollect($this, awfItems($this, 120, 0))->assertOk();

    $lines = $this->m->manifestFor($this->m->pickupA)->content_snapshot['lines'];

    expect($lines)->toHaveCount(1)
        ->and($lines[0])->not->toHaveKey('added_on_site');
});

test('FR-034: al descargar, el peso real del residuo agregado queda en su línea de la Solicitud de Descargue', function () {
    awfCollect($this, awfItems($this, 120, 35))->assertOk();
    ManifestLoadScenario::signCollected($this, $this->m->pickupA, $this->s->gestorUser);
    ManifestLoadScenario::departAll($this, $this->s->gestorUser, $this->m->pickupA);
    $this->m->collect($this->m->pickupB);
    ManifestLoadScenario::signCollected($this, $this->m->pickupB, $this->s->gestorUser);
    ManifestLoadScenario::departAll($this, $this->s->gestorUser, $this->m->pickupB);
    // Spec 015 (FR-016, T012): el descargue se cierra en la recepción del punto.
    UnloadReceptionScenario::unload($this, $this->m->unload, $this->s->gestorUser);

    $line = UnloadRequestItem::query()->where('transport_schedule_item_id', $this->addedScheduleItem->id)->sole();
    expect((float) $line->requested_quantity)->toBe(35.0)
        ->and($line->is_active)->toBeTrue();
});

test('T047: si un ítem activo del descargue no tiene línea en la Solicitud de Descargue, el cierre del descargue responde 422 en vez de saltarlo', function () {
    awfCollect($this, awfItems($this, 120, 35))->assertOk();
    ManifestLoadScenario::signCollected($this, $this->m->pickupA, $this->s->gestorUser);
    ManifestLoadScenario::departAll($this, $this->s->gestorUser, $this->m->pickupA);
    ManifestLoadScenario::ensureArrived($this, $this->m->pickupB, $this->s->gestorUser);
    $route = $this->m->route->fresh();
    $this->actingAs($this->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/stops/{$this->m->pickupB->id}/not-collected", [
        'expected_version' => $route->version,
        'reason' => 'Sin residuos.',
    ])->assertOk();
    ManifestLoadScenario::departAll($this, $this->s->gestorUser, $this->m->pickupB);
    ManifestLoadScenario::ensureArrived($this, $this->m->unload, $this->s->gestorUser);
    UnloadRequestItem::query()->where('transport_schedule_item_id', $this->addedScheduleItem->id)->forceDelete();

    // Spec 015 (FR-016, T012): el cierre común de la recepción conserva el 422 de la T047.
    expect(fn () => UnloadReceptionScenario::closeViaService($this, $this->m->unload, $this->s->gestorUser))
        ->toThrow(ValidationException::class, $this->approval->waste->name);

    expect($this->m->unload->fresh()->execution_status)->toBe('PENDING')
        ->and(UnloadReception::query()->where('transport_route_stop_id', $this->m->unload->id)->sole()->status)->toBe('OPEN');
});

test('FR-036: el Generador ve el residuo agregado en su solicitud con la marca de inclusión', function () {
    $show = $this->actingAs($this->s->generatorAUser)->getJson("/api/admin/service-requests/{$this->s->requestA->id}")->assertOk();
    $items = collect($show->json('service_request.items'))->keyBy('id');

    expect($items[$this->added->id]['added_on_site'])->toBe([
        'at' => '2026-11-12T15:00:00.000000Z',
        'by' => ['name' => $this->s->gestorUser->person?->full_name ?? $this->s->gestorUser->username],
    ])
        ->and($items[$this->added->id]['withdrawn'])->toBeNull()
        ->and($items->except($this->added->id)->pluck('added_on_site')->all())->toBe([null])
        ->and($items[$this->added->id])->not->toHaveKeys(['added_on_site_by', 'withdrawn_by', 'added_on_site_stop_id']);
});

test('contracts §3: las líneas de la Solicitud de Descargue llevan added_on_site', function () {
    $unloadRequestId = $this->m->unload->fresh()->unload_request_id;

    $lines = collect($this->actingAs($this->s->gestorUser)->getJson("/api/admin/unload-requests/{$unloadRequestId}")->assertOk()->json('unload_request.items'))
        ->keyBy('transport_schedule_item_id');
    expect($lines[$this->addedScheduleItem->id]['added_on_site'])->toBeTrue()
        ->and($lines[$this->original->id]['added_on_site'])->toBeFalse();

    $generatorLines = collect($this->actingAs($this->s->generatorAUser)->getJson("/api/admin/unload-requests/{$unloadRequestId}")->assertOk()->json('unload_request.items'));
    expect($generatorLines->pluck('added_on_site')->sort()->values()->all())->toBe([false, true]);
});
