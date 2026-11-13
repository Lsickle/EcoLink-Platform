<?php

use App\Models\ManifestLoad;
use App\Models\ManifestLoadSignature;
use App\Models\User;
use App\Services\ManifestLoadCanonical;
use App\Services\ManifestLoadPdfRenderer;
use App\Services\ManifestLoadSignatureService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ManifestLoadScenario;
use Tests\Support\PdfText;

// Spec 014 (US6, T067 y T068, aclaraciones 31 y 32; spec 013 R3, P9, M1):
//   - en sitio, la firma del transportador y la del encargado del Generador
//     las registra SOLO el conductor o el auxiliar del recorrido, desde su
//     cuenta; el firmante del transportador es la persona de SU ficha y queda
//     en qué calidad firmó (CONDUCTOR | AUXILIAR). Logística no firma en sitio;
//   - remota, la firma del transportador la registra SOLO ADMINISTRADOR o
//     LOGÍSTICA del transportador, a su nombre, y SOLO en un manifiesto de
//     reemplazo (corrección). En un original -> 422.

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    $this->m = ManifestLoadScenario::make($this);
    $this->s = $this->m->s;
    $this->manifest = $this->m->collect($this->m->pickupA);
});

function mcsCarrierSignature(ManifestLoad $manifest): ManifestLoadSignature
{
    return ManifestLoadSignature::query()->where('manifest_load_id', $manifest->id)->where('signer_role', 'DRIVER')->sole();
}

function mcsHtml(ManifestLoad $signed): string
{
    $signatures = $signed->signatures()->with('recordedBy.person', 'signatureFile')->get();

    return ManifestLoadPdfRenderer::renderHtml($signed->content_snapshot, ManifestLoadSignatureService::pdfSignatures($signatures), $signed->document_hash);
}

/** Corrige las cantidades de la parada (Logística) y devuelve el manifiesto de reemplazo. */
function mcsReplacement($test, ManifestLoad $original): ManifestLoad
{
    $route = $test->m->route->fresh();

    $test->actingAs($test->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/stops/{$test->m->pickupA->id}/correct-quantities", [
        'expected_version' => $route->version,
        'reason' => 'Pesaje en báscula de la sede corrigió el valor',
        'items' => $test->m->items($test->m->pickupA, 0.9),
        'confirm_void' => true,
    ])->assertOk();

    $replacement = $test->m->manifestFor($test->m->pickupA);
    expect($original->fresh()->replaced_by_manifest_load_id)->toBe($replacement->id);

    return $replacement;
}

// --- T067: firma en sitio -----------------------------------------------------

test('T067: el conductor registra las dos firmas en sitio; el transportador firma como CONDUCTOR con la persona de su ficha', function () {
    $this->m->signAsRepresentative($this->manifest, $this->s->driverUser)->assertOk();
    $response = $this->m->signAsDriver($this->manifest, $this->s->driverUser)->assertOk();

    $signature = mcsCarrierSignature($this->manifest);
    $person = $this->s->driver->person;

    expect($response->json('manifest_load.status.code'))->toBe('SIGNED')
        ->and($signature->signer_capacity)->toBe('CONDUCTOR')
        ->and($signature->capture_mode)->toBe('ON_SITE')
        ->and($signature->person_id)->toBe($person->id)
        ->and($signature->signer_name)->toBe($person->full_name)
        ->and($signature->signer_document_number)->toBe($person->document_number)
        ->and($signature->recorded_by)->toBe($this->s->driverUser->id)
        ->and($response->json('manifest_load.signatures.1.signer_capacity'))->toBe('CONDUCTOR')
        ->and($response->json('manifest_load.signatures.0.signer_capacity'))->toBeNull();

    $html = mcsHtml($this->manifest->fresh());
    expect($html)->toContain('Conductor')->toContain(e($person->full_name))->toContain($person->document_number)
        ->not->toContain('Auxiliar');
});

