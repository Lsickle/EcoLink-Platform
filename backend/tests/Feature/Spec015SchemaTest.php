<?php

use App\Models\Branch;
use App\Models\BusinessRole;
use App\Models\File;
use App\Models\ManifestUnload;
use App\Models\Organization;
use App\Models\OrganizationBusinessRole;
use App\Models\Person;
use App\Models\Treatment;
use App\Models\TransportRoute;
use App\Models\TransportRouteStop;
use App\Models\TransportScheduleItem;
use App\Models\UnloadRequest;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

// Spec 015 (data-model §1–6, research R1, R3–R6, T002): recepción por punto
// de descargue, sus grupos tratamiento + gestor (decisión 1) y su trazabilidad
// a residuos (FR-017); columnas nuevas e inmutabilidad de manifest_unloads
// (aclaración 6); firmas de solo inserción; tolerancia por gestor (FR-009).

/** Ejecuta la sentencia en un savepoint para que el error no aborte la transacción del test. */
function s15Fails(callable $statement, ?string $message = null): void
{
    expect(fn () => DB::transaction($statement))->toThrow(QueryException::class, $message);
}

/** @return array<string, mixed> */
function s15ReceptionRow(array $overrides = []): array
{
    $route = TransportRoute::factory()->create();
    $plant = Branch::factory()->create();
    $stop = TransportRouteStop::factory()->unload($plant)->create(['transport_route_id' => $route->id, 'stop_sequence' => 2]);

    return array_replace([
        'tenant_organization_id' => $route->organization_id,
        'transport_route_id' => $route->id,
        'transport_route_stop_id' => $stop->id,
        'unload_request_id' => UnloadRequest::factory()->create()->id,
        'receiving_branch_id' => $plant->id,
        'receiving_organization_id' => $plant->organization_id,
        'mode' => 'PLATFORM',
        'status' => 'OPEN',
        'created_at' => now(),
        'updated_at' => now(),
    ], $overrides);
}

/** @return array<string, mixed> */
function s15GroupRow(int $receptionId, array $overrides = []): array
{
    return array_replace([
        'unload_reception_id' => $receptionId,
        'treatment_id' => Treatment::factory()->create()->id,
        'gestor_organization_id' => Organization::factory()->create()->id,
        'waste_count' => 2,
        'generator_count' => 1,
        'loaded_weight_kg' => '100.000',
        'created_at' => now(),
        'updated_at' => now(),
    ], $overrides);
}

function s15File(string $entityType, int $entityId, string $category): File
{
    $name = Str::uuid()->toString();

    return File::query()->create([
        'entity_type' => $entityType, 'entity_id' => $entityId, 'file_category' => $category,
        'original_filename' => "{$name}.png", 'stored_filename' => "{$name}.png", 'file_extension' => 'png',
        'mime_type' => 'image/png', 'file_size_bytes' => 10, 'file_hash_sha256' => hash('sha256', $name),
        'storage_provider' => 'manifests', 'storage_path' => "manifests/x/{$name}.png", 'visibility_level' => 'INTERNAL',
        'is_active' => true, 'uploaded_at' => now(),
    ]);
}

/** @return array<string, mixed> */
function s15SignatureRow(ManifestUnload $manifest, array $overrides = []): array
{
    return array_replace([
        'tenant_organization_id' => $manifest->tenant_organization_id,
        'manifest_unload_id' => $manifest->id,
        'signer_role' => 'RECEIVER',
        'person_id' => Person::factory()->create()->id,
        'is_registered_contact' => true,
        'signer_name' => 'Ana Ruiz',
        'signer_document_type' => 'CC',
        'signer_document_number' => '52123456',
        'signature_file_id' => s15File('MANIFEST_UNLOAD', $manifest->id, 'SIGNATURE')->id,
        'signature_sha256' => str_repeat('a', 64),
        'signed_content_hash' => str_repeat('b', 64),
        'recorded_by' => User::factory()->create()->id,
        'recorded_by_organization_id' => $manifest->receiving_organization_id,
        'capture_mode' => 'ON_SITE',
        'created_at' => now(),
    ], $overrides);
}

