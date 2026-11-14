<?php

use App\Models\File;
use App\Models\ManifestUnload;
use App\Models\ManifestUnloadSignature;
use App\Models\TransportRouteStop;
use App\Models\UnloadReception;
use App\Models\UnloadRequestItem;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ManifestLoadScenario;
use Tests\Support\UnloadReceptionScenario;

// Spec 015 (US2, T017, aclaración 6, FR-014, research R6, contracts §2): el
// manifiesto de descargue del recorrido lo firman en sitio primero quien
// recibe (OPERACIONES de la receptora, a su nombre) y luego el conductor o el
// auxiliar asignado (con su ficha y calidad). Con las dos: SIGNED, PDF
// inmutable con huella, recepción CLOSED y parada UNLOADED.

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    $this->r = UnloadReceptionScenario::make($this);
    $this->m = $this->r->m;
    $this->s = $this->m->s;
});

function umsWeighed($test): UnloadReception
{
    $test->r->loadOnlyA(100);
    $test->r->declare($test->m->unload)->assertOk();
    $reception = $test->r->receptionFor($test->m->unload);
    $test->r->weigh($reception)->assertOk();

    return $reception->fresh();
}

test('aclaración 6: RECEIVER a nombre de OPERACIONES y luego CARRIER del conductor -> SIGNED, PDF con huella, recepción CLOSED y parada UNLOADED', function () {
    $reception = umsWeighed($this);
    $plant = $this->r->plantUser();

    $this->r->signAsReceiver($reception)->assertOk()
        ->assertJsonPath('manifest_unload.status.code', 'PARTIALLY_SIGNED')
        ->assertJsonPath('manifest_unload.signatures.0.role', 'RECEIVER')
        ->assertJsonPath('manifest_unload.signatures.0.signer_name', $plant->person->full_name);

    $manifest = $reception->manifestUnload()->first();
    expect($manifest->receiver_person_id)->toBe($plant->person_id)
        ->and($manifest->receiver_signed_at)->not->toBeNull();

    $this->freezeSecond();
    $this->r->signAsCarrier($reception)->assertOk()
        ->assertJsonPath('manifest_unload.status.code', 'SIGNED')
        ->assertJsonPath('manifest_unload.signatures.1.role', 'CARRIER')
        ->assertJsonPath('manifest_unload.signatures.1.signer_capacity', 'CONDUCTOR')
        ->assertJsonPath('manifest_unload.has_pdf', true);

    $manifest->refresh();
    $carrier = ManifestUnloadSignature::query()->where('signer_role', 'CARRIER')->sole();
    $pdf = File::query()->findOrFail($manifest->pdf_file_id);
    $bytes = Storage::disk('manifests')->get($pdf->storage_path);

    expect($manifest->signed_at->toJSON())->toBe(now()->toJSON())
        ->and($manifest->retention_until->toDateString())->toBe(now()->setTimezone('America/Bogota')->addYears(5)->toDateString())
        ->and($manifest->document_hash)->toHaveLength(64)
        ->and($manifest->pdf_sha256)->toBe(hash('sha256', $bytes))
        ->and($bytes)->toStartWith('%PDF-')
        ->and($pdf->entity_type)->toBe('MANIFEST_UNLOAD')
        ->and($manifest->driver_signer_person_id)->toBe($this->s->driver->person_id)
        ->and($carrier->person_id)->toBe($this->s->driver->person_id)
        ->and($carrier->capture_mode)->toBe('ON_SITE')
        ->and($carrier->signed_content_hash)->toBe($manifest->content_hash)
        ->and($carrier->recorded_by)->toBe($this->s->driverUser->id)
        ->and($reception->fresh()->status)->toBe('CLOSED')
        ->and($reception->fresh()->closed_at)->not->toBeNull()
        ->and($this->m->unload->fresh()->execution_status)->toBe(TransportRouteStop::STATUS_UNLOADED);

    // R8: la UR toma lo recogido (applyActualsForUnload), como hacía "Descargado".
    expect(UnloadRequestItem::query()->where('unload_request_id', $reception->unload_request_id)->where('is_active', true)->value('requested_quantity'))->toBe('100.000');
});