test('T067: el auxiliar firma a su propio nombre como AUXILIAR, no con la persona del conductor del manifiesto', function () {
    $this->m->signAsRepresentative($this->manifest, $this->s->assistantUser)->assertOk();
    $this->m->signAsDriver($this->manifest, $this->s->assistantUser)->assertOk();

    $signature = mcsCarrierSignature($this->manifest);
    $assistant = $this->s->assistant->person;
    $driver = $this->s->driver->person;

    expect($signature->signer_capacity)->toBe('AUXILIAR')
        ->and($signature->person_id)->toBe($assistant->id)
        ->and($signature->signer_document_number)->toBe($assistant->document_number);

    $signed = $this->manifest->fresh();
    $html = mcsHtml($signed);
    expect($html)->toContain('Auxiliar')->toContain(e($assistant->full_name))->toContain($assistant->document_number);

    $text = PdfText::extract(Storage::disk('manifests')->get($signed->pdfFile->storage_path));
    if ($text !== null) {
        expect($text)->toContain('Auxiliar')->toContain($assistant->document_number);
    }

    // La ficha del manifiesto sigue siendo la del conductor (encabezado), pero la firma no.
    expect($driver->id)->not->toBe($assistant->id);
});

test('T067: la calidad entra en signaturePayload y en document_hash', function () {
    $this->m->signAsRepresentative($this->manifest, $this->s->assistantUser)->assertOk();
    $this->m->signAsDriver($this->manifest, $this->s->assistantUser)->assertOk();
    $signed = $this->manifest->fresh();
    $signatures = $signed->signatures()->with('recordedBy.person')->get();
    $payloads = $signatures->map(fn (ManifestLoadSignature $signature) => ManifestLoadCanonical::signaturePayload($signature))->all();

    expect(collect($payloads)->firstWhere('role', 'DRIVER')['signer_capacity'])->toBe('AUXILIAR')
        ->and(collect($payloads)->firstWhere('role', 'GENERATOR_REPRESENTATIVE'))->not->toHaveKey('signer_capacity')
        ->and($signed->document_hash)->toBe(ManifestLoadCanonical::documentHash($signed->content_hash, $payloads));
});

test('T067: se mantiene el orden encargado -> transportador', function () {
    $this->m->signAsDriver($this->manifest, $this->s->driverUser)->assertUnprocessable()->assertJsonValidationErrors('role');
});

test('T067: Logística y ADMINISTRADOR del transportador no firman en sitio (403 el encargado)', function () {
    $admin = actorWithSeededRoles(['ADMINISTRADOR'], $this->s->gestor->id);

    $this->m->signAsRepresentative($this->manifest, $this->s->gestorUser)->assertForbidden();
    $this->m->signAsRepresentative($this->manifest, $admin)->assertForbidden();

    expect(ManifestLoadSignature::query()->where('manifest_load_id', $this->manifest->id)->exists())->toBeFalse();
});

test('T067: un Conductor/Auxiliar no asignado al recorrido -> 403; el personal de EcoLink -> 403 (M1)', function () {
    $this->m->signAsRepresentative($this->manifest, $this->s->otherDriverUser)->assertForbidden();
    $this->m->signAsRepresentative($this->manifest, $this->s->staffUser())->assertForbidden();

    $this->m->signAsRepresentative($this->manifest, $this->s->driverUser)->assertOk();
    $this->m->signAsDriver($this->manifest, $this->s->otherDriverUser)->assertForbidden();
    $this->m->signAsDriver($this->manifest, $this->s->staffUser())->assertForbidden();
});

test('T067: permisos del detalle -- el conductor puede firmar los dos roles; Logística ninguno en un original', function () {
    $this->actingAs($this->s->driverUser)->getJson("/api/admin/manifest-loads/{$this->manifest->id}")->assertOk()
        ->assertJsonPath('manifest_load.permissions.signable_roles', ['GENERATOR_REPRESENTATIVE', 'DRIVER'])
        ->assertJsonPath('manifest_load.signing_mode', 'ON_SITE')
        ->assertJsonPath('manifest_load.carrier_signer.signer_capacity', 'CONDUCTOR')
        ->assertJsonPath('manifest_load.carrier_signer.signer_name', $this->s->driver->person->full_name);

    $this->actingAs($this->s->assistantUser)->getJson("/api/admin/manifest-loads/{$this->manifest->id}")->assertOk()
        ->assertJsonPath('manifest_load.carrier_signer.signer_capacity', 'AUXILIAR')
        ->assertJsonPath('manifest_load.carrier_signer.signer_name', $this->s->assistant->person->full_name);

    $this->actingAs($this->s->gestorUser)->getJson("/api/admin/manifest-loads/{$this->manifest->id}")->assertOk()
        ->assertJsonPath('manifest_load.permissions.signable_roles', [])
        ->assertJsonPath('manifest_load.permissions.can_sign', false)
        ->assertJsonPath('manifest_load.carrier_signer', null);
});

