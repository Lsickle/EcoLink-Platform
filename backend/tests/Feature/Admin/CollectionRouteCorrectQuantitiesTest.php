<?php

use App\Models\ManifestLoad;
use App\Models\ManifestLoadDelivery;
use App\Models\TransportScheduleItem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ManifestLoadScenario;

// Spec 013 (US4-1 a US4-3, FR-011, FR-013, RN-195, research R2.4, P2–P5, T054).

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    Carbon::setTestNow('2026-11-12 15:00:00 UTC');
    $this->m = ManifestLoadScenario::make($this);
});

afterEach(fn () => Carbon::setTestNow());

function correctStop($test, $stop, array $quantities, array $body = [])
{
    $route = $test->m->route->fresh();

    return $test->actingAs($test->m->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/stops/{$stop->id}/correct-quantities", [
        'expected_version' => $route->version,
        'reason' => 'Pesaje en báscula de la sede corrigió el valor',
        'items' => $test->m->items($stop, $quantities),
        ...$body,
    ]);
}

test('US4-1: con un manifiesto SIGNED y sin confirm_void -> 422 CONFIRM_VOID_REQUIRED con el número', function () {
    $signed = $this->m->signBoth($this->m->collect($this->m->pickupA, [120]));

    correctStop($this, $this->m->pickupA, [115])->assertUnprocessable()
        ->assertJsonPath('code', 'CONFIRM_VOID_REQUIRED')
        ->assertJsonPath('errors.confirm_void.0', "Se anulará el manifiesto {$signed->manifest_number} (Firmado) y habrá que firmar uno nuevo.");

    expect($signed->fresh()->statusCode())->toBe('SIGNED');
});

test('US4-2: con la confirmación el anterior queda VOIDED (PDF intacto) y el nuevo GENERATED con 115 kg y el siguiente número', function () {
    $signed = $this->m->signBoth($this->m->collect($this->m->pickupA, [120]));
    $pdfHash = $signed->pdfFile->file_hash_sha256;
    $bytes = Storage::disk('manifests')->get($signed->pdfFile->storage_path);

    $response = correctStop($this, $this->m->pickupA, [115], ['confirm_void' => true])->assertOk();

    $voided = $signed->fresh();
    $replacement = ManifestLoad::query()->findOrFail($response->json('manifest_load.id'));

    expect($voided->statusCode())->toBe('VOIDED')
        ->and($voided->is_active)->toBeFalse()
        ->and($voided->void_reason)->toBe('Pesaje en báscula de la sede corrigió el valor')
        ->and($voided->voided_at)->not->toBeNull()
        ->and($voided->voided_by)->toBe($this->m->s->gestorUser->id)
        ->and($voided->replaced_by_manifest_load_id)->toBe($replacement->id)
        ->and($voided->pdfFile->file_hash_sha256)->toBe($pdfHash)
        ->and(Storage::disk('manifests')->get($voided->pdfFile->storage_path))->toBe($bytes)
        ->and($voided->retention_until->toDateString())->toBe('2031-11-12')
        ->and($replacement->statusCode())->toBe('GENERATED')
        ->and((float) $replacement->items()->sole()->declared_quantity)->toBe(115.0)
        ->and($replacement->manifest_number)->toBe('MAN-2026-000002')
        ->and((float) TransportScheduleItem::query()->where('transport_schedule_id', $this->m->pickupA->transport_schedule_id)->sole()->actual_quantity)->toBe(115.0);

    expect($response->json('voided_manifest_load'))->toBe(['id' => $voided->id, 'manifest_number' => $voided->manifest_number])
        ->and($response->json('collection_route.stops.0.manifest_load.id'))->toBe($replacement->id);
});

test('P3: GENERATED sin firmas se anula y se reemplaza sin pedir confirmación; PARTIALLY_SIGNED la pide', function () {
    $generated = $this->m->collect($this->m->pickupA, [120]);
    correctStop($this, $this->m->pickupA, [110])->assertOk();
    expect($generated->fresh()->statusCode())->toBe('VOIDED')
        ->and($generated->fresh()->retention_until->toDateString())->toBe('2031-11-12');

    $current = $this->m->manifestFor($this->m->pickupA);
    $this->m->signAsRepresentative($current)->assertOk();
    correctStop($this, $this->m->pickupA, [100])->assertUnprocessable()->assertJsonPath('code', 'CONFIRM_VOID_REQUIRED');
});

