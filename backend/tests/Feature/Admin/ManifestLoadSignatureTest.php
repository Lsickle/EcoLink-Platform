<?php

use App\Models\ManifestLoad;
use App\Models\ManifestLoadSignature;
use App\Models\Organization;
use App\Models\OrganizationContact;
use App\Models\Person;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ManifestLoadScenario;

// Spec 013 (US1-2, US1-4, FR-004 a FR-007, FR-020, research R3, P10, T038):
// firma en sitio del encargado y del conductor.

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    $this->m = ManifestLoadScenario::make($this);
    $this->manifest = $this->m->collect($this->m->pickupA);
});

afterEach(fn () => Carbon::setTestNow());

test('FR-006: el encargado con un contacto activo del Generador deja PARTIALLY_SIGNED con sus datos', function () {
    $response = $this->m->signAsRepresentative($this->manifest)->assertOk();
    $signature = ManifestLoadSignature::query()->where('manifest_load_id', $this->manifest->id)->sole();

    expect($response->json('manifest_load.status.code'))->toBe('PARTIALLY_SIGNED')
        ->and($response->json('manifest_load.next_signer'))->toBe('DRIVER')
        ->and($signature->signer_role)->toBe('GENERATOR_REPRESENTATIVE')
        ->and($signature->person_id)->toBe($this->m->contactA->id)
        ->and($signature->signer_name)->toBe($this->m->contactA->fresh()->full_name)
        ->and($signature->signer_document_number)->toBe($this->m->contactA->document_number)
        ->and($signature->is_registered_contact)->toBeTrue()
        ->and($signature->capture_mode)->toBe('ON_SITE')
        ->and($signature->signed_content_hash)->toBe($this->manifest->content_hash)
        ->and($this->manifest->fresh()->generator_signer_person_id)->toBe($this->m->contactA->id)
        ->and($this->manifest->fresh()->version)->toBe(2);

    Storage::disk('manifests')->assertExists($signature->signatureFile->storage_path);
    expect($signature->signatureFile->file_category)->toBe('SIGNATURE');
});

test('FR-006: un person_id de otra organización -> 422', function () {
    $stranger = Person::factory()->create();
    OrganizationContact::factory()->create(['contact_id' => $stranger->id, 'organization_id' => $this->m->s->generatorB->id]);

    $this->m->signAsRepresentative($this->manifest, null, ['person_id' => $stranger->id])
        ->assertUnprocessable()->assertJsonValidationErrors('person_id');
});

test('FR-006: encargado no registrado -> is_registered_contact false y no se crea contacto; si falta un dato -> 422', function () {
    $contacts = OrganizationContact::query()->count();
    $people = Person::query()->count();

    foreach (['signer_name', 'signer_document_type', 'signer_document_number'] as $missing) {
        $payload = ['signer_name' => 'Ana Ruiz', 'signer_document_type' => 'CC', 'signer_document_number' => '52123456'];
        unset($payload[$missing]);
        $this->m->signAsRepresentative($this->manifest, null, $payload)->assertUnprocessable()->assertJsonValidationErrors($missing);
    }

    $this->m->signAsRepresentative($this->manifest, null, ['signer_name' => 'Ana Ruiz', 'signer_document_type' => 'CC', 'signer_document_number' => '52123456'])->assertOk();

    $signature = ManifestLoadSignature::query()->sole();
    expect($signature->is_registered_contact)->toBeFalse()
        ->and($signature->person_id)->toBeNull()
        ->and($signature->signer_name)->toBe('Ana Ruiz')
        ->and(OrganizationContact::query()->count())->toBe($contacts)
        ->and(Person::query()->count())->toBe($people);
});

test('FR-007: PNG vacío o falso -> 422 en signature_png', function (string $fixture) {
    $this->m->signAsRepresentative($this->manifest, null, ['signature_png' => ManifestLoadScenario::signaturePng($fixture)])
        ->assertUnprocessable()->assertJsonValidationErrors('signature_png');

    expect(ManifestLoadSignature::query()->count())->toBe(0);
})->with(['empty.png', 'fake.png', 'signature.svg']);

test('FR-005: el conductor antes que el encargado -> 422; un rol repetido -> 422', function () {
    $this->m->signAsDriver($this->manifest)->assertUnprocessable()
        ->assertJsonPath('errors.role.0', 'Primero firma el encargado del Generador.');

    $this->m->signAsRepresentative($this->manifest)->assertOk();
    $this->m->signAsRepresentative($this->manifest)->assertUnprocessable()
        ->assertJsonPath('errors.role.0', 'Este rol ya firmó.');
});

test('R3.4: el conductor firma con su ficha e ignora lo que mande el cliente', function () {
    $this->m->signAsRepresentative($this->manifest)->assertOk();
    $this->m->signAsDriver($this->manifest, null, ['signer_name' => 'Otro', 'signer_document_number' => '999', 'person_id' => $this->m->contactA->id])->assertOk();

    $driver = ManifestLoadSignature::query()->where('signer_role', 'DRIVER')->sole();
    $person = $this->m->s->driver->person;

    expect($driver->person_id)->toBe($person->id)
        ->and($driver->signer_name)->toBe($person->full_name)
        ->and($driver->signer_document_number)->toBe($person->document_number);
});