test('T067: la base rechaza una calidad fuera de la lista, o una calidad en una firma que no es del transportador en sitio', function () {
    expect(fn () => DB::table('manifest_load_signatures')->insert(ManifestLoadSignature::factory()->make([
        'manifest_load_id' => $this->manifest->id, 'signer_role' => 'GENERATOR_REPRESENTATIVE', 'signer_capacity' => 'CONDUCTOR',
    ])->getAttributes()))->toThrow(Illuminate\Database\QueryException::class);
});

// --- T068: firma remota del transportador en correcciones -----------------------

test('T068: en un original, Logística o ADMINISTRADOR -> 422 REMOTE_CARRIER_SIGNATURE_NOT_ALLOWED', function () {
    $this->m->signAsRepresentative($this->manifest, $this->s->driverUser)->assertOk();

    $this->m->signAsDriver($this->manifest, $this->s->gestorUser, ['content_hash' => $this->manifest->content_hash])
        ->assertUnprocessable()->assertJsonPath('code', 'REMOTE_CARRIER_SIGNATURE_NOT_ALLOWED');
    $this->m->signAsDriver($this->manifest, actorWithSeededRoles(['ADMINISTRADOR'], $this->s->gestor->id), ['content_hash' => $this->manifest->content_hash])
        ->assertUnprocessable()->assertJsonPath('code', 'REMOTE_CARRIER_SIGNATURE_NOT_ALLOWED');

    expect($this->manifest->fresh()->statusCode())->toBe('PARTIALLY_SIGNED');
});

test('T068: en un reemplazo, Logística firma como transportador de forma remota a su nombre; el PDF lo dice', function () {
    $replacement = mcsReplacement($this, $this->manifest);
    $this->m->signAsRepresentative($replacement, $this->s->generatorAUser, ['person_id' => $this->s->generatorAUser->person_id])->assertOk();

    $this->actingAs($this->s->gestorUser)->getJson("/api/admin/manifest-loads/{$replacement->id}")->assertOk()
        ->assertJsonPath('manifest_load.permissions.signable_roles', ['DRIVER'])
        ->assertJsonPath('manifest_load.permissions.can_sign', true)
        ->assertJsonPath('manifest_load.signing_mode', 'REMOTE')
        ->assertJsonPath('manifest_load.carrier_signer.signer_capacity', null)
        ->assertJsonPath('manifest_load.carrier_signer.signer_name', $this->s->gestorUser->person->full_name);

    $this->m->signAsDriver($replacement, $this->s->gestorUser, ['content_hash' => $replacement->fresh()->content_hash])->assertOk()
        ->assertJsonPath('manifest_load.status.code', 'SIGNED')
        ->assertJsonPath('manifest_load.signatures.1.capture_mode', 'REMOTE');

    $signature = mcsCarrierSignature($replacement);
    $person = $this->s->gestorUser->person;

    expect($signature->capture_mode)->toBe('REMOTE')
        ->and($signature->signer_capacity)->toBeNull()
        ->and($signature->person_id)->toBe($person->id)
        ->and($signature->signer_name)->toBe($person->full_name)
        ->and($signature->recorded_by)->toBe($this->s->gestorUser->id);

    expect(mcsHtml($replacement->fresh()))->toContain('Firma remota del transportador por '.e($person->full_name));
});