test('aclaración 6: el auxiliar asignado firma como CARRIER con calidad AUXILIAR', function () {
    $reception = umsWeighed($this);
    $this->r->signAsReceiver($reception)->assertOk();

    $this->r->signAsCarrier($reception, $this->s->assistantUser)->assertOk()
        ->assertJsonPath('manifest_unload.signatures.1.signer_capacity', 'AUXILIAR');

    expect(ManifestUnloadSignature::query()->where('signer_role', 'CARRIER')->sole()->person_id)->toBe($this->s->assistant->person_id);
});

test('orden obligatorio: CARRIER antes que RECEIVER -> 422; un rol no firma dos veces -> 422', function () {
    $reception = umsWeighed($this);

    $this->r->signAsCarrier($reception)->assertUnprocessable()->assertJsonValidationErrors('role');

    $this->r->signAsReceiver($reception)->assertOk();
    $this->r->signAsReceiver($reception)->assertUnprocessable()->assertJsonValidationErrors('role');

    expect(ManifestUnloadSignature::query()->count())->toBe(1);
});

test('imagen validada con SignatureImageValidator; 409 si la versión no coincide; rol inválido -> 422', function () {
    $reception = umsWeighed($this);

    $this->r->signAsReceiver($reception, null, ['signature_png' => 'data:image/png;base64,AAAA'])->assertUnprocessable()->assertJsonValidationErrors('signature_png');
    $this->r->signAsReceiver($reception, null, ['expected_version' => 99])->assertStatus(409);
    $this->r->signAsReceiver($reception, null, ['role' => 'GENERATOR_REPRESENTATIVE'])->assertUnprocessable()->assertJsonValidationErrors('role');

    expect(ManifestUnloadSignature::query()->count())->toBe(0)
        ->and(File::query()->where('entity_type', 'MANIFEST_UNLOAD')->count())->toBe(0);
});

test('RECEIVER: OPERACIONES sin persona -> 422; el transportador, Logística y otra organización -> 403; el staff no firma', function () {
    $reception = umsWeighed($this);
    $withoutPerson = actorWithSeededRoles(['OPERACIONES'], $this->s->gestor->id);
    $withoutPerson->forceFill(['person_id' => null])->save();

    $this->r->signAsReceiver($reception, $withoutPerson)->assertUnprocessable()->assertJsonValidationErrors('role');
    $this->r->signAsReceiver($reception, $this->s->driverUser)->assertForbidden();
    $this->r->signAsReceiver($reception, $this->s->gestorUser)->assertForbidden();
    $this->r->signAsReceiver($reception, $this->r->plantUser($this->s->subgestor->id))->assertForbidden();
    $this->r->signAsReceiver($reception, $this->s->staffUser())->assertForbidden();

    expect(ManifestUnloadSignature::query()->count())->toBe(0);
});

test('CARRIER: Logística no firma en sitio, otra tripulación tampoco, ni la planta ni el staff (403)', function () {
    $reception = umsWeighed($this);
    $this->r->signAsReceiver($reception)->assertOk();

    $this->r->signAsCarrier($reception, $this->s->gestorUser)->assertForbidden();
    $this->r->signAsCarrier($reception, $this->s->otherDriverUser)->assertForbidden();
    $this->r->signAsCarrier($reception, $this->r->plantUser())->assertForbidden();
    $this->r->signAsCarrier($reception, $this->s->staffUser())->assertForbidden();

    expect(ManifestUnloadSignature::query()->count())->toBe(1);
});

test('el trigger impide alterar firmas, snapshot y PDF del manifiesto firmado', function () {
    $reception = $this->r->unloadStop($this->r->loadOnlyA(100)->m->unload);
    $manifest = $reception->manifestUnload()->first();

    expect(fn () => DB::table('manifest_unload_signatures')->where('manifest_unload_id', $manifest->id)->update(['signer_name' => 'Otro']))->toThrow(QueryException::class);
    expect(fn () => DB::table('manifest_unloads')->whereKey($manifest->id)->update(['content_snapshot' => json_encode(['x' => 1])]))->toThrow(QueryException::class);
    expect(fn () => DB::table('manifest_unloads')->whereKey($manifest->id)->update(['pdf_sha256' => str_repeat('0', 64)]))->toThrow(QueryException::class);
});

