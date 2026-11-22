<?php

use App\Models\Organization;
use App\Models\User;
use App\Models\Waste;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

// Spec 018 (T002, data-model, research R1, R4, R9): tablas de la carga masiva
// de Residuos en segundo plano. Gap de esquema-bd declarado en R9 (se refleja
// en T024). Prefijo `s018`.

/** Ejecuta la sentencia en un savepoint para que el error no aborte la transacción del test. */
function s018Fails(callable $statement, ?string $message = null): void
{
    expect(fn () => DB::transaction($statement))->toThrow(QueryException::class, $message);
}

/** @return array<string, mixed> */
function s018ImportRow(array $overrides = []): array
{
    $organization = Organization::factory()->create();
    $user = User::factory()->create(['tenant_organization_id' => $organization->id]);

    return array_replace([
        'uuid' => (string) Str::uuid(),
        'uploader_organization_id' => $organization->id,
        'acting_organization_id' => $organization->id,
        'created_by' => $user->id,
        'status' => 'QUEUED',
        'original_filename' => 'residuos.xlsx',
        'file_sha256' => str_repeat('a', 64),
        'file_size_bytes' => 1024,
        'storage_disk' => 'bulk_imports',
        'stored_path' => 'x.xlsx',
        'created_at' => now(),
        'updated_at' => now(),
    ], $overrides);
}

test('spec 018 T002 waste_bulk_imports tiene las columnas de data-model y sus defaults', function () {
    expect(Schema::hasColumns('waste_bulk_imports', [
        'id', 'uuid', 'uploader_organization_id', 'acting_organization_id', 'created_by', 'status',
        'original_filename', 'file_sha256', 'file_size_bytes', 'storage_disk', 'stored_path', 'file_purged_at',
        'total_rows', 'total_valid_rows', 'next_row_index', 'processed_rows', 'created_count', 'error_count',
        'parse_errors', 'failure_reason', 'failed_at_row', 'request_ip', 'request_user_agent',
        'started_at', 'finished_at', 'created_at', 'updated_at',
    ]))->toBeTrue();

    // Sin uuid: lo pone el DEFAULT gen_random_uuid().
    $id = DB::table('waste_bulk_imports')->insertGetId(array_diff_key(s018ImportRow(), ['uuid' => true]));
    $row = DB::table('waste_bulk_imports')->find($id);

    expect(Str::isUuid($row->uuid))->toBeTrue()
        ->and($row->next_row_index)->toBe(0)
        ->and($row->processed_rows)->toBe(0)
        ->and($row->created_count)->toBe(0)
        ->and($row->error_count)->toBe(0)
        ->and($row->total_rows)->toBeNull()
        ->and($row->total_valid_rows)->toBeNull()
        ->and(json_decode($row->parse_errors, true))->toBe([]);
});

test('spec 018 T002 R4 waste_bulk_imports admite uploader_organization_id NULL (staff)', function () {
    $id = DB::table('waste_bulk_imports')->insertGetId(s018ImportRow(['uploader_organization_id' => null]));

    expect(DB::table('waste_bulk_imports')->where('id', $id)->value('uploader_organization_id'))->toBeNull();
});

test('spec 018 T002 waste_bulk_imports rechaza un status fuera del CHECK y un uuid repetido', function () {
    s018Fails(fn () => DB::table('waste_bulk_imports')->insert(s018ImportRow(['status' => 'RUNNING'])), 'waste_bulk_imports_status_check');

    $uuid = (string) Str::uuid();
    DB::table('waste_bulk_imports')->insert(s018ImportRow(['uuid' => $uuid]));
    s018Fails(fn () => DB::table('waste_bulk_imports')->insert(s018ImportRow(['uuid' => $uuid])));
});

test('spec 018 T002 waste_bulk_imports tiene los índices de historial y limpieza', function () {
    $indexes = collect(Schema::getIndexes('waste_bulk_imports'))->pluck('name');

    expect($indexes)->toContain(
        'waste_bulk_imports_created_by_created_at_index',
        'waste_bulk_imports_uploader_organization_id_created_at_index',
        'waste_bulk_imports_acting_organization_id_created_at_index',
        'waste_bulk_imports_created_at_index',
    );
});

test('spec 018 T002 R1 waste_bulk_import_items: UNIQUE (carga, row_index), CHECK de outcome, cascade y waste_id SET NULL', function () {
    $importId = DB::table('waste_bulk_imports')->insertGetId(s018ImportRow());
    $waste = Waste::factory()->create();

    $item = fn (array $overrides = []) => array_replace([
        'waste_bulk_import_id' => $importId,
        'row_index' => 0,
        'excel_row' => 2,
        'outcome' => 'CREATED',
        'waste_id' => $waste->id,
        'waste_name' => 'Aceite usado',
        'waste_code' => 'RES-0001',
        'branch_name' => null,
        'waste_danger_name' => 'Tóxico',
        'created_at' => now(),
    ], $overrides);

    DB::table('waste_bulk_import_items')->insert($item());

    s018Fails(fn () => DB::table('waste_bulk_import_items')->insert($item()), 'waste_bulk_import_items_import_row_unique');
    s018Fails(fn () => DB::table('waste_bulk_import_items')->insert($item(['row_index' => 1, 'outcome' => 'LINKED_EXISTING'])), 'waste_bulk_import_items_outcome_check');

    // Un residuo borrado después no rompe el historial (data-model).
    DB::table('wastes')->where('id', $waste->id)->delete();
    expect(DB::table('waste_bulk_import_items')->where('waste_bulk_import_id', $importId)->value('waste_id'))->toBeNull()
        ->and(DB::table('waste_bulk_import_items')->where('waste_bulk_import_id', $importId)->value('waste_name'))->toBe('Aceite usado');

    DB::table('waste_bulk_imports')->where('id', $importId)->delete();

    expect(DB::table('waste_bulk_import_items')->where('waste_bulk_import_id', $importId)->exists())->toBeFalse();
});