test('T068: la firma remota del transportador exige la huella del contenido y una persona en el usuario', function () {
    $replacement = mcsReplacement($this, $this->manifest);
    $this->m->signAsRepresentative($replacement, $this->s->driverUser)->assertOk();

    $this->m->signAsDriver($replacement, $this->s->gestorUser)->assertUnprocessable()->assertJsonValidationErrors('content_hash');

    $withoutPerson = actorWithSeededRoles(['LOGÍSTICA'], $this->s->gestor->id);
    $withoutPerson->forceFill(['person_id' => null])->save();
    $this->m->signAsDriver($replacement, $withoutPerson->fresh(), ['content_hash' => $replacement->fresh()->content_hash])
        ->assertUnprocessable()->assertJsonValidationErrors('person_id');
});

test('T068: en un reemplazo, el encargado sigue pudiendo firmar en sitio (conductor) o remoto (Generador); Logística no firma el encargado', function () {
    $replacement = mcsReplacement($this, $this->manifest);

    $this->m->signAsRepresentative($replacement, $this->s->gestorUser)->assertForbidden();
    $this->m->signAsRepresentative($replacement, $this->s->generatorAUser, ['person_id' => $this->s->generatorAUser->person_id])->assertOk();

    expect(ManifestLoadSignature::query()->where('manifest_load_id', $replacement->id)->sole()->capture_mode)->toBe('REMOTE');
});

test('T068: el staff de EcoLink sigue sin firmar en un reemplazo (M1); otro rol del transportador -> 403', function () {
    $replacement = mcsReplacement($this, $this->manifest);
    $this->m->signAsRepresentative($replacement, $this->s->driverUser)->assertOk();

    $this->m->signAsDriver($replacement, $this->s->staffUser(), ['content_hash' => $replacement->fresh()->content_hash])->assertForbidden();
    $this->m->signAsDriver($replacement, actorWithSeededRoles(['OPERACIONES'], $this->s->gestor->id), ['content_hash' => $replacement->fresh()->content_hash])->assertForbidden();
    $this->m->signAsDriver($replacement, actorWithSeededRoles(['LOGÍSTICA'], $this->s->subgestor->id), ['content_hash' => $replacement->fresh()->content_hash])->assertForbidden();
});

test('T068: en un reemplazo, el conductor asignado firma en sitio (no remoto)', function () {
    $replacement = mcsReplacement($this, $this->manifest);
    $this->m->signAsRepresentative($replacement, $this->s->driverUser)->assertOk();
    $this->m->signAsDriver($replacement, $this->s->driverUser)->assertOk();

    expect(mcsCarrierSignature($replacement)->capture_mode)->toBe('ON_SITE')
        ->and(mcsCarrierSignature($replacement)->signer_capacity)->toBe('CONDUCTOR');
});

test('T068: un usuario Conductor/Auxiliar nunca registra una firma remota', function () {
    $user = User::query()->findOrFail($this->s->driverUser->id);

    expect($this->manifest->captureModeFor($user, ManifestLoadSignature::ROLE_DRIVER))->toBe('ON_SITE')
        ->and($this->manifest->captureModeFor($user, ManifestLoadSignature::ROLE_REPRESENTATIVE))->toBe('ON_SITE');
});

// --- T073: usuario con dos roles (aclaración 39) ------------------------------

/** Agrega LOGÍSTICA (o ADMINISTRADOR) a una cuenta Conductor/Auxiliar ligada a su ficha. */
function mcsWithManagerRole(User $crew, string $roleCode = 'LOGÍSTICA'): User
{
    App\Models\UserRole::query()->create([
        'user_id' => $crew->id,
        'role_id' => App\Models\Role::query()->where('code', $roleCode)->firstOrFail()->id,
        'is_active' => true,
    ]);

    return $crew->fresh();
}

test('T073 (aclaración 39): con LOGÍSTICA + CONDUCTOR_AUXILIAR, el conductor asignado firma en sitio el encargado y el transportador como CONDUCTOR', function () {
    $dual = mcsWithManagerRole($this->s->driverUser);

    $this->m->signAsRepresentative($this->manifest, $dual)->assertOk()
        ->assertJsonPath('manifest_load.signatures.0.capture_mode', 'ON_SITE');
    $this->m->signAsDriver($this->manifest, $dual)->assertOk()
        ->assertJsonPath('manifest_load.status.code', 'SIGNED');

    $signature = mcsCarrierSignature($this->manifest);
    expect($signature->capture_mode)->toBe('ON_SITE')
        ->and($signature->signer_capacity)->toBe('CONDUCTOR')
        ->and($signature->person_id)->toBe($this->s->driver->person_id)
        ->and($signature->recorded_by)->toBe($dual->id);
});

