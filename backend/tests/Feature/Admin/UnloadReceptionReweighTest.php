<?php

use App\Models\ManifestUnload;
use App\Models\ManifestUnloadSignature;
use App\Models\TransportRouteStop;
use App\Models\UnloadReception;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\UnloadReceptionScenario;

// Spec 015 (T029, aclaración 15): mientras el manifiesto de descargue no tenga
// las dos firmas, la planta vuelve a pesar con motivo. El MDE vigente se anula
// (VOIDED, motivo, usuario, enlace al nuevo) y se genera otro con el siguiente
// número; las firmas del anulado se conservan. Firmado, ya no se corrige
// (cualquier diferencia va a conciliación).

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    Storage::fake(config('filesystems.default'));
    $this->r = UnloadReceptionScenario::make($this);
    $this->m = $this->r->m;
    $this->s = $this->m->s;
    $this->r->setTolerance($this->s->gestor, '2.00');
    $this->r->loadOnlyA(100);
    $this->r->declare($this->m->unload)->assertOk();
    $this->reception = $this->r->receptionFor($this->m->unload);
});

function urrReweigh($test, array|float $received, ?string $reason = 'Báscula descalibrada', ?\App\Models\User $actor = null, ?int $expectedVersion = null)
{
    $reception = $test->reception->fresh();
    $payload = [
        'expected_version' => $expectedVersion ?? $reception->version,
        'groups' => $reception->groups()->orderBy('id')->get()->map(fn ($group) => [
            'id' => $group->id,
            'received_weight_kg' => is_array($received) ? $received[$group->id] : $received,
        ])->all(),
    ];

    if ($reason !== null) {
        $payload['reason'] = $reason;
    }

    return $test->actingAs($actor ?? $test->r->plantUser())->postJson("/api/admin/unload-receptions/{$reception->id}/reweigh", $payload);
}

test('aclaración 15: con el MDE Generado, volver a pesar anula el MDE y genera otro con el siguiente número y las diferencias nuevas', function () {
    $this->r->weigh($this->reception, 1.05)->assertOk()->assertJsonPath('reception.requires_conciliation', true);
    $old = $this->reception->fresh()->manifestUnload()->firstOrFail();
    $plant = $this->r->plantUser();

    $response = urrReweigh($this, 101.0)->assertOk()
        ->assertJsonPath('reception.status', 'WEIGHED')
        ->assertJsonPath('reception.requires_conciliation', false)
        ->assertJsonPath('reception.groups.0.received_weight_kg', '101.000')
        ->assertJsonPath('reception.groups.0.discrepancy_percentage', '1.00')
        ->assertJsonPath('reception.manifest_unload.status.code', 'GENERATED');

    $old->refresh();
    $new = ManifestUnload::query()->findOrFail($response->json('reception.manifest_unload.id'));
    [$prefix, $year, $number] = explode('-', $old->manifest_number);

    expect($new->id)->not->toBe($old->id)
        ->and($new->manifest_number)->toBe(sprintf('%s-%s-%06d', $prefix, $year, (int) $number + 1))
        ->and($new->is_active)->toBeTrue()
        ->and($new->content_snapshot['groups'][0]['received_weight_kg'])->toBe('101.000')
        ->and($old->manifestStatus->code)->toBe('VOIDED')
        ->and($old->is_active)->toBeFalse()
        ->and($old->void_reason)->toBe('Báscula descalibrada')
        ->and($old->voided_by)->toBe($plant->id)
        ->and($old->voided_at)->not->toBeNull()
        ->and($old->replaced_by_manifest_unload_id)->toBe($new->id)
        ->and($old->retention_until)->not->toBeNull()
        ->and($this->reception->fresh()->manifest_unload_id)->toBe($new->id);

    // El anulado se ve con su anulación y su reemplazo.
    $this->actingAs($plant)->getJson("/api/admin/manifest-unloads/{$old->id}")->assertOk()
        ->assertJsonPath('manifest_unload.status.code', 'VOIDED')
        ->assertJsonPath('manifest_unload.void.reason', 'Báscula descalibrada')
        ->assertJsonPath('manifest_unload.replaced_by.id', $new->id);
});

test('aclaración 15: con el MDE Parcialmente firmado, la firma del anulado se conserva y el nuevo se firma desde cero hasta cerrar', function () {
    $this->r->weigh($this->reception)->assertOk();
    $this->r->signAsReceiver($this->reception)->assertOk();
    $old = $this->reception->fresh()->manifestUnload()->firstOrFail();

    urrReweigh($this, 99.5)->assertOk()->assertJsonPath('reception.manifest_unload.status.code', 'GENERATED');

    $new = $this->reception->fresh()->manifestUnload()->firstOrFail();
    expect(ManifestUnloadSignature::query()->where('manifest_unload_id', $old->id)->count())->toBe(1)
        ->and(ManifestUnloadSignature::query()->where('manifest_unload_id', $new->id)->count())->toBe(0)
        ->and($old->fresh()->manifestStatus->code)->toBe('VOIDED');

    // El anulado ya no se firma.
    $this->actingAs($this->s->driverUser)->postJson("/api/admin/manifest-unloads/{$old->id}/signatures", [
        'role' => 'CARRIER', 'signature_png' => \Tests\Support\ManifestLoadScenario::signaturePng(), 'expected_version' => $old->fresh()->version,
    ])->assertStatus(422);

    $this->r->signAsReceiver($this->reception)->assertOk();
    $this->r->signAsCarrier($this->reception)->assertOk()->assertJsonPath('manifest_unload.status.code', 'SIGNED');

    expect($this->reception->fresh()->status)->toBe(UnloadReception::STATUS_CLOSED)
        ->and($this->m->unload->fresh()->execution_status)->toBe(TransportRouteStop::STATUS_UNLOADED);
});

test('aclaración 15: firmado por las dos partes ya no se corrige (422 MANIFEST_SIGNED)', function () {
    $this->r->weigh($this->reception)->assertOk();
    $this->r->signAsReceiver($this->reception)->assertOk();
    $this->r->signAsCarrier($this->reception)->assertOk();

    urrReweigh($this, 99.0)->assertUnprocessable()->assertJsonPath('code', 'MANIFEST_SIGNED');
});

test('aclaración 15: sin pesar todavía -> 422 RECEPTION_NOT_WEIGHED; sin motivo -> 422; versión vieja -> 409', function () {
    urrReweigh($this, 99.0)->assertUnprocessable()->assertJsonPath('code', 'RECEPTION_NOT_WEIGHED');

    $this->r->weigh($this->reception)->assertOk();

    urrReweigh($this, 99.0, null)->assertUnprocessable()->assertJsonValidationErrors('reason');
    urrReweigh($this, 99.0, '   ')->assertUnprocessable()->assertJsonValidationErrors('reason');
    urrReweigh($this, 99.0, 'x', null, 1)->assertConflict();

    expect(ManifestUnload::query()->where('transport_route_stop_id', $this->m->unload->id)->count())->toBe(1);
});

test('aclaración 15: solo la planta receptora corrige; el transportador, otra organización y el staff -> 403', function () {
    $this->r->weigh($this->reception)->assertOk();

    foreach ([$this->s->driverUser, $this->s->gestorUser, $this->r->plantUser($this->s->subgestor->id), $this->s->staffUser()] as $actor) {
        urrReweigh($this, 99.0, 'x', $actor)->assertForbidden();
    }

    expect($this->reception->fresh()->manifestUnload()->firstOrFail()->manifestStatus->code)->toBe('GENERATED');
});