test('data-model §1: columnas y valores por defecto de unload_receptions (R1, R4)', function () {
    expect(Schema::hasColumns('unload_receptions', [
        'id', 'uuid', 'tenant_organization_id', 'transport_route_id', 'transport_route_stop_id', 'unload_request_id',
        'receiving_branch_id', 'receiving_organization_id', 'mode', 'status', 'declared_by', 'declared_at',
        'weighed_by', 'weighed_at', 'closed_at', 'requires_conciliation', 'manifest_unload_id', 'observations',
        'version', 'created_at', 'updated_at',
    ]))->toBeTrue();

    $id = DB::table('unload_receptions')->insertGetId(s15ReceptionRow());
    $row = DB::table('unload_receptions')->find($id);

    expect($row->uuid)->not->toBeNull()
        ->and($row->requires_conciliation)->toBeFalse()
        ->and($row->version)->toBe(1);
});

test('data-model §1: una recepción por parada y CHECKs de modo y estado (R4)', function () {
    $row = s15ReceptionRow();
    DB::table('unload_receptions')->insert($row);

    // UNIQUE transport_route_stop_id
    s15Fails(fn () => DB::table('unload_receptions')->insert($row));

    s15Fails(fn () => DB::table('unload_receptions')->insert(s15ReceptionRow(['mode' => 'MIXED'])));
    s15Fails(fn () => DB::table('unload_receptions')->insert(s15ReceptionRow(['status' => 'PENDING'])));
    // WEIGHED solo en PLATFORM
    s15Fails(fn () => DB::table('unload_receptions')->insert(s15ReceptionRow(['mode' => 'EXTERNAL', 'status' => 'WEIGHED'])));
    // el manifiesto de descargue solo en PLATFORM (FR-015)
    $manifest = ManifestUnload::factory()->create();
    s15Fails(fn () => DB::table('unload_receptions')->insert(s15ReceptionRow(['mode' => 'EXTERNAL', 'manifest_unload_id' => $manifest->id])));

    foreach (['OPEN', 'DECLARED', 'CLOSED'] as $status) {
        DB::table('unload_receptions')->insert(s15ReceptionRow(['mode' => 'EXTERNAL', 'status' => $status]));
    }
    DB::table('unload_receptions')->insert(s15ReceptionRow(['status' => 'WEIGHED', 'manifest_unload_id' => $manifest->id]));

    // un manifiesto en una sola recepción
    s15Fails(fn () => DB::table('unload_receptions')->insert(s15ReceptionRow(['manifest_unload_id' => $manifest->id])));
});

