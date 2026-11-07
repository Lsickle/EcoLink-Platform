<?php

use App\Models\Organization;
use App\Models\UnloadRequest;
use App\Models\User;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PlatformOrganizationSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Spec 009 (research R1/R3, data-model.md): destinatario escogido por el
// Generador (`target_organization_id`) y auditoría del primer paso de la
// aprobación en dos pasos (`intermediary_decided_by/at`). Columnas aditivas,
// NULL en las solicitudes que nacen de una programación (D-PRG-13, FR-026).

beforeEach(function () {
    $this->seed(OrganizationStatusSeeder::class);
    $this->seed(PlatformOrganizationSeeder::class);
});

test('spec 009 R1/R3: unload_requests tiene target_organization_id, intermediary_decided_by e intermediary_decided_at', function () {
    expect(Schema::hasColumns('unload_requests', [
        'target_organization_id', 'intermediary_decided_by', 'intermediary_decided_at',
    ]))->toBeTrue();
});

test('spec 009 R1/R3: las tres columnas nuevas admiten NULL', function () {
    $columns = collect(Schema::getColumns('unload_requests'))->keyBy('name');

    expect($columns['target_organization_id']['nullable'])->toBeTrue()
        ->and($columns['intermediary_decided_by']['nullable'])->toBeTrue()
        ->and($columns['intermediary_decided_at']['nullable'])->toBeTrue();
});

test('spec 009 R1: target_organization_id está indexada', function () {
    $indexed = collect(Schema::getIndexes('unload_requests'))
        ->contains(fn (array $index) => $index['columns'] === ['target_organization_id']);

    expect($indexed)->toBeTrue();
});

test('spec 009 R1: target_organization_id es FK a organizations', function () {
    $request = UnloadRequest::factory()->create();

    expect(fn () => DB::table('unload_requests')->where('id', $request->id)->update(['target_organization_id' => 999_999_999]))
        ->toThrow(QueryException::class);
});

test('spec 009 R3: intermediary_decided_by es FK a users', function () {
    $request = UnloadRequest::factory()->create();

    expect(fn () => DB::table('unload_requests')->where('id', $request->id)->update(['intermediary_decided_by' => 999_999_999]))
        ->toThrow(QueryException::class);
});

test('spec 009 R1/R3: una fila creada sin las columnas nuevas queda con NULL (FR-026)', function () {
    $request = UnloadRequest::factory()->create()->fresh();

    expect($request->target_organization_id)->toBeNull()
        ->and($request->intermediary_decided_by)->toBeNull()
        ->and($request->intermediary_decided_at)->toBeNull();
});

test('spec 009 R1/R3: las columnas aceptan una organización y un usuario reales', function () {
    $target = Organization::factory()->create();
    $user = User::factory()->create();
    $request = UnloadRequest::factory()->create();

    DB::table('unload_requests')->where('id', $request->id)->update([
        'target_organization_id' => $target->id,
        'intermediary_decided_by' => $user->id,
        'intermediary_decided_at' => now(),
    ]);

    $row = DB::table('unload_requests')->find($request->id);

    expect((int) $row->target_organization_id)->toBe($target->id)
        ->and((int) $row->intermediary_decided_by)->toBe($user->id)
        ->and($row->intermediary_decided_at)->not->toBeNull();
});

// Spec 009 (decisión 13, FR-014a): auxiliar opcional, mismo patrón que
// `transport_schedules.assistant_personnel_id` (migración 2026_09_30_000001).
test('spec 009 FR-014a: unload_requests.assistant_personnel_id existe y admite NULL', function () {
    $columns = collect(Schema::getColumns('unload_requests'))->keyBy('name');

    expect($columns)->toHaveKey('assistant_personnel_id')
        ->and($columns['assistant_personnel_id']['nullable'])->toBeTrue()
        ->and(UnloadRequest::factory()->create()->fresh()->assistant_personnel_id)->toBeNull();
});

test('spec 009 FR-014a: assistant_personnel_id es FK a transport_personnel con ON DELETE RESTRICT', function () {
    $foreignKey = collect(Schema::getForeignKeys('unload_requests'))
        ->first(fn (array $key) => $key['columns'] === ['assistant_personnel_id']);

    expect($foreignKey)->not->toBeNull()
        ->and($foreignKey['foreign_table'])->toBe('transport_personnel')
        ->and(strtolower((string) $foreignKey['on_delete']))->toBe('restrict');
});
