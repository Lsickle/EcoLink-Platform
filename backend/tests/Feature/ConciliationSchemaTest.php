<?php

use App\Models\Organization;
use App\Models\UnloadReception;
use App\Models\UnloadReceptionGroup;
use App\Models\User;
use App\Services\DocumentSequence;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

// Spec 019 (data-model §0–§2, research R1, R2 y R5, T002): catálogo
// `conciliation_statuses` del motor (D-WF-06), `conciliations` (una por
// grupo, FR-001) y `conciliation_proposals` (FR-005 a FR-008), con los CHECK
// de turno y acuerdo y los triggers de inmutabilidad (FR-010).

/** Ejecuta la sentencia en un savepoint para que el error no aborte la transacción del test. */
function c19Fails(callable $statement, ?string $message = null): void
{
    expect(fn () => DB::transaction($statement))->toThrow(QueryException::class, $message);
}

function c19StatusId(string $code): int
{
    $platform = Organization::factory()->create();

    return DB::table('conciliation_statuses')->insertGetId([
        'uuid' => (string) Str::uuid(),
        'tenant_organization_id' => $platform->id,
        'code' => $code,
        'name' => $code,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

/** @return array<string, mixed> */
function c19ConciliationRow(array $overrides = []): array
{
    $reception = UnloadReception::factory()->create(['status' => UnloadReception::STATUS_CLOSED, 'closed_at' => now()]);
    $group = UnloadReceptionGroup::factory()->create(['unload_reception_id' => $reception->id]);
    $opener = User::factory()->create();

    return array_replace([
        'uuid' => (string) Str::uuid(),
        'tenant_organization_id' => $reception->tenant_organization_id,
        'reference_number' => 'CNC-2026-'.str_pad((string) random_int(1, 999999), 6, '0', STR_PAD_LEFT),
        'unload_reception_group_id' => $group->id,
        'unload_reception_id' => $reception->id,
        'transport_route_id' => $reception->transport_route_id,
        'manifest_unload_id' => null,
        'carrier_organization_id' => $reception->tenant_organization_id,
        'receiving_organization_id' => $reception->receiving_organization_id,
        'mode' => 'BILATERAL',
        'conciliation_status_id' => c19StatusId('OPEN'),
        'awaiting_organization_id' => $reception->receiving_organization_id,
        'opened_by_user_id' => $opener->id,
        'opened_by_organization_id' => $reception->tenant_organization_id,
        'loaded_weight_kg' => '100.000',
        'declared_unload_kg' => '100.000',
        'received_weight_kg' => '90.000',
        'discrepancy_kg' => '-10.000',
        'discrepancy_percentage' => '-10.00',
        'tolerance_percent' => '2.00',
        'created_at' => now(),
        'updated_at' => now(),
    ], $overrides);
}

/** @return array<string, mixed> */
function c19ProposalRow(int $conciliationId, array $overrides = []): array
{
    $conciliation = DB::table('conciliations')->find($conciliationId);

    return array_replace([
        'uuid' => (string) Str::uuid(),
        'conciliation_id' => $conciliationId,
        'sequence' => 1,
        'proposed_by_user_id' => $conciliation->opened_by_user_id,
        'proposed_by_organization_id' => $conciliation->carrier_organization_id,
        'quantity_kg' => '95.000',
        'reason' => 'Diferencia por humedad.',
        'status' => 'PENDING',
        'created_at' => now(),
        'updated_at' => now(),
    ], $overrides);
}

/** @return array<string, mixed> */
function c19AgreedAttributes(array $row): array
{
    return [
        'agreed_quantity_kg' => '95.000',
        'agreed_at' => now(),
        'agreed_by_user_id' => $row['opened_by_user_id'],
        'agreed_by_organization_id' => $row['receiving_organization_id'],
        'awaiting_organization_id' => null,
    ];
}

test('spec 019 R2: conciliation_statuses tiene las columnas del catálogo del motor y UNIQUE (tenant, code)', function () {
    expect(Schema::hasColumns('conciliation_statuses', [
        'id', 'uuid', 'tenant_organization_id', 'code', 'name', 'description', 'sort_order', 'is_initial', 'is_final',
        'color_hex', 'icon', 'is_active', 'metadata', 'created_at', 'updated_at', 'deleted_at',
    ]))->toBeTrue();

    $tenant = Organization::factory()->create();
    $row = ['tenant_organization_id' => $tenant->id, 'code' => 'OPEN', 'name' => 'Abierta', 'created_at' => now(), 'updated_at' => now()];
    DB::table('conciliation_statuses')->insert([...$row, 'uuid' => (string) Str::uuid()]);

    c19Fails(fn () => DB::table('conciliation_statuses')->insert([...$row, 'uuid' => (string) Str::uuid()]));
});

test('spec 019 R1: conciliations y conciliation_proposals tienen las columnas de data-model', function () {
    expect(Schema::hasColumns('conciliations', [
        'id', 'uuid', 'tenant_organization_id', 'reference_number', 'unload_reception_group_id', 'unload_reception_id',
        'transport_route_id', 'manifest_unload_id', 'carrier_organization_id', 'receiving_organization_id', 'mode',
        'conciliation_status_id', 'awaiting_organization_id', 'opened_by_user_id', 'opened_by_organization_id',
        'loaded_weight_kg', 'declared_unload_kg', 'received_weight_kg', 'discrepancy_kg', 'discrepancy_percentage',
        'tolerance_percent', 'agreed_quantity_kg', 'agreed_at', 'agreed_by_user_id', 'agreed_by_organization_id',
        'version', 'created_at', 'updated_at',
    ]))->toBeTrue()
        ->and(Schema::hasColumns('conciliation_proposals', [
            'id', 'uuid', 'conciliation_id', 'sequence', 'proposed_by_user_id', 'proposed_by_organization_id',
            'quantity_kg', 'reason', 'status', 'responded_by_user_id', 'responded_by_organization_id', 'responded_at',
            'created_at', 'updated_at',
        ]))->toBeTrue();
});

test('spec 019 FR-001: una sola conciliación por grupo', function () {
    $row = c19ConciliationRow();
    DB::table('conciliations')->insert($row);

    c19Fails(fn () => DB::table('conciliations')->insert([
        ...$row, 'uuid' => (string) Str::uuid(), 'reference_number' => 'CNC-2026-999999',
    ]), 'conciliations_unload_reception_group_id_unique');
});

test('spec 019 R6: reference_number es único por organización transportadora', function () {
    $first = c19ConciliationRow(['reference_number' => 'CNC-2026-000001']);
    DB::table('conciliations')->insert($first);

    $second = c19ConciliationRow(['reference_number' => 'CNC-2026-000001']);
    // Otra transportadora: el mismo número es válido.
    DB::table('conciliations')->insert($second);

    $third = c19ConciliationRow(['reference_number' => 'CNC-2026-000001']);
    c19Fails(fn () => DB::table('conciliations')->insert([
        ...$third, 'tenant_organization_id' => $first['tenant_organization_id'],
    ]), 'conciliations_tenant_reference_unique');
});

test('spec 019 R3: mode solo BILATERAL o SINGLE_PARTY', function () {
    c19Fails(fn () => DB::table('conciliations')->insert(c19ConciliationRow(['mode' => 'OTHER'])), 'conciliations_mode_check');
});

test('spec 019 R2: sin acordar exige turno; acordada no tiene turno', function () {
    c19Fails(fn () => DB::table('conciliations')->insert(c19ConciliationRow(['awaiting_organization_id' => null])), 'conciliations_turn_check');

    $row = c19ConciliationRow();
    c19Fails(fn () => DB::table('conciliations')->insert([...$row, ...c19AgreedAttributes($row), 'awaiting_organization_id' => $row['carrier_organization_id']]), 'conciliations_turn_check');
});

test('spec 019 R2: agreed_* son todos NULL o todos NOT NULL', function () {
    $row = c19ConciliationRow();

    c19Fails(fn () => DB::table('conciliations')->insert([...$row, ...c19AgreedAttributes($row), 'agreed_by_user_id' => null]), 'conciliations_agreed_check');
    c19Fails(fn () => DB::table('conciliations')->insert([...c19ConciliationRow(), 'agreed_quantity_kg' => '10.000']), 'conciliations_agreed_check');
});

test('spec 019 R3: el turno es de la transportadora o de la receptora', function () {
    $stranger = Organization::factory()->create();

    c19Fails(fn () => DB::table('conciliations')->insert(c19ConciliationRow(['awaiting_organization_id' => $stranger->id])), 'conciliations_awaiting_party_check');
});

test('spec 019 R5: agreed_quantity_kg no es negativa (un 0 acordado sí vale)', function () {
    $row = c19ConciliationRow();
    c19Fails(fn () => DB::table('conciliations')->insert([...$row, ...c19AgreedAttributes($row), 'agreed_quantity_kg' => '-1.000']), 'conciliations_agreed_quantity_check');

    $zero = c19ConciliationRow();
    DB::table('conciliations')->insert([...$zero, ...c19AgreedAttributes($zero), 'agreed_quantity_kg' => '0.000']);

    expect(DB::table('conciliations')->where('uuid', $zero['uuid'])->value('agreed_quantity_kg'))->toBe('0.000');
});

test('spec 019 FR-010: una conciliación abierta se puede acordar (incluida la de una sola parte en la misma transacción)', function () {
    $row = c19ConciliationRow(['mode' => 'SINGLE_PARTY', 'awaiting_organization_id' => null]);
    $row['awaiting_organization_id'] = $row['carrier_organization_id'];

    DB::transaction(function () use ($row) {
        $id = DB::table('conciliations')->insertGetId($row);
        DB::table('conciliations')->where('id', $id)->update([...c19AgreedAttributes($row), 'agreed_by_organization_id' => $row['carrier_organization_id'], 'version' => 2]);
    });

    expect(DB::table('conciliations')->where('uuid', $row['uuid'])->value('agreed_at'))->not->toBeNull();
});

test('spec 019 FR-010: una conciliación acordada queda congelada y ninguna se puede borrar', function () {
    $row = c19ConciliationRow();
    $id = DB::table('conciliations')->insertGetId($row);

    // Abierta: el turno cambia (contrapropuesta) pero no se borra.
    DB::table('conciliations')->where('id', $id)->update(['awaiting_organization_id' => $row['carrier_organization_id'], 'version' => 2]);
    c19Fails(fn () => DB::table('conciliations')->where('id', $id)->delete(), 'conciliations');

    DB::table('conciliations')->where('id', $id)->update(c19AgreedAttributes($row));

    c19Fails(fn () => DB::table('conciliations')->where('id', $id)->update(['agreed_quantity_kg' => '1.000']), 'acordada');
    c19Fails(fn () => DB::table('conciliations')->where('id', $id)->update(['updated_at' => now()->addMinute()]), 'acordada');
    c19Fails(fn () => DB::table('conciliations')->where('id', $id)->delete(), 'conciliations');
});

test('spec 019 R5: el grupo de una conciliación no se puede borrar (FK RESTRICT)', function () {
    $row = c19ConciliationRow();
    DB::table('conciliations')->insert($row);

    c19Fails(fn () => DB::table('unload_reception_groups')->where('id', $row['unload_reception_group_id'])->delete());
});

test('spec 019 FR-005: CHECK de la propuesta (cantidad, motivo, respuesta, estado)', function () {
    $id = DB::table('conciliations')->insertGetId(c19ConciliationRow());

    c19Fails(fn () => DB::table('conciliation_proposals')->insert(c19ProposalRow($id, ['quantity_kg' => '-1.000'])), 'conciliation_proposals_quantity_check');
    c19Fails(fn () => DB::table('conciliation_proposals')->insert(c19ProposalRow($id, ['reason' => '   '])), 'conciliation_proposals_reason_check');
    $responder = User::factory()->create();
    c19Fails(fn () => DB::table('conciliation_proposals')->insert(c19ProposalRow($id, [
        'status' => 'OTHER', 'responded_by_user_id' => $responder->id,
        'responded_by_organization_id' => Organization::factory()->create()->id, 'responded_at' => now(),
    ])), 'conciliation_proposals_status_check');
    c19Fails(fn () => DB::table('conciliation_proposals')->insert(c19ProposalRow($id, ['status' => 'ACCEPTED'])), 'conciliation_proposals_response_check');
    c19Fails(fn () => DB::table('conciliation_proposals')->insert(c19ProposalRow($id, ['responded_at' => now()])), 'conciliation_proposals_response_check');
});

test('spec 019 FR-007: a lo sumo una propuesta PENDING por conciliación y secuencia única', function () {
    $id = DB::table('conciliations')->insertGetId(c19ConciliationRow());
    DB::table('conciliation_proposals')->insert(c19ProposalRow($id));

    c19Fails(fn () => DB::table('conciliation_proposals')->insert(c19ProposalRow($id, ['sequence' => 2])), 'conciliation_proposals_one_pending_unique');
    c19Fails(fn () => DB::table('conciliation_proposals')->insert(c19ProposalRow($id, [
        'status' => 'REJECTED', 'responded_at' => now(), 'responded_by_user_id' => User::factory()->create()->id,
        'responded_by_organization_id' => Organization::factory()->create()->id,
    ])), 'conciliation_proposals_conciliation_id_sequence_unique');
});

test('spec 019 FR-010: una propuesta solo pasa de PENDING a ACCEPTED o REJECTED, y no se borra', function () {
    $id = DB::table('conciliations')->insertGetId(c19ConciliationRow());
    $proposalId = DB::table('conciliation_proposals')->insertGetId(c19ProposalRow($id));
    $responder = User::factory()->create();
    $response = [
        'responded_by_user_id' => $responder->id,
        'responded_by_organization_id' => Organization::factory()->create()->id,
        'responded_at' => now(),
        'updated_at' => now(),
    ];

    // Cambiar otra cosa que el estado y la respuesta: rechazado.
    c19Fails(fn () => DB::table('conciliation_proposals')->where('id', $proposalId)->update(['quantity_kg' => '1.000']), 'conciliation_proposals');
    c19Fails(fn () => DB::table('conciliation_proposals')->where('id', $proposalId)->update([...$response, 'status' => 'REJECTED', 'reason' => 'Otro motivo.']), 'conciliation_proposals');
    c19Fails(fn () => DB::table('conciliation_proposals')->where('id', $proposalId)->delete(), 'conciliation_proposals');

    DB::table('conciliation_proposals')->where('id', $proposalId)->update([...$response, 'status' => 'REJECTED']);

    // Ya respondida: no vuelve a cambiar.
    c19Fails(fn () => DB::table('conciliation_proposals')->where('id', $proposalId)->update(['status' => 'ACCEPTED']), 'conciliation_proposals');
    c19Fails(fn () => DB::table('conciliation_proposals')->where('id', $proposalId)->update(['updated_at' => now()->addMinute()]), 'conciliation_proposals');

    $acceptedId = DB::table('conciliation_proposals')->insertGetId(c19ProposalRow($id, ['sequence' => 2]));
    DB::table('conciliation_proposals')->where('id', $acceptedId)->update([...$response, 'status' => 'ACCEPTED']);

    expect(DB::table('conciliation_proposals')->where('id', $acceptedId)->value('status'))->toBe('ACCEPTED');
});

test('spec 019 R1: en SINGLE_PARTY la propuesta puede nacer ACCEPTED con la respuesta del mismo proponente', function () {
    $id = DB::table('conciliations')->insertGetId(c19ConciliationRow());
    $row = c19ProposalRow($id);

    DB::table('conciliation_proposals')->insert([
        ...$row,
        'status' => 'ACCEPTED',
        'responded_by_user_id' => $row['proposed_by_user_id'],
        'responded_by_organization_id' => $row['proposed_by_organization_id'],
        'responded_at' => now(),
    ]);

    expect(DB::table('conciliation_proposals')->where('conciliation_id', $id)->value('status'))->toBe('ACCEPTED');
});

test('spec 019 R6: document_sequences admite CONCILIATION', function () {
    $organization = Organization::factory()->create();

    $value = DB::transaction(fn () => DocumentSequence::next($organization->id, 'CONCILIATION', 2026));

    expect($value)->toBe(1);
});