test('T073 (aclaración 39): con ADMINISTRADOR + CONDUCTOR_AUXILIAR, el auxiliar asignado firma en sitio como AUXILIAR', function () {
    $dual = mcsWithManagerRole($this->s->assistantUser, 'ADMINISTRADOR');

    $this->m->signAsRepresentative($this->manifest, $dual)->assertOk();
    $this->m->signAsDriver($this->manifest, $dual)->assertOk();

    expect(mcsCarrierSignature($this->manifest)->signer_capacity)->toBe('AUXILIAR')
        ->and(mcsCarrierSignature($this->manifest)->capture_mode)->toBe('ON_SITE')
        ->and(mcsCarrierSignature($this->manifest)->person_id)->toBe($this->s->assistant->person_id);
});

test('T073 (aclaración 39): la vista le ofrece al usuario de dos roles asignado firmar en sitio los dos roles', function () {
    $dual = mcsWithManagerRole($this->s->driverUser);

    $this->actingAs($dual)->getJson("/api/admin/manifest-loads/{$this->manifest->id}")->assertOk()
        ->assertJsonPath('manifest_load.permissions.signable_roles', ['GENERATOR_REPRESENTATIVE', 'DRIVER'])
        ->assertJsonPath('manifest_load.signing_mode', 'ON_SITE')
        ->assertJsonPath('manifest_load.carrier_signer.capture_mode', 'ON_SITE')
        ->assertJsonPath('manifest_load.carrier_signer.signer_capacity', 'CONDUCTOR');
});

test('T073 (aclaración 39): el mismo usuario de dos roles, sin estar asignado, sigue sin firmar en sitio (Logística)', function () {
    $dual = mcsWithManagerRole($this->s->otherDriverUser);

    $this->m->signAsRepresentative($this->manifest, $dual)->assertForbidden();
    $this->m->signAsRepresentative($this->manifest, $this->s->driverUser)->assertOk();
    // Como Logística, en un original la remota del transportador -> 422 (T068).
    $this->m->signAsDriver($this->manifest, $dual, ['content_hash' => $this->manifest->fresh()->content_hash])
        ->assertUnprocessable()->assertJsonPath('code', 'REMOTE_CARRIER_SIGNATURE_NOT_ALLOWED');

    $this->actingAs($dual)->getJson("/api/admin/manifest-loads/{$this->manifest->id}")->assertOk()
        ->assertJsonPath('manifest_load.permissions.signable_roles', [])
        ->assertJsonPath('manifest_load.signing_mode', null);
});

test('T073 (aclaraciones 35 y 39): en un reemplazo asignado a él, el usuario de dos roles firma por defecto en sitio como tripulación', function () {
    $dual = mcsWithManagerRole($this->s->driverUser);
    $replacement = mcsReplacement($this, $this->manifest);
    $this->m->signAsRepresentative($replacement, $this->s->generatorAUser, ['person_id' => $this->s->generatorAUser->person_id])->assertOk();

    // signable_roles no descuenta lo ya firmado (igual que para el Conductor/Auxiliar puro).
    $this->actingAs($dual)->getJson("/api/admin/manifest-loads/{$replacement->id}")->assertOk()
        ->assertJsonPath('manifest_load.permissions.signable_roles', ['GENERATOR_REPRESENTATIVE', 'DRIVER'])
        ->assertJsonPath('manifest_load.signing_mode', 'ON_SITE')
        ->assertJsonPath('manifest_load.carrier_signer.signer_capacity', 'CONDUCTOR');

    $this->m->signAsDriver($replacement, $dual)->assertOk();

    expect(mcsCarrierSignature($replacement)->capture_mode)->toBe('ON_SITE')
        ->and(mcsCarrierSignature($replacement)->signer_capacity)->toBe('CONDUCTOR');
});
