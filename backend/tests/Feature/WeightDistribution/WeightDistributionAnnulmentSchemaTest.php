<?php

use App\Models\Branch;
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

// Spec 020 (US5, T052; data-model §6, research R13, FR-004, FR-010, FR-025,
// Clarification 21): migración `2026_11_24_000001`. Columnas de la anulación
// con sus CHECK, UNIQUE parcial sobre la vigente, UNIQUE de grupos y líneas
// compuestos con la distribución, y el trigger que solo deja pasar la
// anulación y después el enlace a la que la reemplazó. Rollback limpio.

/** Ejecuta la sentencia en un savepoint para que el error no aborte la transacción del test. */
function wd20anFails(callable $statement, ?string $message = null): void
{
    expect(fn () => DB::transaction($statement))->toThrow(QueryException::class, $message);
}

function wd20anStatusId(string $code): int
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

/**
 * Distribución confirmada (SUBGESTOR) con un grupo y una línea, armada por
 * SQL sobre una recepción cerrada.
 *
 * @return array{distribution: int, group: int, line: int, reception: int, receptionGroup: int, item: int}
 */
function wd20anConfirmed(?int $receptionId = null): array
{
    $reception = $receptionId === null
        ? UnloadReception::factory()->create(['status' => UnloadReception::STATUS_CLOSED, 'closed_at' => now()])
        : UnloadReception::query()->findOrFail($receptionId);

    $distributionId = DB::table('weight_distributions')->insertGetId([
        'uuid' => (string) Str::uuid(),
        'tenant_organization_id' => $reception->tenant_organization_id,
        'unload_reception_id' => $reception->id,
        'carrier_organization_id' => $reception->tenant_organization_id,
        'receiving_organization_id' => $reception->receiving_organization_id,
        'mode' => 'SUBGESTOR',
        'weight_distribution_status_id' => wd20anStatusId('DRAFT'),
        'structure_hash' => str_repeat('a', 64),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $receptionGroup = UnloadReceptionGroup::query()->where('unload_reception_id', $reception->id)->first()
        ?? UnloadReceptionGroup::factory()->create(['unload_reception_id' => $reception->id]);
    $item = UnloadReceptionGroupItem::query()->where('unload_reception_group_id', $receptionGroup->id)->first()
        ?? UnloadReceptionGroupItem::factory()->create(['unload_reception_group_id' => $receptionGroup->id]);

    $groupId = DB::table('weight_distribution_groups')->insertGetId([
        'weight_distribution_id' => $distributionId,
        'unload_reception_group_id' => $receptionGroup->id,
        'base_kg' => '100.000',
        'base_source' => 'SCALE',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $generator = Organization::factory()->create();
    $lineId = DB::table('weight_distribution_lines')->insertGetId([
        'weight_distribution_id' => $distributionId,
        'weight_distribution_group_id' => $groupId,
        'unload_reception_group_item_id' => $item->id,
        'generator_organization_id' => $generator->id,
        'generator_branch_id' => Branch::factory()->create(['organization_id' => $generator->id])->id,
        'waste_id' => Waste::factory()->create()->id,
        'suggested_kg' => '100.000',
        'quantity_kg' => '100.000',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    DB::table('weight_distributions')->where('id', $distributionId)->update([
        'weight_distribution_status_id' => wd20anStatusId('CONFIRMED'),
        'confirmed_at' => now(),
        'confirmed_by_user_id' => User::factory()->create()->id,
        'version' => 2,
    ]);

    return [
        'distribution' => $distributionId, 'group' => $groupId, 'line' => $lineId,
        'reception' => $reception->id, 'receptionGroup' => $receptionGroup->id, 'item' => $item->id,
    ];
}

/** @return array<string, mixed> */
function wd20anAnnulment(array $overrides = []): array
{
    return array_replace([
        'weight_distribution_status_id' => wd20anStatusId('ANNULLED'),
        'annulled_at' => now(),
        'annulled_by_user_id' => User::factory()->create()->id,
        'annulment_reason' => 'Error de digitación en la sede 2.',
        'version' => 3,
        'updated_at' => now(),
    ], $overrides);
}

function wd20anMigration(): object
{
    return require database_path('migrations/2026_11_24_000001_add_annulment_to_weight_distributions.php');
}

test('spec 020 data-model §6: weight_distributions tiene las columnas de la anulación', function () {
    expect(Schema::hasColumns('weight_distributions', [
        'annulled_at', 'annulled_by_user_id', 'annulment_reason', 'replaced_by_distribution_id',
    ]))->toBeTrue();
});

test('spec 020 FR-025: la anulación va completa (fecha, usuario y motivo de 1 a 2000), solo sobre una confirmada', function () {
    $ids = wd20anConfirmed();
    $id = $ids['distribution'];

    wd20anFails(fn () => DB::table('weight_distributions')->where('id', $id)->update(wd20anAnnulment(['annulment_reason' => null])), 'weight_distributions_annulment_check');
    wd20anFails(fn () => DB::table('weight_distributions')->where('id', $id)->update(wd20anAnnulment(['annulled_by_user_id' => null])), 'weight_distributions_annulment_check');
    wd20anFails(fn () => DB::table('weight_distributions')->where('id', $id)->update(wd20anAnnulment(['annulment_reason' => ''])), 'weight_distributions_annulment_reason_check');
    wd20anFails(fn () => DB::table('weight_distributions')->where('id', $id)->update(wd20anAnnulment(['annulment_reason' => str_repeat('x', 2001)])), 'weight_distributions_annulment_reason_check');

    $reception = UnloadReception::factory()->create(['status' => UnloadReception::STATUS_CLOSED, 'closed_at' => now()]);
    wd20anFails(fn () => DB::table('weight_distributions')->insert([
        'uuid' => (string) Str::uuid(),
        'tenant_organization_id' => $reception->tenant_organization_id,
        'unload_reception_id' => $reception->id,
        'carrier_organization_id' => $reception->tenant_organization_id,
        'receiving_organization_id' => $reception->receiving_organization_id,
        'mode' => 'AUTOMATIC',
        'weight_distribution_status_id' => wd20anStatusId('ANNULLED'),
        'structure_hash' => str_repeat('a', 64),
        'annulled_at' => now(),
        'annulled_by_user_id' => User::factory()->create()->id,
        'annulment_reason' => 'Sin confirmar.',
        'created_at' => now(),
        'updated_at' => now(),
    ]), 'weight_distributions_annulled_confirmed_check');

    DB::table('weight_distributions')->where('id', $id)->update(wd20anAnnulment());

    expect(DB::table('weight_distributions')->where('id', $id)->value('annulled_at'))->not->toBeNull();
});

test('spec 020 FR-010 FR-025: el trigger solo permite pasar de confirmada a anulada, sin tocar nada más', function () {
    $id = wd20anConfirmed()['distribution'];

    wd20anFails(fn () => DB::table('weight_distributions')->where('id', $id)->update(wd20anAnnulment(['weight_distribution_status_id' => wd20anStatusId('DRAFT')])), 'confirmada');
    wd20anFails(fn () => DB::table('weight_distributions')->where('id', $id)->update([...wd20anAnnulment(), 'structure_hash' => str_repeat('b', 64)]), 'confirmada');
    wd20anFails(fn () => DB::table('weight_distributions')->where('id', $id)->update([...wd20anAnnulment(), 'confirmed_at' => now()->subDay()]), 'confirmada');
    wd20anFails(fn () => DB::table('weight_distributions')->where('id', $id)->update([...wd20anAnnulment(), 'mode' => 'AUTOMATIC', 'confirmed_by_user_id' => null]), 'confirmada');
    wd20anFails(fn () => DB::table('weight_distributions')->where('id', $id)->update([...wd20anAnnulment(), 'replaced_by_distribution_id' => $id]), 'confirmada');

    DB::table('weight_distributions')->where('id', $id)->update(wd20anAnnulment());

    expect(DB::table('weight_distributions')->where('id', $id)->value('version'))->toBe(3);
});

test('spec 020 FR-025: una anulada no cambia más, salvo fijar una sola vez la que la reemplazó (del mismo descargue)', function () {
    $annulled = wd20anConfirmed();
    $id = $annulled['distribution'];
    DB::table('weight_distributions')->where('id', $id)->update(wd20anAnnulment());

    wd20anFails(fn () => DB::table('weight_distributions')->where('id', $id)->update(['annulment_reason' => 'Otro motivo']), 'anulada');
    wd20anFails(fn () => DB::table('weight_distributions')->where('id', $id)->update(['version' => 9]), 'anulada');
    wd20anFails(fn () => DB::table('weight_distributions')->where('id', $id)->update(['annulled_at' => now()->addMinute()]), 'anulada');
    wd20anFails(fn () => DB::table('weight_distributions')->where('id', $id)->delete(), 'weight_distributions');

    $other = wd20anConfirmed()['distribution'];
    wd20anFails(fn () => DB::table('weight_distributions')->where('id', $id)->update(['replaced_by_distribution_id' => $other]), 'anulada');

    $replacement = wd20anConfirmed($annulled['reception']);
    DB::table('weight_distributions')->where('id', $id)->update(['replaced_by_distribution_id' => $replacement['distribution'], 'updated_at' => now()]);

    expect(DB::table('weight_distributions')->where('id', $id)->value('replaced_by_distribution_id'))->toBe($replacement['distribution']);

    wd20anFails(fn () => DB::table('weight_distributions')->where('id', $id)->update(['replaced_by_distribution_id' => $other]), 'anulada');
    wd20anFails(fn () => DB::table('weight_distributions')->where('id', $id)->update(['replaced_by_distribution_id' => null]), 'anulada');
});

test('spec 020 FR-025: replaced_by_distribution_id solo en una anulada y nunca ella misma', function () {
    $id = wd20anConfirmed()['distribution'];

    wd20anFails(fn () => DB::table('weight_distributions')->where('id', $id)->update(wd20anAnnulment(['replaced_by_distribution_id' => $id])));

    $draftReception = UnloadReception::factory()->create(['status' => UnloadReception::STATUS_CLOSED, 'closed_at' => now()]);
    wd20anFails(fn () => DB::table('weight_distributions')->insert([
        'uuid' => (string) Str::uuid(),
        'tenant_organization_id' => $draftReception->tenant_organization_id,
        'unload_reception_id' => $draftReception->id,
        'carrier_organization_id' => $draftReception->tenant_organization_id,
        'receiving_organization_id' => $draftReception->receiving_organization_id,
        'mode' => 'SUBGESTOR',
        'weight_distribution_status_id' => wd20anStatusId('DRAFT'),
        'structure_hash' => str_repeat('a', 64),
        'replaced_by_distribution_id' => $id,
        'created_at' => now(),
        'updated_at' => now(),
    ]), 'weight_distributions_replaced_by_check');
});

test('spec 020 FR-010: las líneas y grupos de una anulada siguen congelados', function () {
    $ids = wd20anConfirmed();
    DB::table('weight_distributions')->where('id', $ids['distribution'])->update(wd20anAnnulment());

    wd20anFails(fn () => DB::table('weight_distribution_lines')->where('id', $ids['line'])->update(['quantity_kg' => '1.000']), 'confirmada');
    wd20anFails(fn () => DB::table('weight_distribution_lines')->where('id', $ids['line'])->delete(), 'confirmada');
    wd20anFails(fn () => DB::table('weight_distribution_groups')->where('id', $ids['group'])->update(['base_kg' => '1.000']), 'weight_distribution_groups');
});

test('spec 020 FR-004: dos vigentes por descargue imposibles; una anulada y su reemplazo conviven', function () {
    $first = wd20anConfirmed();

    wd20anFails(fn () => wd20anConfirmed($first['reception']), 'weight_distributions_current_reception_unique');

    DB::table('weight_distributions')->where('id', $first['distribution'])->update(wd20anAnnulment());
    $second = wd20anConfirmed($first['reception']);

    expect(DB::table('weight_distributions')->where('unload_reception_id', $first['reception'])->count())->toBe(2)
        ->and(DB::table('weight_distribution_lines')->where('unload_reception_group_item_id', $first['item'])->count())->toBe(2);

    wd20anFails(fn () => DB::table('weight_distribution_lines')->insert([
        ...collect(DB::table('weight_distribution_lines')->find($second['line']))->except('id')->all(),
    ]), 'weight_distribution_lines_distribution_item_unique');
    wd20anFails(fn () => DB::table('weight_distribution_groups')->insert([
        ...collect(DB::table('weight_distribution_groups')->find($second['group']))->except('id')->all(),
    ]), 'weight_distribution_groups_distribution_group_unique');
});

test('spec 020 data-model §6: el rollback restaura el esquema anterior y se puede volver a aplicar', function () {
    $migration = wd20anMigration();
    $migration->down();

    expect(Schema::hasColumn('weight_distributions', 'annulled_at'))->toBeFalse()
        ->and(Schema::hasColumn('weight_distributions', 'replaced_by_distribution_id'))->toBeFalse();

    $ids = wd20anConfirmed();
    wd20anFails(fn () => wd20anConfirmed($ids['reception']), 'weight_distributions_unload_reception_id_unique');
    wd20anFails(fn () => DB::table('weight_distributions')->where('id', $ids['distribution'])->update(['version' => 9]), 'confirmada');

    $migration->up();

    expect(Schema::hasColumns('weight_distributions', ['annulled_at', 'annulled_by_user_id', 'annulment_reason', 'replaced_by_distribution_id']))->toBeTrue();
    DB::table('weight_distributions')->where('id', $ids['distribution'])->update(wd20anAnnulment());
    expect(DB::table('weight_distributions')->where('id', $ids['distribution'])->value('annulled_at'))->not->toBeNull();
});

/** Borrador (SUBGESTOR, DRAFT, sin confirmar) armado por SQL sobre una recepción cerrada. */
function wd20anDraft(): int
{
    $reception = UnloadReception::factory()->create(['status' => UnloadReception::STATUS_CLOSED, 'closed_at' => now()]);

    return DB::table('weight_distributions')->insertGetId([
        'uuid' => (string) Str::uuid(),
        'tenant_organization_id' => $reception->tenant_organization_id,
        'unload_reception_id' => $reception->id,
        'carrier_organization_id' => $reception->tenant_organization_id,
        'receiving_organization_id' => $reception->receiving_organization_id,
        'mode' => 'SUBGESTOR',
        'weight_distribution_status_id' => wd20anStatusId('DRAFT'),
        'structure_hash' => str_repeat('a', 64),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

test('spec 020 FR-010 FR-025 (T058 A1): un borrador no se anula ni se enlaza, ni siquiera confirmándolo en el mismo UPDATE', function () {
    $id = wd20anDraft();
    $confirmation = ['confirmed_at' => now(), 'confirmed_by_user_id' => User::factory()->create()->id, 'version' => 2];

    wd20anFails(fn () => DB::table('weight_distributions')->where('id', $id)->update([...$confirmation, ...wd20anAnnulment()]), 'borrador');
    wd20anFails(fn () => DB::table('weight_distributions')->where('id', $id)->update([
        ...$confirmation, ...wd20anAnnulment(['weight_distribution_status_id' => wd20anStatusId('CONFIRMED')]),
    ]), 'borrador');

    $other = wd20anConfirmed()['distribution'];
    wd20anFails(fn () => DB::table('weight_distributions')->where('id', $id)->update([
        ...$confirmation, ...wd20anAnnulment(), 'replaced_by_distribution_id' => $other,
    ]), 'borrador');

    wd20anFails(fn () => DB::table('weight_distributions')->where('id', $id)->update(['weight_distribution_status_id' => wd20anStatusId('ANNULLED')]), 'borrador');

    $draft = DB::table('weight_distributions')->find($id);
    expect($draft->annulled_at)->toBeNull()
        ->and($draft->confirmed_at)->toBeNull()
        ->and($draft->replaced_by_distribution_id)->toBeNull();

    DB::table('weight_distributions')->where('id', $id)->update([...$confirmation, 'weight_distribution_status_id' => wd20anStatusId('CONFIRMED')]);
    expect(DB::table('weight_distributions')->where('id', $id)->value('confirmed_at'))->not->toBeNull();
});
