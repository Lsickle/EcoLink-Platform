<?php

use App\Models\File;
use App\Models\ManifestLoad;
use App\Models\Organization;
use App\Models\Person;
use App\Models\User;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PlatformOrganizationSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

// Spec 013 (data-model, T009): columnas nuevas de manifest_loads, firmas,
// envíos, document_sequences (P5) y triggers de inmutabilidad (RN-MAN-017,
// RN-MAN-019, RN-MAN-022).

beforeEach(function () {
    $this->seed(OrganizationStatusSeeder::class);
    $this->seed(PlatformOrganizationSeeder::class);
});

function schemaManifestFile(ManifestLoad $manifest, string $category = 'MANIFEST_PDF'): File
{
    $name = Str::uuid()->toString();

    return File::query()->create([
        'tenant_organization_id' => $manifest->tenant_organization_id,
        'entity_type' => 'MANIFEST_LOAD', 'entity_id' => $manifest->id, 'file_category' => $category,
        'original_filename' => "{$name}.pdf", 'stored_filename' => "{$name}.pdf", 'file_extension' => 'pdf',
        'mime_type' => 'application/pdf', 'file_size_bytes' => 10, 'file_hash_sha256' => hash('sha256', $name),
        'storage_provider' => 'manifests', 'storage_path' => "manifests/x/{$name}.pdf", 'visibility_level' => 'INTERNAL',
        'is_active' => true, 'uploaded_at' => now(),
    ]);
}

/** @return array<string, mixed> */
function schemaSignatureRow(ManifestLoad $manifest, array $overrides = []): array
{
    $user = User::factory()->create();

    return array_replace([
        'tenant_organization_id' => $manifest->tenant_organization_id,
        'manifest_load_id' => $manifest->id,
        'signer_role' => 'GENERATOR_REPRESENTATIVE',
        'person_id' => null,
        'is_registered_contact' => false,
        'signer_name' => 'Ana Ruiz',
        'signer_document_type' => 'CC',
        'signer_document_number' => '52123456',
        'signature_file_id' => schemaManifestFile($manifest, 'SIGNATURE')->id,
        'signature_sha256' => str_repeat('a', 64),
        'signed_content_hash' => str_repeat('b', 64),
        'recorded_by' => $user->id,
        'recorded_by_organization_id' => $manifest->carrier_organization_id,
        'capture_mode' => 'ON_SITE',
        'created_at' => now(),
    ], $overrides);
}

test('data-model: las 13 columnas nuevas de manifest_loads y generator_signer_person_id NULL-able', function () {
    expect(Schema::hasColumns('manifest_loads', [
        'transport_route_stop_id', 'version', 'content_snapshot', 'content_hash', 'document_hash', 'template_version',
        'collected_at', 'signed_at', 'retention_until', 'voided_at', 'voided_by', 'void_reason', 'replaced_by_manifest_load_id',
    ]))->toBeTrue();

    $nullable = DB::selectOne("SELECT is_nullable FROM information_schema.columns WHERE table_name = 'manifest_loads' AND column_name = 'generator_signer_person_id'");
    expect($nullable->is_nullable)->toBe('YES');

    $manifest = ManifestLoad::factory()->create(['generator_signer_person_id' => null]);
    expect($manifest->fresh()->version)->toBe(1);

    expect(DB::selectOne("SELECT 1 AS ok FROM pg_indexes WHERE indexname = 'manifest_loads_active_unique'"))->not->toBeNull();
});

test('data-model: CHECKs de manifest_loads (huella exige PDF, anulación, reemplazo)', function () {
    $manifest = ManifestLoad::factory()->create();

    expect(fn () => DB::transaction(fn () => $manifest->fresh()->forceFill(['document_hash' => str_repeat('c', 64)])->save()))->toThrow(QueryException::class);
    expect(fn () => DB::transaction(fn () => $manifest->fresh()->forceFill(['voided_at' => now()])->save()))->toThrow(QueryException::class);
    expect(fn () => DB::transaction(fn () => $manifest->fresh()->forceFill(['voided_at' => now(), 'void_reason' => 'x', 'is_active' => true])->save()))->toThrow(QueryException::class);
    expect(fn () => DB::transaction(fn () => $manifest->fresh()->forceFill(['replaced_by_manifest_load_id' => $manifest->id])->save()))->toThrow(QueryException::class);

    $manifest->fresh()->forceFill(['voided_at' => now(), 'void_reason' => 'x', 'is_active' => false])->save();
    expect($manifest->fresh()->voided_at)->not->toBeNull();
});

