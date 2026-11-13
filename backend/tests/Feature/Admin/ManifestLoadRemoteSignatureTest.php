<?php

use App\Models\ManifestLoadDeliveryRecipient;
use App\Models\ManifestLoadSignature;
use App\Models\OrganizationContact;
use App\Models\Person;
use App\Services\ManifestLoadCanonical;
use App\Services\ManifestLoadPdfRenderer;
use App\Services\ManifestLoadSignatureService;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ManifestLoadScenario;

// Spec 013 (FR-020, P9, research R3.6, P10, T039): firma remota del encargado
// desde la cuenta del Generador. El conductor firma solo en sitio.

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    $this->m = ManifestLoadScenario::make($this);
    $this->manifest = $this->m->collect($this->m->pickupA);
    $this->person = Person::factory()->create(['email' => 'maria.lopez@clinica.test']);
    $this->remoteUser = actorWithSeededRoles(['LOGÍSTICA'], $this->m->s->generatorA->id);
    $this->remoteUser->forceFill(['person_id' => $this->person->id])->save();
});

test('P9: un LOGÍSTICA del Generador firma como encargado con su propia persona (no contacto) -> REMOTE', function () {
    $this->m->signAsRepresentative($this->manifest, $this->remoteUser, ['person_id' => $this->person->id])
        ->assertOk()->assertJsonPath('manifest_load.status.code', 'PARTIALLY_SIGNED')
        ->assertJsonPath('manifest_load.signatures.0.capture_mode', 'REMOTE');

    $signature = ManifestLoadSignature::query()->sole();
    expect($signature->capture_mode)->toBe('REMOTE')
        ->and($signature->recorded_by)->toBe($this->remoteUser->id)
        ->and($signature->recorded_by_organization_id)->toBe($this->m->s->generatorA->id)
        ->and($signature->is_registered_contact)->toBeTrue()
        ->and($signature->person_id)->toBe($this->person->id)
        ->and($signature->ip_address)->not->toBeNull()
        ->and($signature->user_agent)->toBe('PestBrowser/1.0');
});

test('quinta ronda: en la remota el nombre y el documento enviados a mano se ignoran; firma la persona del usuario', function () {
    $contacts = OrganizationContact::query()->count();

    $this->m->signAsRepresentative($this->manifest, $this->remoteUser, ['signer_name' => 'Otra Persona', 'signer_document_type' => 'CE', 'signer_document_number' => '5200001'])->assertOk();

    $signature = ManifestLoadSignature::query()->sole();
    expect($signature->person_id)->toBe($this->person->id)
        ->and($signature->signer_name)->toBe($this->person->fresh()->full_name)
        ->and($signature->signer_document_number)->toBe($this->person->document_number)
        ->and($signature->is_registered_contact)->toBeTrue()
        ->and(OrganizationContact::query()->count())->toBe($contacts);
});

test('quinta ronda: sin persona asociada al usuario, la remota responde 422', function () {
    $this->remoteUser->forceFill(['person_id' => null])->save();

    $this->m->signAsRepresentative($this->manifest, $this->remoteUser, ['person_id' => null])
        ->assertUnprocessable()->assertJsonValidationErrors('person_id');
    $this->m->signAsRepresentative($this->manifest, $this->remoteUser, ['signer_name' => 'Ana Ruiz', 'signer_document_type' => 'CC', 'signer_document_number' => '52123456'])
        ->assertUnprocessable()->assertJsonValidationErrors('person_id');

    expect(ManifestLoadSignature::query()->count())->toBe(0);
});

test('quinta ronda: en la remota basta con el trazo y la huella (sin person_id)', function () {
    $this->m->signAsRepresentative($this->manifest, $this->remoteUser, ['person_id' => null])->assertOk();

    expect(ManifestLoadSignature::query()->sole()->person_id)->toBe($this->person->id);
});

test('quinta ronda: signing_mode en el detalle', function () {
    $this->actingAs($this->remoteUser)->getJson("/api/admin/manifest-loads/{$this->manifest->id}")->assertJsonPath('manifest_load.signing_mode', 'REMOTE');
    // Spec 014 (T067): en sitio firma el conductor del recorrido; Logística no firma en un original.
    $this->actingAs($this->m->s->driverUser)->getJson("/api/admin/manifest-loads/{$this->manifest->id}")->assertJsonPath('manifest_load.signing_mode', 'ON_SITE');
    $this->actingAs($this->m->s->gestorUser)->getJson("/api/admin/manifest-loads/{$this->manifest->id}")->assertJsonPath('manifest_load.signing_mode', null);
    $this->actingAs($this->m->s->staffUser())->getJson("/api/admin/manifest-loads/{$this->manifest->id}")->assertJsonPath('manifest_load.signing_mode', null);
    $this->actingAs($this->m->s->generatorBUser)->getJson("/api/admin/manifest-loads/{$this->manifest->id}")->assertForbidden();
});

test('P9: un person_id ajeno (ni el propio ni un contacto) -> 422', function () {
    $this->m->signAsRepresentative($this->manifest, $this->remoteUser, ['person_id' => Person::factory()->create()->id])
        ->assertUnprocessable()->assertJsonValidationErrors('person_id');
});

