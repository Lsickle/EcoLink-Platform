<?php

use App\Models\SecurityLog;
use App\Models\WasteQuantityEvent;
use App\Services\Quantities\WasteQuantityLedger;
use Tests\Support\GroupedLotScenario as G;

// Spec 028 (T014; contracts §5; FR-019, FR-023 a FR-025; Clarification 14;
// US7-7, US7-8; SC-005, SC-006): el detalle de la solicitud trae el resumen
// de cantidades de cada residuo con las reglas de visibilidad de cada parte;
// la corrección a mano (inicial, cargada, descargada, conciliada) es del
// Administrador de la organización responsable de la etapa o del staff, con
// motivo; el historial muestra cada cambio con su origen.

beforeEach(function () {
    $this->g = G::make($this);
    WasteQuantityLedger::onReceptionClosed($this->g->reception->fresh());
    $this->itemA = $this->g->items['A'];
    $this->requestA = $this->g->requests['A'];
});

function s28Item($test, $actor, $request, $item): ?array
{
    return collect($test->actingAs($actor)->getJson("/api/admin/service-requests/{$request->id}")->assertOk()->json('service_request.items'))->firstWhere('id', $item->id);
}

function s28Correct($test, $actor, $item, array $body)
{
    return $test->actingAs($actor)->postJson("/api/admin/service-request-items/{$item->id}/quantity-corrections", $body);
}

function s28History($test, $actor, $item)
{
    return $test->actingAs($actor)->getJson("/api/admin/service-request-items/{$item->id}/quantity-history");
}

test('spec 028 FR-019 FR-025 contracts §5: el generador ve todas las etapas de su residuo y puede corregir la inicial', function () {
    $item = s28Item($this, $this->g->c->generatorAdmin, $this->requestA, $this->itemA);

    expect($item['quantities'])->toBe([
        'initial_kg' => null, 'loaded_kg' => null, 'unloaded_kg' => '690.000', 'conciliated_kg' => '690.000',
        'distributed_kg' => null, 'treated_kg' => null, 'certified_kg' => null,
    ])
        ->and($item['can_correct'])->toBe(['INITIAL'])
        ->and($item)->not->toHaveKey('loaded_kg')
        ->and($item)->not->toHaveKey('initial_kg');
});

test('spec 028 FR-025: el gestor ve desde la descargada de lo recibido por él; el Subgestor transportador corrige la cargada', function () {
    $gestorView = s28Item($this, $this->g->c->gestorAdmin, $this->requestA, $this->itemA);
    $subgestorView = s28Item($this, $this->g->c->subgestorAdmin, $this->requestA, $this->itemA);

    expect(array_keys($gestorView['quantities']))->toBe(['unloaded_kg', 'conciliated_kg', 'distributed_kg', 'treated_kg', 'certified_kg'])
        ->and($gestorView['can_correct'])->toBe(['UNLOADED', 'CONCILIATED'])
        ->and(array_keys($subgestorView['quantities']))->toHaveCount(7)
        ->and($subgestorView['can_correct'])->toBe(['LOADED']);
});

test('spec 028 FR-024 US7-7 FR-017: el Administrador del transportador corrige la cargada con motivo; queda en el historial', function () {
    $response = s28Correct($this, $this->g->c->subgestorAdmin, $this->itemA, ['stage' => 'LOADED', 'value_kg' => '688.5', 'reason' => 'Báscula del vehículo descalibrada.'])
        ->assertOk();

    expect($response->json('data.quantities.loaded_kg'))->toBe('688.500');

    $event = WasteQuantityEvent::query()->where('subject_type', 'REQUEST_ITEM')->where('subject_id', $this->itemA->id)->where('source', 'MANUAL')->sole();

    expect([$event->stage, $event->old_kg, $event->new_kg, $event->reason, $event->user_id])
        ->toBe(['LOADED', null, '688.500', 'Báscula del vehículo descalibrada.', $this->g->c->subgestorAdmin->id])
        ->and(SecurityLog::query()->where('event_type', 'WASTE_QUANTITY_CORRECTED')->sole()->metadata)->not->toHaveKey('reason');

    // No toca manifiestos ni grupos (edge case): la descargada del grupo sigue igual.
    expect($this->g->group->fresh()->received_weight_kg)->toBe('1500.000');

    // El staff también corrige; el gestor corrige descargada y conciliada.
    s28Correct($this, $this->g->c->staff, $this->itemA, ['stage' => 'INITIAL', 'value_kg' => '700', 'reason' => 'Dato del generador.'])->assertOk();
    s28Correct($this, $this->g->c->gestorAdmin, $this->itemA, ['stage' => 'CONCILIATED', 'value_kg' => '691', 'reason' => 'Ajuste.'])
        ->assertOk()->assertJsonPath('data.quantities.conciliated_kg', '691.000');
});