test('data-model §2: grupos tratamiento + gestor con UNIQUE y CHECKs de lo declarado (decisión 1, FR-002, R3)', function () {
    expect(Schema::hasColumns('unload_reception_groups', [
        'id', 'unload_reception_id', 'treatment_id', 'gestor_organization_id', 'waste_count', 'generator_count',
        'loaded_weight_kg', 'missing_weight_count', 'declared_unload_kg', 'partial_reason', 'remaining_kg',
        'received_weight_kg', 'discrepancy_kg', 'discrepancy_percentage', 'tolerance_percent',
        'tolerance_source_organization_id', 'requires_conciliation', 'pending_unload',
    ]))->toBeTrue();

    $receptionId = DB::table('unload_receptions')->insertGetId(s15ReceptionRow());
    $base = s15GroupRow($receptionId);
    $groupId = DB::table('unload_reception_groups')->insertGetId($base);
    $group = DB::table('unload_reception_groups')->find($groupId);

    expect($group->missing_weight_count)->toBe(0)
        ->and($group->remaining_kg)->toBe('0.000')
        ->and($group->requires_conciliation)->toBeFalse()
        ->and($group->pending_unload)->toBeFalse();

    // UNIQUE (unload_reception_id, treatment_id, gestor_organization_id)
    s15Fails(fn () => DB::table('unload_reception_groups')->insert($base));

    $fresh = fn (array $overrides) => s15GroupRow($receptionId, $overrides);

    // declarado entre 0 y lo cargado; nunca más (FR-002)
    s15Fails(fn () => DB::table('unload_reception_groups')->insert($fresh(['declared_unload_kg' => '100.001', 'remaining_kg' => '0'])));
    s15Fails(fn () => DB::table('unload_reception_groups')->insert($fresh(['declared_unload_kg' => '-1', 'remaining_kg' => '101'])));
    // parcial exige motivo
    s15Fails(fn () => DB::table('unload_reception_groups')->insert($fresh(['declared_unload_kg' => '60', 'remaining_kg' => '40'])));
    s15Fails(fn () => DB::table('unload_reception_groups')->insert($fresh(['declared_unload_kg' => '60', 'remaining_kg' => '40', 'partial_reason' => '   '])));
    // remanente = cargado − declarado
    s15Fails(fn () => DB::table('unload_reception_groups')->insert($fresh(['declared_unload_kg' => '60', 'remaining_kg' => '10', 'partial_reason' => 'Tambor con fuga'])));

    DB::table('unload_reception_groups')->insert($fresh(['declared_unload_kg' => '100', 'remaining_kg' => '0']));
    DB::table('unload_reception_groups')->insert($fresh(['declared_unload_kg' => '60', 'remaining_kg' => '40', 'partial_reason' => 'Tambor con fuga']));
    DB::table('unload_reception_groups')->insert($fresh(['declared_unload_kg' => '0', 'remaining_kg' => '100', 'partial_reason' => 'No cumple condiciones']));

    // Revisión spec 015 (hallazgo 3): con residuos sin peso se declara más de lo cargado y el remanente es 0 (nunca negativo).
    s15Fails(fn () => DB::table('unload_reception_groups')->insert($fresh(['missing_weight_count' => 1, 'declared_unload_kg' => '120', 'remaining_kg' => '-20'])));
    DB::table('unload_reception_groups')->insert($fresh(['missing_weight_count' => 1, 'declared_unload_kg' => '120', 'remaining_kg' => '0']));
});

test('data-model §3: ítems del grupo trazables al residuo, únicos por grupo (FR-017)', function () {
    expect(Schema::hasColumns('unload_reception_group_items', [
        'id', 'unload_reception_group_id', 'transport_schedule_item_id', 'loaded_weight_kg', 'unloaded_weight_kg',
    ]))->toBeTrue();

    $receptionId = DB::table('unload_receptions')->insertGetId(s15ReceptionRow());
    $groupId = DB::table('unload_reception_groups')->insertGetId(s15GroupRow($receptionId));
    $item = TransportScheduleItem::factory()->create();
    $row = ['unload_reception_group_id' => $groupId, 'transport_schedule_item_id' => $item->id, 'loaded_weight_kg' => null, 'created_at' => now(), 'updated_at' => now()];

    DB::table('unload_reception_group_items')->insert($row);

    s15Fails(fn () => DB::table('unload_reception_group_items')->insert($row));
});

test('data-model §4: columnas nuevas de manifest_unloads (R6)', function () {
    expect(Schema::hasColumns('manifest_unloads', [
        'transport_route_stop_id', 'content_snapshot', 'content_hash', 'document_hash', 'pdf_sha256',
        'template_version', 'signed_at', 'retention_until', 'version',
    ]))->toBeTrue();

    expect(ManifestUnload::factory()->create()->fresh()->version)->toBe(1);
});

test('data-model §4: el CHECK unload_request_id o manifest_load_id sigue (flujo de la Fase 5)', function () {
    s15Fails(fn () => ManifestUnload::factory()->create(['unload_request_id' => null, 'manifest_load_id' => null]), 'manifest_unloads_load_or_request_check');
});

