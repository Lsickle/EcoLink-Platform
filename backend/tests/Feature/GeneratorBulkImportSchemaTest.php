<?php

use App\Models\Organization;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

// Spec 001 (data-model, research R1, R3, R5, T003): tablas de la carga masiva
// en segundo plano y huella del token de invitación. Gap de esquema-bd
// declarado en R9 (se refleja en T039).

/** Ejecuta la sentencia en un savepoint para que el error no aborte la transacción del test. */
function s001Fails(callable $statement, ?string $message = null): void
{
    expect(fn () => DB::transaction($statement))->toThrow(QueryException::class, $message);
}

/** @return array<string, mixed> */
function s001ImportRow(array $overrides = []): array
{
    $organization = Organization::factory()->create();
    $user = User::factory()->create(['tenant_organization_id' => $organization->id]);

    return array_replace([
        'uuid' => (string) Str::uuid(),
        'tenant_organization_id' => $organization->id,
        'acting_organization_id' => $organization->id,
        'created_by' => $user->id,
        'status' => 'QUEUED',
        'original_filename' => 'generadores.xlsx',
        'file_sha256' => str_repeat('a', 64),
        'file_size_bytes' => 1024,
        'storage_disk' => 'bulk_imports',
        'stored_path' => 'x.xlsx',
        'created_at' => now(),
        'updated_at' => now(),
    ], $overrides);
}

test('spec 001 T003 generator_bulk_imports tiene las columnas de data-model y sus defaults', function () {
    expect(Schema::hasColumns('generator_bulk_imports', [
        'id', 'uuid', 'tenant_organization_id', 'acting_organization_id', 'created_by', 'link_as', 'status',
        'original_filename', 'file_sha256', 'file_size_bytes', 'storage_disk', 'stored_path', 'file_purged_at',
        'total_rows', 'total_groups', 'next_group_index', 'processed_rows', 'created_count',
        'linked_existing_count', 'error_count', 'parse_errors', 'failure_reason', 'failed_at_row',
        'request_ip', 'request_user_agent', 'started_at', 'finished_at', 'created_at', 'updated_at',
    ]))->toBeTrue();

    $id = DB::table('generator_bulk_imports')->insertGetId(s001ImportRow());
    $row = DB::table('generator_bulk_imports')->find($id);

    expect($row->next_group_index)->toBe(0)
        ->and($row->processed_rows)->toBe(0)
        ->and($row->created_count)->toBe(0)
        ->and($row->linked_existing_count)->toBe(0)
        ->and($row->error_count)->toBe(0)
        ->and(json_decode($row->parse_errors, true))->toBe([]);
});

test('spec 001 T003 generator_bulk_imports rechaza un status fuera del CHECK y un uuid repetido', function () {
    s001Fails(fn () => DB::table('generator_bulk_imports')->insert(s001ImportRow(['status' => 'RUNNING'])), 'generator_bulk_imports_status_check');

    $uuid = (string) Str::uuid();
    DB::table('generator_bulk_imports')->insert(s001ImportRow(['uuid' => $uuid]));
    s001Fails(fn () => DB::table('generator_bulk_imports')->insert(s001ImportRow(['uuid' => $uuid])));
});

test('spec 001 T003 generator_bulk_import_items: UNIQUE (carga, group_index), CHECK de outcome y cascade', function () {
    $importId = DB::table('generator_bulk_imports')->insertGetId(s001ImportRow());

    $item = fn (array $overrides = []) => array_replace([
        'generator_bulk_import_id' => $importId,
        'group_index' => 0,
        'first_row' => 2,
        'outcome' => 'ERROR',
        'tax_id' => '900111222',
        'legal_name' => 'ACME S.A.S.',
        'error_message' => 'x',
        'created_at' => now(),
    ], $overrides);

    DB::table('generator_bulk_import_items')->insert($item());
    expect(DB::table('generator_bulk_import_items')->where('generator_bulk_import_id', $importId)->value('branches_created'))->toBe(0);

    s001Fails(fn () => DB::table('generator_bulk_import_items')->insert($item()), 'generator_bulk_import_items_import_group_unique');
    s001Fails(fn () => DB::table('generator_bulk_import_items')->insert($item(['group_index' => 1, 'outcome' => 'SKIPPED'])), 'generator_bulk_import_items_outcome_check');

    DB::table('generator_bulk_imports')->where('id', $importId)->delete();

    expect(DB::table('generator_bulk_import_items')->where('generator_bulk_import_id', $importId)->exists())->toBeFalse();
});

test('spec 001 T003 R5 user_invitations.token_lookup es CHAR(64) NULL UNIQUE', function () {
    expect(Schema::hasColumn('user_invitations', 'token_lookup'))->toBeTrue()
        ->and(Schema::getColumnType('user_invitations', 'token_lookup'))->toBe('bpchar');

    $row = fn (?string $lookup = null) => [
        'user_id' => User::factory()->create()->id,
        'token_hash' => 'x',
        'token_lookup' => $lookup,
        'expires_at' => now()->addDay(),
    ];

    DB::table('user_invitations')->insert($row());
    DB::table('user_invitations')->insert($row());

    DB::table('user_invitations')->insert($row(str_repeat('b', 64)));
    s001Fails(fn () => DB::table('user_invitations')->insert($row(str_repeat('b', 64))), 'user_invitations_token_lookup_unique');
});
