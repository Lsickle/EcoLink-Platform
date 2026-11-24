<?php

use App\Models\Branch;
use App\Models\Conciliation;
use App\Models\Organization;
use App\Models\UnloadReception;
use App\Models\UnloadReceptionGroup;
use App\Models\UnloadReceptionGroupItem;
use App\Models\User;
use App\Models\Waste;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

// Spec 020 (data-model §0–§4, research R1, R2 y R6, T002): catálogo
// `weight_distribution_statuses` del motor (D-WF-06), `weight_distributions`
// (una por descargue, FR-004), `weight_distribution_groups` (base congelada,
// FR-001), `weight_distribution_lines` (base certificable) y
// `weight_distribution_imports`, con sus CHECK, UNIQUE y triggers de
// inmutabilidad (FR-010).

/** Ejecuta la sentencia en un savepoint para que el error no aborte la transacción del test. */
function wd20Fails(callable $statement, ?string $message = null): void
{
    expect(fn () => DB::transaction($statement))->toThrow(QueryException::class, $message);
}

function wd20StatusId(string $code): int
{
    return DB::table('weight_distribution_statuses')->insertGetId([
        'uuid' => (string) Str::uuid(),
        'tenant_organization_id' => Organization::factory()->create()->id,
        'code' => $code,
        'name' => $code,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

/** @return array<string, mixed> */
function wd20DistributionRow(array $overrides = []): array
{
    $reception = UnloadReception::factory()->create(['status' => UnloadReception::STATUS_CLOSED, 'closed_at' => now()]);

    return array_replace([
        'uuid' => (string) Str::uuid(),
        'tenant_organization_id' => $reception->tenant_organization_id,
        'unload_reception_id' => $reception->id,
        'carrier_organization_id' => $reception->tenant_organization_id,
        'receiving_organization_id' => $reception->receiving_organization_id,
        'mode' => 'SUBGESTOR',
        'weight_distribution_status_id' => wd20StatusId('DRAFT'),
        'structure_hash' => str_repeat('a', 64),
        'created_at' => now(),
        'updated_at' => now(),
    ], $overrides);
}

/** @return array{distribution: int, group: int, line: int} */
function wd20Distribution(): array
{
    $row = wd20DistributionRow();
    $distributionId = DB::table('weight_distributions')->insertGetId($row);
    $receptionGroup = UnloadReceptionGroup::factory()->create(['unload_reception_id' => $row['unload_reception_id']]);
    $groupId = DB::table('weight_distribution_groups')->insertGetId(wd20GroupRow($distributionId, $receptionGroup->id));
    $lineId = DB::table('weight_distribution_lines')->insertGetId(wd20LineRow($distributionId, $groupId, $receptionGroup));

    return ['distribution' => $distributionId, 'group' => $groupId, 'line' => $lineId];
}

/** @return array<string, mixed> */
function wd20GroupRow(int $distributionId, int $receptionGroupId, array $overrides = []): array
{
    return array_replace([
        'weight_distribution_id' => $distributionId,
        'unload_reception_group_id' => $receptionGroupId,
        'base_kg' => '100.000',
        'base_source' => 'SCALE',
        'conciliation_id' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ], $overrides);
}

/** @return array<string, mixed> */
function wd20LineRow(int $distributionId, int $groupId, UnloadReceptionGroup $receptionGroup, array $overrides = []): array
{
    $generator = Organization::factory()->create();

    return array_replace([
        'weight_distribution_id' => $distributionId,
        'weight_distribution_group_id' => $groupId,
        'unload_reception_group_item_id' => $overrides['unload_reception_group_item_id']
            ?? UnloadReceptionGroupItem::factory()->create(['unload_reception_group_id' => $receptionGroup->id])->id,
        'generator_organization_id' => $generator->id,
        'generator_branch_id' => Branch::factory()->create(['organization_id' => $generator->id])->id,
        'waste_id' => Waste::factory()->create()->id,
        'suggested_kg' => '100.000',
        'quantity_kg' => '100.000',
        'created_at' => now(),
        'updated_at' => now(),
    ], $overrides);
}

function wd20Confirm(int $distributionId): void
{
    DB::table('weight_distributions')->where('id', $distributionId)->update([
        'weight_distribution_status_id' => wd20StatusId('CONFIRMED'),
        'confirmed_at' => now(),
        'confirmed_by_user_id' => User::factory()->create()->id,
        'version' => 2,
    ]);
}

test('spec 020 R2: weight_distribution_statuses tiene las columnas del catálogo del motor y UNIQUE (tenant, code)', function () {
    expect(Schema::hasColumns('weight_distribution_statuses', [
        'id', 'uuid', 'tenant_organization_id', 'code', 'name', 'description', 'sort_order', 'is_initial', 'is_final',
        'color_hex', 'icon', 'is_active', 'metadata', 'created_at', 'updated_at', 'deleted_at',
    ]))->toBeTrue();

    $tenant = Organization::factory()->create();
    $row = ['tenant_organization_id' => $tenant->id, 'code' => 'DRAFT', 'name' => 'Borrador', 'created_at' => now(), 'updated_at' => now()];
    DB::table('weight_distribution_statuses')->insert([...$row, 'uuid' => (string) Str::uuid()]);

    wd20Fails(fn () => DB::table('weight_distribution_statuses')->insert([...$row, 'uuid' => (string) Str::uuid()]));
});

test('spec 020 data-model: las tablas tienen las columnas de data-model', function () {
    expect(Schema::hasColumns('weight_distributions', [
        'id', 'uuid', 'tenant_organization_id', 'unload_reception_id', 'carrier_organization_id', 'receiving_organization_id',
        'mode', 'weight_distribution_status_id', 'structure_hash', 'version', 'draft_saved_at', 'draft_saved_by',
        'confirmed_at', 'confirmed_by_user_id', 'created_by_trigger_user_id', 'created_at', 'updated_at',
    ]))->toBeTrue()
        ->and(Schema::hasColumns('weight_distribution_groups', [
            'id', 'weight_distribution_id', 'unload_reception_group_id', 'base_kg', 'base_source', 'conciliation_id', 'created_at', 'updated_at',
        ]))->toBeTrue()
        ->and(Schema::hasColumns('weight_distribution_lines', [
            'id', 'weight_distribution_id', 'weight_distribution_group_id', 'unload_reception_group_item_id', 'generator_organization_id',
            'generator_branch_id', 'waste_id', 'suggested_kg', 'quantity_kg', 'created_at', 'updated_at',
        ]))->toBeTrue()
        ->and(Schema::hasColumns('weight_distribution_imports', [
            'id', 'uuid', 'weight_distribution_id', 'uploaded_by', 'original_filename', 'file_sha256', 'status', 'error_count',
            'errors', 'created_at',
        ]))->toBeTrue();
});

test('spec 020 FR-004: una sola distribución vigente por descargue', function () {
    $row = wd20DistributionRow();
    DB::table('weight_distributions')->insert($row);

    wd20Fails(fn () => DB::table('weight_distributions')->insert([...$row, 'uuid' => (string) Str::uuid()]), 'weight_distributions_current_reception_unique');
});

test('spec 020 R3: mode solo SUBGESTOR o AUTOMATIC; confirmed_by_user_id solo en SUBGESTOR', function () {
    wd20Fails(fn () => DB::table('weight_distributions')->insert(wd20DistributionRow(['mode' => 'OTHER'])), 'weight_distributions_mode_check');

    $user = User::factory()->create();
    wd20Fails(fn () => DB::table('weight_distributions')->insert(wd20DistributionRow([
        'mode' => 'AUTOMATIC', 'confirmed_at' => now(), 'confirmed_by_user_id' => $user->id,
    ])), 'weight_distributions_confirmed_by_check');

    DB::table('weight_distributions')->insert(wd20DistributionRow(['mode' => 'AUTOMATIC', 'confirmed_at' => now()]));
    DB::table('weight_distributions')->insert(wd20DistributionRow(['mode' => 'SUBGESTOR', 'confirmed_at' => now(), 'confirmed_by_user_id' => $user->id]));

    expect(DB::table('weight_distributions')->count())->toBe(2);
});

test('spec 020 FR-010: un borrador se actualiza y se confirma; una distribución confirmada no cambia y ninguna se borra', function () {
    $ids = wd20Distribution();
    $id = $ids['distribution'];

    DB::table('weight_distributions')->where('id', $id)->update(['draft_saved_at' => now(), 'version' => 2]);
    wd20Fails(fn () => DB::table('weight_distributions')->where('id', $id)->delete(), 'weight_distributions');

    wd20Confirm($id);

    wd20Fails(fn () => DB::table('weight_distributions')->where('id', $id)->update(['version' => 9]), 'confirmada');
    wd20Fails(fn () => DB::table('weight_distributions')->where('id', $id)->update(['updated_at' => now()->addMinute()]), 'confirmada');
    wd20Fails(fn () => DB::table('weight_distributions')->where('id', $id)->delete(), 'weight_distributions');
});

test('spec 020 FR-001: la base de un grupo es única por grupo de la 015, no negativa y de origen AGREED o SCALE', function () {
    $ids = wd20Distribution();
    $receptionGroupId = DB::table('weight_distribution_groups')->where('id', $ids['group'])->value('unload_reception_group_id');
    $other = UnloadReceptionGroup::factory()->create();

    wd20Fails(fn () => DB::table('weight_distribution_groups')->insert(wd20GroupRow($ids['distribution'], $receptionGroupId)), 'weight_distribution_groups_distribution_group_unique');
    wd20Fails(fn () => DB::table('weight_distribution_groups')->insert(wd20GroupRow($ids['distribution'], $other->id, ['base_kg' => '-0.001'])), 'weight_distribution_groups_base_kg_check');
    wd20Fails(fn () => DB::table('weight_distribution_groups')->insert(wd20GroupRow($ids['distribution'], $other->id, ['base_source' => 'OTHER'])), 'weight_distribution_groups_base_source_check');
    wd20Fails(fn () => DB::table('weight_distribution_groups')->insert(wd20GroupRow($ids['distribution'], $other->id, ['base_source' => 'AGREED'])), 'weight_distribution_groups_agreed_conciliation_check');

    $conciliation = Conciliation::factory()->agreed('95.000')->create(['unload_reception_group_id' => $other->id]);
    DB::table('weight_distribution_groups')->insert(wd20GroupRow($ids['distribution'], $other->id, [
        'base_source' => 'AGREED', 'base_kg' => '95.000', 'conciliation_id' => $conciliation->id,
    ]));

    expect(DB::table('weight_distribution_groups')->where('weight_distribution_id', $ids['distribution'])->count())->toBe(2);
});

test('spec 020 FR-001: la base de un grupo queda congelada: sin UPDATE ni DELETE, aun en borrador', function () {
    $ids = wd20Distribution();

    wd20Fails(fn () => DB::table('weight_distribution_groups')->where('id', $ids['group'])->update(['base_kg' => '1.000']), 'weight_distribution_groups');
    wd20Fails(fn () => DB::table('weight_distribution_groups')->where('id', $ids['group'])->delete(), 'weight_distribution_groups');
});

test('spec 020 R5: una línea por línea del grupo de la 015, con sugerencia y cantidad no negativas', function () {
    $ids = wd20Distribution();
    $line = DB::table('weight_distribution_lines')->find($ids['line']);
    $receptionGroup = UnloadReceptionGroup::query()->findOrFail(
        DB::table('weight_distribution_groups')->where('id', $ids['group'])->value('unload_reception_group_id'),
    );

    wd20Fails(fn () => DB::table('weight_distribution_lines')->insert(wd20LineRow($ids['distribution'], $ids['group'], $receptionGroup, [
        'unload_reception_group_item_id' => $line->unload_reception_group_item_id,
    ])), 'weight_distribution_lines_distribution_item_unique');
    wd20Fails(fn () => DB::table('weight_distribution_lines')->insert(wd20LineRow($ids['distribution'], $ids['group'], $receptionGroup, ['suggested_kg' => '-1.000'])), 'weight_distribution_lines_suggested_kg_check');
    wd20Fails(fn () => DB::table('weight_distribution_lines')->insert(wd20LineRow($ids['distribution'], $ids['group'], $receptionGroup, ['quantity_kg' => '-1.000'])), 'weight_distribution_lines_quantity_kg_check');
    wd20Fails(fn () => DB::table('weight_distribution_lines')->insert(wd20LineRow($ids['distribution'], $ids['group'], $receptionGroup, ['suggested_kg' => null])), 'suggested_kg');
});

test('spec 020 FR-008: el borrador admite celdas vacías (quantity_kg NULL)', function () {
    $ids = wd20Distribution();
    $receptionGroup = UnloadReceptionGroup::query()->findOrFail(
        DB::table('weight_distribution_groups')->where('id', $ids['group'])->value('unload_reception_group_id'),
    );

    $lineId = DB::table('weight_distribution_lines')->insertGetId(wd20LineRow($ids['distribution'], $ids['group'], $receptionGroup, ['quantity_kg' => null]));
    DB::table('weight_distribution_lines')->where('id', $ids['line'])->update(['quantity_kg' => null]);

    expect(DB::table('weight_distribution_lines')->where('id', $lineId)->value('quantity_kg'))->toBeNull()
        ->and(DB::table('weight_distribution_lines')->where('id', $ids['line'])->value('quantity_kg'))->toBeNull();
});

test('spec 020 FR-010: las líneas de un borrador cambian; las de una distribución confirmada no cambian ni se borran', function () {
    $ids = wd20Distribution();

    DB::table('weight_distribution_lines')->where('id', $ids['line'])->update(['quantity_kg' => '60.500']);
    expect(DB::table('weight_distribution_lines')->where('id', $ids['line'])->value('quantity_kg'))->toBe('60.500');

    wd20Confirm($ids['distribution']);

    wd20Fails(fn () => DB::table('weight_distribution_lines')->where('id', $ids['line'])->update(['quantity_kg' => '1.000']), 'confirmada');
    wd20Fails(fn () => DB::table('weight_distribution_lines')->where('id', $ids['line'])->delete(), 'confirmada');
});

test('spec 020 R7: el registro de cargas solo admite ACCEPTED o REJECTED y no se modifica ni se borra', function () {
    $ids = wd20Distribution();
    $row = [
        'weight_distribution_id' => $ids['distribution'],
        'uploaded_by' => User::factory()->create()->id,
        'original_filename' => 'distribucion.xlsx',
        'file_sha256' => str_repeat('b', 64),
        'error_count' => 0,
        'created_at' => now(),
    ];

    wd20Fails(fn () => DB::table('weight_distribution_imports')->insert([...$row, 'uuid' => (string) Str::uuid(), 'status' => 'OTHER']), 'weight_distribution_imports_status_check');

    $importId = DB::table('weight_distribution_imports')->insertGetId([...$row, 'uuid' => (string) Str::uuid(), 'status' => 'ACCEPTED']);

    wd20Fails(fn () => DB::table('weight_distribution_imports')->where('id', $importId)->update(['status' => 'REJECTED']), 'weight_distribution_imports');
    wd20Fails(fn () => DB::table('weight_distribution_imports')->where('id', $importId)->delete(), 'weight_distribution_imports');
});