test('contracts §2: GET manifiesto y /pdf para la receptora, la tripulación asignada, Logística y el staff; el Generador y otra tripulación -> 403', function () {
    $reception = $this->r->unloadStop($this->r->loadOnlyA(100)->m->unload);
    $manifest = $reception->manifestUnload()->first();

    foreach ([$this->r->plantUser(), $this->s->driverUser, $this->s->assistantUser, $this->s->gestorUser, $this->s->staffUser()] as $actor) {
        $this->actingAs($actor)->getJson("/api/admin/manifest-unloads/{$manifest->id}")->assertOk()
            ->assertJsonPath('manifest_unload.manifest_number', $manifest->manifest_number)
            ->assertJsonPath('manifest_unload.status.code', 'SIGNED')
            ->assertJsonCount(2, 'manifest_unload.signatures');

        $pdf = $this->actingAs($actor)->get("/api/admin/manifest-unloads/{$manifest->id}/pdf")->assertOk();
        expect($pdf->headers->get('Content-Type'))->toBe('application/pdf')
            ->and($pdf->getContent())->toStartWith('%PDF-');
    }

    foreach ([$this->s->generatorAUser, $this->s->otherDriverUser, $this->s->subgestorUser] as $actor) {
        $this->actingAs($actor)->getJson("/api/admin/manifest-unloads/{$manifest->id}")->assertForbidden();
        $this->actingAs($actor)->get("/api/admin/manifest-unloads/{$manifest->id}/pdf")->assertForbidden();
    }
});

test('R6: el PDF se sirve solo si coincide con su huella (409); la imagen de una firma no se descarga por /files', function () {
    $reception = $this->r->unloadStop($this->r->loadOnlyA(100)->m->unload);
    $manifest = $reception->manifestUnload()->first();
    $signatureFile = ManifestUnloadSignature::query()->where('signer_role', 'RECEIVER')->sole()->signature_file_id;

    $this->actingAs($this->r->plantUser())->get("/api/admin/files/{$signatureFile}/download")->assertForbidden();

    Storage::disk('manifests')->put(File::query()->findOrFail($manifest->pdf_file_id)->storage_path, '%PDF-alterado');
    $this->actingAs($this->r->plantUser())->get("/api/admin/manifest-unloads/{$manifest->id}/pdf")->assertStatus(409);
});

test('sin PDF todavía (GENERATED) -> /pdf 404', function () {
    $reception = umsWeighed($this);

    $this->actingAs($this->r->plantUser())->get("/api/admin/manifest-unloads/{$reception->manifest_unload_id}/pdf")->assertNotFound();
});

test('flujo viejo de la Fase 5: /signatures no aplica a un manifiesto sin recorrido (422) y /sign no aplica al del recorrido (422)', function () {
    $old = ManifestUnload::factory()->create();
    $this->actingAs($this->s->staffUser())->postJson("/api/admin/manifest-unloads/{$old->id}/signatures", [
        'role' => 'RECEIVER', 'signature_png' => ManifestLoadScenario::signaturePng(), 'expected_version' => 1,
    ])->assertUnprocessable();

    $reception = umsWeighed($this);
    $this->actingAs($this->r->plantUser())->postJson("/api/admin/manifest-unloads/{$reception->manifest_unload_id}/sign", ['signer_type' => 'RECEIVER'])
        ->assertUnprocessable();
});

test('cadena: en P1 del Gestor firma OPERACIONES del Gestor y el conductor del Subgestor', function () {
    $this->m->withChainFlow();
    $this->m->signBoth($this->m->collect($this->m->pickupC));
    ManifestLoadScenario::departAll($this, $this->s->subgestorUser, $this->m->pickupC);

    $reception = $this->r->unloadStop($this->m->chainUnload, $this->s->subgestorDriverUser);

    expect($reception->receiving_organization_id)->toBe($this->s->gestor->id)
        ->and(ManifestUnloadSignature::query()->where('signer_role', 'CARRIER')->sole()->person_id)->toBe($this->s->subgestorDriver->person_id)
        ->and($this->m->chainUnload->fresh()->execution_status)->toBe(TransportRouteStop::STATUS_UNLOADED);
});