test('RN-MAN-017: manifest_load_signatures es solo inserción y tiene sus CHECKs (P9)', function () {
    $manifest = ManifestLoad::factory()->create();
    $person = Person::factory()->create();

    DB::table('manifest_load_signatures')->insert(schemaSignatureRow($manifest));

    // UNIQUE (manifest_load_id, signer_role)
    expect(fn () => DB::transaction(fn () => DB::table('manifest_load_signatures')->insert(schemaSignatureRow($manifest))))->toThrow(QueryException::class);

    $other = ManifestLoad::factory()->create();
    $invalid = [
        ['signer_role' => 'WITNESS'],
        ['signer_role' => 'DRIVER'],                                        // DRIVER exige person_id
        ['person_id' => $person->id, 'is_registered_contact' => false],     // is_registered_contact = (person_id IS NOT NULL)
        ['capture_mode' => 'PHONE'],
        // Spec 014 (T067, data-model §7): la firma del transportador en sitio lleva su calidad, de la lista cerrada,
        // y solo ella la lleva (T068: la remota del transportador ya es válida, sin calidad).
        ['signer_role' => 'DRIVER', 'person_id' => $person->id, 'is_registered_contact' => true],
        ['signer_role' => 'DRIVER', 'person_id' => $person->id, 'is_registered_contact' => true, 'signer_capacity' => 'COPILOTO'],
        ['signer_role' => 'DRIVER', 'person_id' => $person->id, 'is_registered_contact' => true, 'capture_mode' => 'REMOTE', 'signer_capacity' => 'CONDUCTOR'],
        ['signer_capacity' => 'AUXILIAR'],
    ];

    foreach ($invalid as $overrides) {
        expect(fn () => DB::transaction(fn () => DB::table('manifest_load_signatures')->insert(schemaSignatureRow($other, $overrides))))
            ->toThrow(QueryException::class);
    }

    DB::table('manifest_load_signatures')->insert(schemaSignatureRow($other, ['signer_role' => 'DRIVER', 'person_id' => $person->id, 'is_registered_contact' => true, 'signer_capacity' => 'AUXILIAR']));

    expect(fn () => DB::transaction(fn () => DB::table('manifest_load_signatures')->where('manifest_load_id', $manifest->id)->update(['signer_name' => 'Otra'])))
        ->toThrow(QueryException::class, 'RN-MAN-017');
    expect(fn () => DB::transaction(fn () => DB::table('manifest_load_signatures')->where('manifest_load_id', $manifest->id)->delete()))
        ->toThrow(QueryException::class, 'RN-MAN-017');
});

test('P5: document_sequences con PK compuesta y CHECKs', function () {
    $organization = Organization::factory()->create();
    $row = ['organization_id' => $organization->id, 'sequence_code' => 'MANIFEST_LOAD', 'year' => 2026, 'last_value' => 1, 'created_at' => now(), 'updated_at' => now()];

    DB::table('document_sequences')->insert($row);

    expect(fn () => DB::transaction(fn () => DB::table('document_sequences')->insert($row)))->toThrow(QueryException::class);
    expect(fn () => DB::transaction(fn () => DB::table('document_sequences')->insert([...$row, 'year' => 2027, 'last_value' => -1])))->toThrow(QueryException::class);
    expect(fn () => DB::transaction(fn () => DB::table('document_sequences')->insert([...$row, 'year' => 2027, 'sequence_code' => 'INVOICE'])))->toThrow(QueryException::class);
    expect(fn () => DB::transaction(fn () => DB::table('document_sequences')->insert([...$row, 'year' => 1999])))->toThrow(QueryException::class);
});

test('RN-180: envíos con correo único por envío (sin importar mayúsculas) y NO_EMAIL sin correo', function () {
    $manifest = ManifestLoad::factory()->create();
    $deliveryId = DB::table('manifest_load_deliveries')->insertGetId([
        'tenant_organization_id' => $manifest->tenant_organization_id, 'manifest_load_id' => $manifest->id,
        'kind' => 'INITIAL', 'requested_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    $recipient = fn (array $overrides) => array_replace([
        'delivery_id' => $deliveryId, 'email' => 'Ana@Clinica.co', 'display_name' => 'Ana', 'source' => 'SIGNER',
        'status' => 'QUEUED', 'created_at' => now(), 'updated_at' => now(),
    ], $overrides);

    DB::table('manifest_load_delivery_recipients')->insert($recipient([]));

    expect(fn () => DB::transaction(fn () => DB::table('manifest_load_delivery_recipients')->insert($recipient(['email' => 'ana@clinica.co']))))->toThrow(QueryException::class);
    expect(fn () => DB::transaction(fn () => DB::table('manifest_load_delivery_recipients')->insert($recipient(['email' => 'x@y.co', 'status' => 'NO_EMAIL']))))->toThrow(QueryException::class);

    DB::table('manifest_load_delivery_recipients')->insert($recipient(['email' => null, 'status' => 'NO_EMAIL']));
    DB::table('manifest_load_delivery_recipients')->insert($recipient(['email' => null, 'status' => 'NO_EMAIL', 'display_name' => 'Otro']));

    expect(DB::table('manifest_load_delivery_recipients')->count())->toBe(3);
});

test('RN-MAN-019: el trigger impide cambiar PDF, huellas o instantánea ya fijados y borrar un manifiesto con firmas', function () {
    $manifest = ManifestLoad::factory()->create();
    $pdf = schemaManifestFile($manifest);
    $manifest->forceFill([
        'content_snapshot' => ['a' => 1], 'content_hash' => str_repeat('1', 64),
        'pdf_file_id' => $pdf->id, 'document_hash' => str_repeat('2', 64), 'pdf_sha256' => str_repeat('5', 64),
    ])->save();

    foreach ([
        ['pdf_file_id' => schemaManifestFile($manifest)->id],
        ['document_hash' => str_repeat('3', 64)],
        ['content_hash' => str_repeat('4', 64)],
        ['content_snapshot' => ['a' => 2]],
    ] as $change) {
        expect(fn () => DB::transaction(fn () => ManifestLoad::query()->whereKey($manifest->id)->update(
            collect($change)->map(fn ($value) => is_array($value) ? json_encode($value) : $value)->all()
        )))->toThrow(QueryException::class, 'RN-MAN-019');
    }

    // Lo demás sigue editable (p. ej. la anulación).
    $manifest->forceFill(['voided_at' => now(), 'void_reason' => 'Corrección', 'is_active' => false])->save();

    DB::table('manifest_load_signatures')->insert(schemaSignatureRow($manifest));

    expect(fn () => DB::transaction(fn () => DB::table('manifest_loads')->where('id', $manifest->id)->delete()))->toThrow(QueryException::class);
    expect(fn () => DB::transaction(fn () => DB::table('manifest_loads')->where('id', $manifest->id)->update(['deleted_at' => now()])))->toThrow(QueryException::class, 'RN-MAN-022');
});