test('FR-011: el motivo es obligatorio', function () {
    $this->m->collect($this->m->pickupA);

    correctStop($this, $this->m->pickupA, [100], ['reason' => ''])->assertUnprocessable()->assertJsonValidationErrors('reason');
});

test('P4: parada PENDING o NOT_COLLECTED, o descargue ya UNLOADED -> 422', function () {
    correctStop($this, $this->m->pickupA, [100])->assertUnprocessable()->assertJsonValidationErrors('stop');

    // Los ítems se arman ANTES de "No recogido" (después quedan inactivos): así
    // el 422 sale del guard de la parada y no de `items` vacío.
    $itemsB = $this->m->items($this->m->pickupB, [1, 1]);
    // Spec 014 (FR-006, T023): primero la llegada.
    ManifestLoadScenario::ensureArrived($this, $this->m->pickupB, $this->m->s->gestorUser);
    $route = $this->m->route->fresh();
    $this->actingAs($this->m->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/stops/{$this->m->pickupB->id}/not-collected", ['expected_version' => $route->version, 'reason' => 'Cerrado.'])->assertOk();
    $route = $this->m->route->fresh();
    $this->actingAs($this->m->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/stops/{$this->m->pickupB->id}/correct-quantities", [
        'expected_version' => $route->version, 'reason' => 'Corrección', 'items' => $itemsB,
    ])->assertUnprocessable()->assertJsonValidationErrors('stop')->assertJsonMissingValidationErrors('items');

    $this->m->signBoth($this->m->collect($this->m->pickupA));
    // Spec 014 (FR-006, T023): primero la llegada.
    ManifestLoadScenario::ensureArrived($this, $this->m->unload, $this->m->s->gestorUser);
    $route = $this->m->route->fresh();
    $this->actingAs($this->m->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/stops/{$this->m->unload->id}/unload", ['expected_version' => $route->version])->assertOk();

    correctStop($this, $this->m->pickupA, [100], ['confirm_void' => true])->assertUnprocessable()->assertJsonValidationErrors('stop');
});

test('R8: expected_version viejo -> 409', function () {
    $this->m->collect($this->m->pickupA);
    $route = $this->m->route->fresh();

    $this->actingAs($this->m->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/stops/{$this->m->pickupA->id}/correct-quantities", [
        'expected_version' => 1, 'reason' => 'x x x', 'items' => $this->m->items($this->m->pickupA, [100]),
    ])->assertStatus(409);
});

test('US4-3: después de corregir, "Descargado" vuelve a bloquearse; el anulado no se reenvía', function () {
    $this->m->signBoth($this->m->collect($this->m->pickupA, [120]));
    // Spec 014 (FR-006, T023): primero la llegada.
    ManifestLoadScenario::ensureArrived($this, $this->m->pickupB, $this->m->s->gestorUser);
    $route = $this->m->route->fresh();
    $this->actingAs($this->m->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/stops/{$this->m->pickupB->id}/not-collected", ['expected_version' => $route->version, 'reason' => 'Cerrado.'])->assertOk();
    $deliveries = ManifestLoadDelivery::query()->count();

    correctStop($this, $this->m->pickupA, [115], ['confirm_void' => true])->assertOk();

    // Spec 014 (FR-006, T023): primero la llegada.
    ManifestLoadScenario::ensureArrived($this, $this->m->unload, $this->m->s->gestorUser);
    $route = $this->m->route->fresh();
    $this->actingAs($this->m->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/stops/{$this->m->unload->id}/unload", ['expected_version' => $route->version])
        ->assertUnprocessable()->assertJsonValidationErrors('manifests');

    expect(ManifestLoadDelivery::query()->count())->toBe($deliveries);
});

test('403 a quien no programa', function () {
    $this->m->collect($this->m->pickupA);
    $route = $this->m->route->fresh();

    $this->actingAs($this->m->s->generatorAUser)->postJson("/api/admin/collection-routes/{$route->id}/stops/{$this->m->pickupA->id}/correct-quantities", [
        'expected_version' => $route->version, 'reason' => 'x x x', 'items' => $this->m->items($this->m->pickupA, [100]),
    ])->assertForbidden();
});