test('data-model §4: índice activo por (unload_request_id, COALESCE(transport_route_stop_id, 0))', function () {
    $index = DB::selectOne("SELECT indexdef FROM pg_indexes WHERE indexname = 'manifest_unloads_active_unique'");

    expect($index)->not->toBeNull()
        ->and($index->indexdef)->toContain('COALESCE(transport_route_stop_id, (0)::bigint)')
        ->and($index->indexdef)->toContain('is_active');

    $request = UnloadRequest::factory()->create();
    $stopA = TransportRouteStop::factory()->unload()->create(['stop_sequence' => 2]);
    $stopB = TransportRouteStop::factory()->unload()->create(['stop_sequence' => 3]);

    // Flujo viejo: uno activo por UR sin parada.
    ManifestUnload::factory()->create(['unload_request_id' => $request->id]);
    s15Fails(fn () => ManifestUnload::factory()->create(['unload_request_id' => $request->id]));

    // Recorrido: dos descargues en la misma planta comparten UR, uno por parada.
    ManifestUnload::factory()->create(['unload_request_id' => $request->id, 'transport_route_stop_id' => $stopA->id]);
    ManifestUnload::factory()->create(['unload_request_id' => $request->id, 'transport_route_stop_id' => $stopB->id]);
    s15Fails(fn () => ManifestUnload::factory()->create(['unload_request_id' => $request->id, 'transport_route_stop_id' => $stopA->id]));

    // Inactivo no cuenta.
    ManifestUnload::factory()->create(['unload_request_id' => $request->id, 'transport_route_stop_id' => $stopA->id, 'is_active' => false]);
});

test('aclaración 6: el trigger protege snapshot, huellas y PDF una vez fijados (patrón 013)', function () {
    $manifest = ManifestUnload::factory()->create();
    $pdf = s15File('MANIFEST_UNLOAD', $manifest->id, 'MANIFEST_PDF');

    $manifest->forceFill(['content_snapshot' => ['groups' => []], 'content_hash' => str_repeat('c', 64), 'template_version' => 'v1'])->save();

    s15Fails(fn () => $manifest->fresh()->forceFill(['content_snapshot' => ['groups' => [1]]])->save(), 'documento inmutable');
    s15Fails(fn () => $manifest->fresh()->forceFill(['content_hash' => str_repeat('d', 64)])->save(), 'documento inmutable');
    s15Fails(fn () => $manifest->fresh()->forceFill(['content_hash' => null])->save(), 'documento inmutable');

    // La huella del documento exige el PDF y su huella de bytes.
    s15Fails(fn () => $manifest->fresh()->forceFill(['document_hash' => str_repeat('e', 64)])->save());

    $manifest->fresh()->forceFill([
        'document_hash' => str_repeat('e', 64), 'pdf_file_id' => $pdf->id, 'pdf_sha256' => str_repeat('f', 64),
        'signed_at' => now(), 'retention_until' => now()->addYears(5)->toDateString(),
    ])->save();

    s15Fails(fn () => $manifest->fresh()->forceFill(['document_hash' => str_repeat('0', 64)])->save(), 'documento inmutable');
    s15Fails(fn () => $manifest->fresh()->forceFill(['pdf_sha256' => str_repeat('0', 64)])->save(), 'documento inmutable');
    s15Fails(fn () => $manifest->fresh()->forceFill(['pdf_file_id' => s15File('MANIFEST_UNLOAD', $manifest->id, 'MANIFEST_PDF')->id])->save(), 'documento inmutable');
    s15Fails(fn () => $manifest->fresh()->forceFill(['signed_at' => now()->addDay()])->save(), 'documento inmutable');
    s15Fails(fn () => $manifest->fresh()->forceFill(['retention_until' => now()->addYears(9)->toDateString()])->save(), 'documento inmutable');

    // El resto de la fila (estado, observaciones) sigue editable.
    $manifest->fresh()->forceFill(['observations' => 'Recibido', 'version' => 2])->save();
    expect($manifest->fresh()->observations)->toBe('Recibido');
});

test('Fase 5: el flujo viejo sigue actualizando firmas por marca de tiempo y totales en estados tempranos', function () {
    $manifest = ManifestUnload::factory()->create();

    $manifest->forceFill(['received_total_weight_kg' => '120.5', 'receiver_signed_at' => now()])->save();
    $manifest->fresh()->forceFill(['driver_signed_at' => now(), 'received_total_weight_kg' => '121'])->save();
    $manifest->fresh()->delete();

    expect(ManifestUnload::withTrashed()->find($manifest->id)->driver_signed_at)->not->toBeNull();
});