test('spec 028 FR-024 Clarification 14 US7-8: distribuida, tratada y certificada no se corrigen; motivo obligatorio; quién puede', function () {
    $body = ['stage' => 'LOADED', 'value_kg' => '10', 'reason' => 'x'];

    foreach (['DISTRIBUTED', 'TREATED', 'CERTIFIED'] as $stage) {
        s28Correct($this, $this->g->c->staff, $this->itemA, [...$body, 'stage' => $stage])
            ->assertUnprocessable()->assertJsonPath('code', 'STAGE_NOT_CORRECTABLE');
    }

    s28Correct($this, $this->g->c->subgestorAdmin, $this->itemA, [...$body, 'reason' => '   '])->assertUnprocessable()->assertJsonPath('code', 'REASON_REQUIRED');
    s28Correct($this, $this->g->c->subgestorAdmin, $this->itemA, [...$body, 'value_kg' => '-1'])->assertUnprocessable()->assertJsonValidationErrors('value_kg');
    s28Correct($this, $this->g->c->subgestorAdmin, $this->itemA, [...$body, 'value_kg' => '1.2345'])->assertUnprocessable()->assertJsonValidationErrors('value_kg');
    s28Correct($this, $this->g->c->subgestorAdmin, $this->itemA, [...$body, 'stage' => 'OTRA'])->assertUnprocessable()->assertJsonValidationErrors('stage');

    // Responsable de la etapa: el generador no corrige la cargada; sin el permiso, 403; quien no ve el residuo, 404.
    s28Correct($this, $this->g->c->generatorAdmin, $this->itemA, $body)->assertForbidden();
    s28Correct($this, $this->g->c->generatorOperations, $this->itemA, $body)->assertForbidden();
    s28Correct($this, $this->g->c->gestor2Admin, $this->itemA, $body)->assertNotFound();
    s28Correct($this, $this->g->c->generator2Admin, $this->itemA, $body)->assertNotFound();
    $this->actingAs($this->g->c->staff)->postJson('/api/admin/service-request-items/99999999/quantity-corrections', $body)->assertNotFound();

    expect(WasteQuantityEvent::query()->where('source', 'MANUAL')->count())->toBe(0);
});

test('spec 028 FR-023 FR-025 SC-005 SC-006: el historial por residuo con las reglas de visibilidad de cada parte', function () {
    s28Correct($this, $this->g->c->subgestorAdmin, $this->itemA, ['stage' => 'LOADED', 'value_kg' => '688.5', 'reason' => 'Báscula.'])->assertOk();

    $generator = collect(s28History($this, $this->g->c->generatorAdmin, $this->itemA)->assertOk()->json('data'));
    $subgestor = collect(s28History($this, $this->g->c->subgestorAdmin, $this->itemA)->assertOk()->json('data'));
    $gestor = collect(s28History($this, $this->g->c->gestorAdmin, $this->itemA)->assertOk()->json('data'));

    $manual = $generator->firstWhere('source', 'MANUAL');

    expect($manual)->toMatchArray(['stage' => 'LOADED', 'old_kg' => null, 'new_kg' => '688.500', 'reason' => 'Báscula.', 'user' => null])
        ->and(array_keys($manual))->toBe(['stage', 'old_kg', 'new_kg', 'source', 'reason', 'user', 'user_hidden', 'created_at'])
        ->and($subgestor->firstWhere('source', 'MANUAL')['user'])->toBe(['name' => $this->g->c->subgestorAdmin->person?->full_name ?? $this->g->c->subgestorAdmin->username])
        ->and($generator->pluck('stage')->unique()->sort()->values()->all())->toBe(['CONCILIATED', 'LOADED', 'UNLOADED'])
        ->and($gestor->pluck('stage')->unique()->sort()->values()->all())->toBe(['CONCILIATED', 'UNLOADED']);

    // Otro generador del mismo agrupado no ve el residuo (SC-005).
    s28History($this, $this->g->c->generator2Admin, $this->itemA)->assertNotFound();
    s28History($this, $this->g->c->strangerAdmin, $this->itemA)->assertNotFound();
});

test('spec 028 contracts §5: el historial del lote recibido es para el gestor dueño y el staff', function () {
    $history = $this->actingAs($this->g->c->gestorOperations)->getJson("/api/admin/received-lots/{$this->g->lot->uuid}/quantity-history")->assertOk()->json('data');

    expect(collect($history)->pluck('stage')->all())->toBe(['UNLOADED', 'CONCILIATED'])
        ->and($history[0]['source'])->toBe('RECEPTION_CLOSE');

    $this->actingAs($this->g->c->staff)->getJson("/api/admin/received-lots/{$this->g->lot->uuid}/quantity-history")->assertOk();
    $this->actingAs($this->g->c->generatorAdmin)->getJson("/api/admin/received-lots/{$this->g->lot->uuid}/quantity-history")->assertNotFound();
    $this->actingAs($this->g->c->gestor2Admin)->getJson("/api/admin/received-lots/{$this->g->lot->uuid}/quantity-history")->assertNotFound();
    $this->actingAs($this->g->c->gestorOperations)->getJson('/api/admin/received-lots/no-uuid/quantity-history')->assertNotFound();
});
