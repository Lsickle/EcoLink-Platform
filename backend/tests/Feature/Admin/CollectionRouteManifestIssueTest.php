<?php

use App\Models\ManifestLoad;
use App\Models\TransportSchedule;
use App\Models\TransportScheduleItem;
use App\Services\ManifestLoadCanonical;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Support\ManifestLoadScenario;

// Spec 013 (US1, FR-001, FR-002, research R2.1, P1, P5, T035): "Recogido"
// genera el manifiesto con las cantidades reales.

beforeEach(function () {
    Notification::fake();
    Carbon::setTestNow('2026-11-12 15:00:00 UTC');
    $this->m = ManifestLoadScenario::make($this);
});

afterEach(fn () => Carbon::setTestNow());

test('FR-001: Recogido con 120 kg genera el manifiesto GENERATED con lo real, la parada y la instantánea', function () {
    $response = $this->m->collectResponse($this->m->pickupA, [120])->assertOk();
    $manifest = $this->m->manifestFor($this->m->pickupA);
    $item = $manifest->items()->sole();
    $stop = $this->m->pickupA->fresh();

    expect($manifest->statusCode())->toBe('GENERATED')
        ->and((float) $item->declared_quantity)->toBe(120.0)
        ->and($item->unit_of_measure)->toBe('KG')
        ->and((float) $item->actual_weight_kg)->toBe(120.0)
        ->and($manifest->transport_route_stop_id)->toBe($stop->id)
        ->and($manifest->collected_at?->toJSON())->toBe($stop->executed_at->toJSON())
        ->and($manifest->generator_signer_person_id)->toBeNull()
        ->and($manifest->carrier_organization_id)->toBe($this->m->s->gestor->id)
        ->and($manifest->vehicle_id)->toBe($this->m->s->vehicle->id)
        ->and($manifest->transport_personnel_id)->toBe($this->m->s->driver->id)
        ->and($manifest->template_version)->toBe('v3')
        ->and($manifest->content_snapshot['lines'][0]['quantity'])->toBe('120.000')
        ->and($manifest->content_hash)->toBe(ManifestLoadCanonical::contentHash($manifest->content_snapshot))
        ->and($manifest->version)->toBe(1);

    expect($response->json('collection_route.stops.0.manifest_load'))->toMatchArray([
        'id' => $manifest->id, 'manifest_number' => $manifest->manifest_number, 'signatures_done' => 0,
    ])->and($response->json('collection_route.stops.0.manifest_load.status.code'))->toBe('GENERATED');
});

test('edge case: con dos residuos y uno en 0 sale una sola línea; todos en 0 -> 422 "márquela No recogido"', function () {
    $this->m->collectResponse($this->m->pickupB, [0, 0])->assertUnprocessable()
        ->assertJsonValidationErrors('items')
        ->assertJsonPath('errors.items.0', 'Si no se recogió nada, márquela No recogido.');

    expect(ManifestLoad::query()->count())->toBe(0)
        ->and(TransportSchedule::query()->find($this->m->pickupB->transport_schedule_id)->transportStatus->code)->toBe('EJEC');

    $manifest = $this->m->collect($this->m->pickupB, [30, 0]);

    expect($manifest->items()->count())->toBe(1)
        ->and($manifest->content_snapshot['lines'])->toHaveCount(1);
});

test('hallazgo 2: un ADMINISTRADOR sin LOGÍSTICA también lo genera', function () {
    $admin = actorWithSeededRoles(['ADMINISTRADOR'], $this->m->s->gestor->id);

    expect($this->m->collect($this->m->pickupA, 1.0, $admin)->statusCode())->toBe('GENERATED');
});

test('si el emisor falla, collect se revierte por completo y el número no se consume (P5)', function () {
    ManifestLoad::created(fn () => throw new RuntimeException('falla simulada del emisor'));
    $this->withoutExceptionHandling();

    expect(fn () => $this->m->collectResponse($this->m->pickupA, [120]))->toThrow(RuntimeException::class);

    expect(ManifestLoad::query()->count())->toBe(0)
        ->and($this->m->pickupA->fresh()->execution_status)->toBe('PENDING')
        ->and(TransportScheduleItem::query()->where('transport_schedule_id', $this->m->pickupA->transport_schedule_id)->value('actual_quantity'))->toBeNull()
        ->and(DB::table('document_sequences')->where('organization_id', $this->m->s->gestor->id)->value('last_value'))->toBeNull();
});

test('P1: en la cadena la instantánea no lleva la planta; en el flujo directo sí', function () {
    $direct = $this->m->collect($this->m->pickupA);
    expect($direct->content_snapshot['plant_masked'])->toBeFalse()
        ->and($direct->content_snapshot['destination_plant']['name'])->toBe('Planta Mosquera');

    $this->m->withChainFlow();
    $chain = $this->m->collect($this->m->pickupC);

    expect($chain->content_snapshot['plant_masked'])->toBeTrue()
        ->and($chain->content_snapshot['destination_plant'])->toBeNull()
        ->and(json_encode($chain->content_snapshot))->not->toContain('Planta Mosquera');
});

test('P5: el número es consecutivo por transportador y año', function () {
    $first = $this->m->collect($this->m->pickupA);
    $second = $this->m->collect($this->m->pickupB);
    $this->m->withChainFlow();
    $subgestor = $this->m->collect($this->m->pickupC);

    expect($first->manifest_number)->toBe('MAN-2026-000001')
        ->and($second->manifest_number)->toBe('MAN-2026-000002')
        ->and($subgestor->manifest_number)->toBe('MAN-2026-000001');
});