test('data-model §5: manifest_unload_signatures es solo inserción, con sus CHECKs (aclaración 6)', function () {
    expect(Schema::hasColumns('manifest_unload_signatures', [
        'id', 'uuid', 'tenant_organization_id', 'manifest_unload_id', 'signer_role', 'person_id', 'is_registered_contact',
        'signer_name', 'signer_document_type', 'signer_document_number', 'signature_file_id', 'signature_sha256',
        'signed_content_hash', 'signed_at', 'recorded_by', 'recorded_by_organization_id', 'capture_mode',
        'signer_capacity', 'ip_address', 'user_agent', 'created_at',
    ]))->toBeTrue()
        ->and(Schema::hasColumn('manifest_unload_signatures', 'updated_at'))->toBeFalse();

    $manifest = ManifestUnload::factory()->create();
    DB::table('manifest_unload_signatures')->insert(s15SignatureRow($manifest));

    // UNIQUE (manifest_unload_id, signer_role)
    s15Fails(fn () => DB::table('manifest_unload_signatures')->insert(s15SignatureRow($manifest)));

    $other = ManifestUnload::factory()->create();
    $invalid = [
        ['signer_role' => 'GENERATOR_REPRESENTATIVE'],
        ['signer_role' => 'DRIVER', 'signer_capacity' => 'CONDUCTOR'],
        ['person_id' => null],                                                  // is_registered_contact = (person_id IS NOT NULL)
        ['capture_mode' => 'PHONE'],
        ['signer_capacity' => 'CONDUCTOR'],                                     // la calidad solo en CARRIER
        ['signer_role' => 'CARRIER'],                                           // CARRIER exige calidad
        ['signer_role' => 'CARRIER', 'signer_capacity' => 'COPILOTO'],
        ['signer_role' => 'CARRIER', 'signer_capacity' => 'AUXILIAR', 'person_id' => null, 'is_registered_contact' => false],
    ];

    foreach ($invalid as $overrides) {
        s15Fails(fn () => DB::table('manifest_unload_signatures')->insert(s15SignatureRow($other, $overrides)));
    }

    DB::table('manifest_unload_signatures')->insert(s15SignatureRow($other, ['signer_role' => 'CARRIER', 'signer_capacity' => 'AUXILIAR']));

    s15Fails(fn () => DB::table('manifest_unload_signatures')->where('manifest_unload_id', $manifest->id)->update(['signer_name' => 'Otra']), 'solo de inserción');
    s15Fails(fn () => DB::table('manifest_unload_signatures')->where('manifest_unload_id', $manifest->id)->delete(), 'solo de inserción');

    // Un manifiesto firmado no se borra (físico ni lógico).
    s15Fails(fn () => DB::table('manifest_unloads')->where('id', $manifest->id)->delete(), 'no se borra');
    s15Fails(fn () => $manifest->fresh()->delete(), 'no se borra');
});

test('data-model §6: tolerancia por rol de negocio entre 0 y 100, NULL permitido (FR-009, R5)', function () {
    expect(Schema::hasColumn('organization_business_roles', 'unload_tolerance_percent'))->toBeTrue();

    $role = OrganizationBusinessRole::query()->create([
        'organization_id' => Organization::factory()->create()->id,
        'business_role_id' => BusinessRole::factory()->create()->id,
    ]);

    expect($role->fresh()->unload_tolerance_percent)->toBeNull();

    foreach (['0', '2.5', '100'] as $value) {
        DB::table('organization_business_roles')->where('id', $role->id)->update(['unload_tolerance_percent' => $value]);
    }

    s15Fails(fn () => DB::table('organization_business_roles')->where('id', $role->id)->update(['unload_tolerance_percent' => '-0.01']));
    s15Fails(fn () => DB::table('organization_business_roles')->where('id', $role->id)->update(['unload_tolerance_percent' => '100.01']));
});

test('R6: document_sequences admite MANIFEST_UNLOAD', function () {
    DB::table('document_sequences')->insert([
        'organization_id' => Organization::factory()->create()->id, 'sequence_code' => 'MANIFEST_UNLOAD', 'year' => 2026,
        'last_value' => 1, 'created_at' => now(), 'updated_at' => now(),
    ]);

    expect(DB::table('document_sequences')->where('sequence_code', 'MANIFEST_UNLOAD')->count())->toBe(1);
});