test('RN-MAN-016/P10: hora del servidor, quién la registró, su organización, IP y user agent', function () {
    Carbon::setTestNow('2026-11-12 15:24:10 UTC');

    $this->m->signAsRepresentative($this->manifest, null, ['signed_at' => '2020-01-01T00:00:00Z'])->assertOk();

    $signature = ManifestLoadSignature::query()->sole();
    expect($signature->signed_at->toJSON())->toBe('2026-11-12T15:24:10.000000Z')
        // Spec 014 (T067): la registra el conductor del recorrido desde su cuenta.
        ->and($signature->recorded_by)->toBe($this->m->s->driverUser->id)
        ->and($signature->recorded_by_organization_id)->toBe($this->m->s->gestor->id)
        ->and($signature->ip_address)->toBe('127.0.0.1')
        ->and($signature->user_agent)->toBe('PestBrowser/1.0');
});

test('FR-020/M1: el transportador sin manifest_loads.sign, otra organización y el personal de EcoLink -> 403', function () {
    $this->m->signAsRepresentative($this->manifest, actorWithSeededRoles(['OPERACIONES'], $this->m->s->gestor->id))->assertForbidden();
    $this->m->signAsRepresentative($this->manifest, actorWithSeededRoles(['ADMINISTRADOR'], Organization::factory()->create()->id))->assertForbidden();
    $this->m->signAsRepresentative($this->manifest, $this->m->s->generatorBUser)->assertForbidden();

    // Cuarta ronda (M1): EcoLink no firma en ningún rol.
    $this->m->signAsRepresentative($this->manifest, $this->m->s->staffUser())->assertForbidden();
    $this->m->signAsRepresentative($this->manifest)->assertOk();
    $this->m->signAsDriver($this->manifest, $this->m->s->staffUser())->assertForbidden();
    expect(ManifestLoadSignature::query()->sole()->capture_mode)->toBe('ON_SITE');
});

test('R3.7: expected_version viejo -> 409 con el manifiesto; content_hash distinto -> 409', function () {
    $this->m->signAsRepresentative($this->manifest, null, ['expected_version' => 7])
        ->assertStatus(409)->assertJsonPath('manifest_load.id', $this->manifest->id)->assertJsonPath('manifest_load.version', 1);

    $this->m->signAsRepresentative($this->manifest, null, ['content_hash' => str_repeat('f', 64)])->assertStatus(409);

    expect(ManifestLoadSignature::query()->count())->toBe(0);
});

test('R3.5: fuera de GENERATED o PARTIALLY_SIGNED -> 422', function () {
    $signed = $this->m->signBoth($this->manifest);

    $this->actingAs($this->m->s->driverUser)->postJson("/api/admin/manifest-loads/{$signed->id}/signatures", [
        'expected_version' => $signed->version, 'role' => 'DRIVER', 'signature_png' => ManifestLoadScenario::signaturePng(),
    ])->assertUnprocessable()->assertJsonValidationErrors('manifest_status');
});

test('contracts: POST /sign responde 410', function () {
    $this->actingAs($this->m->s->gestorUser)->postJson("/api/admin/manifest-loads/{$this->manifest->id}/sign", ['signer_type' => 'DRIVER'])
        ->assertStatus(410)->assertJsonPath('message', 'Use /signatures.');

    expect(ManifestLoad::query()->find($this->manifest->id)->statusCode())->toBe('GENERATED');
});

test('T034: la firma número 21 en un minuto -> 429', function () {
    for ($i = 0; $i < 20; $i++) {
        $this->actingAs($this->m->s->gestorUser)->postJson("/api/admin/manifest-loads/{$this->manifest->id}/signatures", ['role' => 'DRIVER']);
    }

    $this->actingAs($this->m->s->gestorUser)->postJson("/api/admin/manifest-loads/{$this->manifest->id}/signatures", ['role' => 'DRIVER'])->assertStatus(429);
});

test('FR-006: el tipo de documento es una lista cerrada (CC, CE, TI, PA, PEP, PPT, NIT); otro valor -> 422', function (string $type) {
    $this->m->signAsRepresentative($this->manifest, null, ['signer_name' => 'Ana Ruiz', 'signer_document_type' => $type, 'signer_document_number' => '52123456'])
        ->assertUnprocessable()->assertJsonValidationErrors('signer_document_type');

    expect(ManifestLoadSignature::query()->count())->toBe(0);
})->with(['RC', 'cc', 'Cédula', 'XX']);

test('FR-006: cada tipo de la lista se acepta', function (string $type) {
    $this->m->signAsRepresentative($this->manifest, null, ['signer_name' => 'Ana Ruiz', 'signer_document_type' => $type, 'signer_document_number' => '52123456'])->assertOk();

    expect(ManifestLoadSignature::query()->sole()->signer_document_type)->toBe($type);
})->with(['CC', 'CE', 'TI', 'PA', 'PEP', 'PPT', 'NIT']);