test('P9: el modo lo fija el servidor; lo que mande el cliente se ignora', function () {
    $this->m->signAsRepresentative($this->manifest, $this->remoteUser, ['person_id' => $this->person->id, 'capture_mode' => 'ON_SITE'])->assertOk();
    expect(ManifestLoadSignature::query()->sole()->capture_mode)->toBe('REMOTE');

    $other = $this->m->collect($this->m->pickupB);
    $this->m->signAsRepresentative($other, null, ['person_id' => $this->m->contactOf($this->m->s->generatorB->id)->id, 'capture_mode' => 'REMOTE'])->assertOk();
    expect(ManifestLoadSignature::query()->where('manifest_load_id', $other->id)->sole()->capture_mode)->toBe('ON_SITE');
});

test('P9: en el autotransporte (Generador = transportador) la firma es ON_SITE', function () {
    $this->manifest->forceFill(['carrier_organization_id' => $this->m->s->generatorA->id])->save();

    expect($this->manifest->fresh()->captureModeFor($this->remoteUser))->toBe('ON_SITE');
});

test('P9: el usuario del Generador no firma como conductor (403), tampoco después del encargado', function () {
    $this->m->signAsDriver($this->manifest, $this->remoteUser)->assertForbidden();

    $this->m->signAsRepresentative($this->manifest, $this->remoteUser, ['person_id' => $this->person->id])->assertOk();
    $this->m->signAsDriver($this->manifest, $this->remoteUser)->assertForbidden();
});

test('P9: sin manifest_loads.sign, otro Generador del recorrido, la planta o el Gestor de la cadena -> 403', function () {
    $this->m->signAsRepresentative($this->manifest, actorWithSeededRoles(['OPERACIONES'], $this->m->s->generatorA->id), ['person_id' => $this->m->contactA->id])->assertForbidden();
    $this->m->signAsRepresentative($this->manifest, $this->m->s->generatorBUser)->assertForbidden();

    $this->m->withChainFlow();
    $chain = $this->m->collect($this->m->pickupC);
    $this->m->signAsRepresentative($chain, $this->m->s->gestorUser, ['signer_name' => 'Ana Ruiz', 'signer_document_type' => 'CC', 'signer_document_number' => '1234'])->assertForbidden();
});

test('R3.7: firma remota y en sitio con la misma versión -> una 200 y la otra 409; con la versión nueva -> "Este rol ya firmó"', function () {
    $version = $this->manifest->fresh()->version;

    $this->m->signAsRepresentative($this->manifest, $this->remoteUser, ['person_id' => $this->person->id, 'expected_version' => $version])->assertOk();
    $this->m->signAsRepresentative($this->manifest, null, ['expected_version' => $version])->assertStatus(409);
    $this->m->signAsRepresentative($this->manifest, null)->assertUnprocessable()->assertJsonPath('errors.role.0', 'Este rol ya firmó.');
});

test('P9: después de la remota firma el conductor en sitio; la huella incluye el modo y el PDF dice "Firmado de forma remota"', function () {
    $this->m->signAsRepresentative($this->manifest, $this->remoteUser, ['person_id' => $this->person->id])->assertOk();
    $this->m->signAsDriver($this->manifest)->assertOk()->assertJsonPath('manifest_load.status.code', 'SIGNED');

    $manifest = $this->manifest->fresh();
    $signatures = $manifest->signatures()->with('recordedBy.person', 'signatureFile')->get();
    $payloads = $signatures->map(fn ($signature) => ManifestLoadCanonical::signaturePayload($signature))->all();

    expect(collect($payloads)->firstWhere('role', 'GENERATOR_REPRESENTATIVE')['capture_mode'])->toBe('REMOTE')
        ->and(collect($payloads)->firstWhere('role', 'GENERATOR_REPRESENTATIVE')['remote_recorded_by'])->toBe($this->person->fresh()->full_name)
        ->and($manifest->document_hash)->toBe(ManifestLoadCanonical::documentHash($manifest->content_hash, $payloads));

    $html = ManifestLoadPdfRenderer::renderHtml($manifest->content_snapshot, ManifestLoadSignatureService::pdfSignatures($signatures), $manifest->document_hash);
    expect($html)->toContain('Firmado de forma remota por '.$this->person->fresh()->full_name);
});

test('P9/US3: el correo inicial trata al encargado remoto como SIGNER con el correo de su persona', function () {
    $this->m->signAsRepresentative($this->manifest, $this->remoteUser, ['person_id' => $this->person->id])->assertOk();
    $this->m->signAsDriver($this->manifest)->assertOk();

    $signer = ManifestLoadDeliveryRecipient::query()->where('source', 'SIGNER')->sole();
    expect($signer->email)->toBe('maria.lopez@clinica.test')
        ->and($signer->status)->toBe('QUEUED');
});

test('cuarta ronda: en la remota no se firma a nombre de otro contacto del Generador (422)', function () {
    $this->m->signAsRepresentative($this->manifest, $this->remoteUser, ['person_id' => $this->m->contactA->id])
        ->assertUnprocessable()->assertJsonPath('errors.person_id.0', 'En la firma remota solo puede firmar a su propio nombre.');

    expect(ManifestLoadSignature::query()->count())->toBe(0);
});

test('B2: en la remota content_hash es obligatorio (422 si falta, 409 si difiere); en sitio sigue opcional', function () {
    $this->m->signAsRepresentative($this->manifest, $this->remoteUser, ['person_id' => $this->person->id, 'content_hash' => null])
        ->assertUnprocessable()->assertJsonValidationErrors('content_hash');
    $this->m->signAsRepresentative($this->manifest, $this->remoteUser, ['person_id' => $this->person->id, 'content_hash' => str_repeat('a', 64)])
        ->assertStatus(409);

    expect(ManifestLoadSignature::query()->count())->toBe(0);

    $this->m->signAsRepresentative($this->manifest, null, ['content_hash' => null])->assertOk();
});
