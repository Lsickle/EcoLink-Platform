<?php

use App\Models\File;
use App\Models\MeasurementUnit;
use App\Models\Permission;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\SecurityLog;
use App\Models\User;
use App\Models\UserRole;
use App\Models\WasteTreatmentBalanceClosure;
use App\Models\WasteTreatmentExecution;
use App\Models\WorkflowLog;
use App\Services\Treatments\TreatmentBalance;
use Database\Seeders\MeasurementUnitSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\Support\TreatmentScenario;

// Spec 025 (T009; contracts §2–§9; FR-003 a FR-010; US2; RN-TRT-016 a
// RN-TRT-039, RN-067, RN-199; SC-002, SC-004): crear, editar, evidencias,
// finalizar, anular y cerrar saldo.

beforeEach(function () {
    Storage::fake(config('filesystems.default'));
    $this->seed(MeasurementUnitSeeder::class);
    $this->t = TreatmentScenario::make($this);
    $this->c = $this->t->c;
    // Spec 028 (research R3): tratamientos sobre lotes recibidos (`lot_uuid`).
    $this->l = $this->t->lots;
    $this->today = Carbon::now('America/Bogota')->toDateString();
    $this->yesterday = Carbon::now('America/Bogota')->subDay()->toDateString();
    $this->kg = MeasurementUnit::query()->where('code', 'KG')->value('id');
});

function trt25Create($test, $actor, array $body)
{
    return $test->actingAs($actor)->postJson('/api/admin/treatment-executions', $body);
}

function trt25Body($test, string $key, array $lineKeys, array $overrides = []): array
{
    $treatment = $key === 'A' ? $test->c->treatmentA : $test->c->treatmentB;

    return [
        'branch_id' => $test->c->plant->id,
        'treatment_id' => $treatment->id,
        'lot_uuids' => array_map(fn ($lineKey) => $test->l[$lineKey]->uuid, $lineKeys),
        'started_on' => $test->yesterday,
        ...$overrides,
    ];
}

function trt25Put($test, $actor, string $uuid, array $body)
{
    return $test->actingAs($actor)->putJson("/api/admin/treatment-executions/{$uuid}", $body);
}

function trt25Version(string $uuid): int
{
    return WasteTreatmentExecution::query()->where('uuid', $uuid)->value('version');
}

function trt25FinalizeHttp($test, $actor, string $uuid, ?string $finishedOn = null)
{
    return $test->actingAs($actor)->postJson("/api/admin/treatment-executions/{$uuid}/finalize", [
        'expected_version' => trt25Version($uuid),
        'finished_on' => $finishedOn ?? $test->today,
    ]);
}

// --- Crear (FR-003, contracts §3) -------------------------------------------

test('spec 025 FR-003 US2-1: crea En proceso con la fecha de inicio, código TRT y el saldo comprometido', function () {
    $response = trt25Create($this, $this->c->gestorOperations, trt25Body($this, 'A', ['w1Partial', 'w1Remainder']))->assertCreated();

    $year = Carbon::now('America/Bogota')->year;
    expect($response->json('data.code'))->toBe(sprintf('TRT-%d-000001', $year))
        ->and($response->json('data.status'))->toBe(['code' => 'IN_PROGRESS', 'name' => 'En proceso'])
        ->and($response->json('data.started_on'))->toBe($this->yesterday)
        ->and($response->json('data.branch.id'))->toBe($this->c->plant->id)
        ->and($response->json('data.treatment.id'))->toBe($this->c->treatmentA->id)
        ->and($response->json('data.treatment.method'))->toBeString()
        ->and($response->json('data.responsible.name'))->not->toBeNull()
        ->and($response->json('data.version'))->toBe(1)
        ->and(collect($response->json('data.inputs'))->pluck('quantity_kg')->all())->toBe(['60.000', '40.000'])
        ->and(collect($response->json('data.inputs'))->pluck('received_at')->filter()->count())->toBe(2)
        ->and($response->json('data.measurement_units'))->not->toBeEmpty()
        ->and($response->json('data.measurement_units.0'))->toHaveKeys(['id', 'name', 'symbol'])
        ->and(collect($response->json('data.history'))->pluck('to_status')->all())->toBe(['PENDING', 'IN_PROGRESS'])
        ->and($response->json('data.history.0'))->toHaveKeys(['to_status', 'to_status_name', 'at', 'user', 'comment'])
        ->and(SecurityLog::query()->where('event_type', 'TREATMENT_EXECUTION_CREATED')->exists())->toBeTrue();

    $pending = collect($this->actingAs($this->c->gestorOperations)->getJson('/api/admin/treatment-executions/pending')->json('data'))->keyBy('lot_uuid');
    expect($pending[$this->l['w1Partial']->uuid]['in_progress_kg'])->toBe('60.000')
        ->and($pending[$this->l['w1Partial']->uuid]['balance_kg'])->toBe('60.000');
});

test('spec 025 R3: sin fecha de inicio queda Pendiente; al fijarla pasa a En proceso', function () {
    $uuid = trt25Create($this, $this->c->gestorOperations, trt25Body($this, 'B', ['w2'], ['started_on' => null]))
        ->assertCreated()->assertJsonPath('data.status.code', 'PENDING')->json('data.uuid');

    trt25Put($this, $this->c->gestorOperations, $uuid, ['expected_version' => 1, 'started_on' => $this->yesterday])
        ->assertOk()->assertJsonPath('data.status.code', 'IN_PROGRESS');
});

test('spec 025 RN-TRT-016 US2-1: residuos distintos solo se mezclan si la sede lo permite', function () {
    trt25Create($this, $this->c->gestorOperations, trt25Body($this, 'A', ['w1Partial', 'chain']))
        ->assertUnprocessable()->assertJsonPath('code', 'MIXING_NOT_ALLOWED');

    $this->c->branchTreatments['A']->forceFill(['allows_mixed_waste' => true])->save();

    trt25Create($this, $this->c->gestorOperations, trt25Body($this, 'A', ['w1Partial', 'chain']))->assertCreated();
});

test('spec 025 FR-003: mismo tratamiento y sede; línea ya sin saldo; habilitación vigente', function () {
    trt25Create($this, $this->c->gestorOperations, trt25Body($this, 'A', ['w1Partial', 'w2']))
        ->assertUnprocessable()->assertJsonPath('code', 'DIFFERENT_TREATMENT_OR_BRANCH');

    trt25Create($this, $this->c->gestorOperations, [...trt25Body($this, 'A', ['w1Partial']), 'lot_uuids' => [$this->l['gestor2']->uuid]])
        ->assertUnprocessable()->assertJsonPath('code', 'LINE_NOT_PENDING');

    $this->t->treat('B', [$this->l['w2']->id => '30.000'], $this->yesterday, $this->today);
    trt25Create($this, $this->c->gestorOperations, trt25Body($this, 'B', ['w2']))
        ->assertUnprocessable()->assertJsonPath('code', 'LINE_NOT_PENDING');

    $this->c->branchTreatments['A']->forceFill(['valid_until' => Carbon::now('America/Bogota')->subDay()->toDateString()])->save();
    trt25Create($this, $this->c->gestorOperations, trt25Body($this, 'A', ['w1Partial']))
        ->assertUnprocessable()->assertJsonPath('code', 'TREATMENT_NOT_ENABLED');

    $this->c->branchTreatments['A']->forceFill(['valid_until' => null, 'is_active' => false])->save();
    trt25Create($this, $this->c->gestorOperations, trt25Body($this, 'A', ['w1Partial']))
        ->assertUnprocessable()->assertJsonPath('code', 'TREATMENT_NOT_ENABLED');
});

test('spec 025 FR-009: la fecha de inicio no es futura ni anterior a la recepción', function () {
    trt25Create($this, $this->c->gestorOperations, trt25Body($this, 'A', ['w1Partial'], ['started_on' => Carbon::now('America/Bogota')->addDay()->toDateString()]))
        ->assertUnprocessable()->assertJsonPath('code', 'INVALID_DATES')->assertJsonValidationErrors('started_on');
    trt25Create($this, $this->c->gestorOperations, trt25Body($this, 'A', ['w1Partial'], ['started_on' => Carbon::now('America/Bogota')->subDays(10)->toDateString()]))
        ->assertUnprocessable()->assertJsonPath('code', 'INVALID_DATES')->assertJsonValidationErrors('started_on');
});

test('spec 025 FR-017: crear exige .manage y ser el gestor dueño', function () {
    trt25Create($this, $this->c->gestorLogistics, trt25Body($this, 'A', ['w1Partial']))->assertForbidden();
    trt25Create($this, $this->c->generatorAdmin, trt25Body($this, 'A', ['w1Partial']))->assertNotFound();
    trt25Create($this, $this->c->staff, trt25Body($this, 'A', ['w1Partial']))->assertNotFound();
    trt25Create($this, $this->c->gestor2Admin, [...trt25Body($this, 'A', ['w1Partial']), 'branch_id' => $this->c->plant2->id])
        ->assertUnprocessable()->assertJsonPath('code', 'LINE_NOT_PENDING');
});

// --- Editar (contracts §5) --------------------------------------------------

test('spec 025 FR-004 FR-006: edita método, observaciones, cantidades y subproductos con expected_version', function () {
    $uuid = trt25Create($this, $this->c->gestorOperations, trt25Body($this, 'A', ['w1Partial']))->json('data.uuid');

    $response = trt25Put($this, $this->c->gestorTechnician, $uuid, [
        'expected_version' => 1,
        'method_applied' => 'Incineración a 1.100 °C',
        'observations' => 'Lote 7.',
        'inputs' => [['lot_uuid' => $this->l['w1Partial']->uuid, 'quantity_kg' => '45.5']],
        'add_lot_uuids' => [$this->l['w1Remainder']->uuid],
        'outputs' => [
            ['kind' => 'SUBPRODUCT', 'description' => 'Cenizas', 'quantity' => '4.2', 'measurement_unit_id' => $this->kg, 'destination' => 'Celda de seguridad'],
            ['kind' => 'RESULTING_WASTE', 'description' => 'Escoria', 'quantity' => '1', 'measurement_unit_id' => $this->kg],
        ],
    ])->assertOk();

    expect($response->json('data.version'))->toBe(2)
        ->and($response->json('data.method_applied'))->toBe('Incineración a 1.100 °C')
        ->and($response->json('data.observations'))->toBe('Lote 7.')
        ->and(collect($response->json('data.inputs'))->pluck('quantity_kg', 'lot_uuid')->all())->toBe([
            $this->l['w1Partial']->uuid => '45.500', $this->l['w1Remainder']->uuid => '40.000',
        ])
        ->and($response->json('data.outputs.0'))->toMatchArray(['kind' => 'SUBPRODUCT', 'description' => 'Cenizas', 'quantity' => '4.200', 'measurement_unit_id' => $this->kg, 'destination' => 'Celda de seguridad'])
        ->and($response->json('data.outputs.1.destination'))->toBeNull();

    // Quitar una línea y reemplazar los subproductos.
    trt25Put($this, $this->c->gestorTechnician, $uuid, ['expected_version' => 2, 'remove_lot_uuids' => [$this->l['w1Remainder']->uuid], 'outputs' => []])
        ->assertOk()->assertJsonCount(1, 'data.inputs')->assertJsonCount(0, 'data.outputs');

    trt25Put($this, $this->c->gestorTechnician, $uuid, ['expected_version' => 3, 'remove_lot_uuids' => [$this->l['w1Partial']->uuid]])
        ->assertUnprocessable()->assertJsonPath('code', 'EMPTY_EXECUTION');
});

test('spec 025 R6: con otra versión, 409 EXECUTION_CHANGED', function () {
    $uuid = trt25Create($this, $this->c->gestorOperations, trt25Body($this, 'A', ['w1Partial']))->json('data.uuid');

    trt25Put($this, $this->c->gestorOperations, $uuid, ['expected_version' => 9, 'observations' => 'x'])
        ->assertConflict()->assertJsonPath('code', 'EXECUTION_CHANGED');
});

test('spec 025 FR-005 RN-067 US2-2: la cantidad no supera el saldo, tampoco con dos tratamientos sobre la misma línea', function () {
    $first = trt25Create($this, $this->c->gestorOperations, trt25Body($this, 'A', ['w1Partial']))->json('data.uuid');

    trt25Put($this, $this->c->gestorOperations, $first, ['expected_version' => 1, 'inputs' => [['lot_uuid' => $this->l['w1Partial']->uuid, 'quantity_kg' => '60.001']]])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'QUANTITY_EXCEEDS_BALANCE')
        ->assertJsonPath('lot_uuid', $this->l['w1Partial']->uuid)
        ->assertJsonPath('balance_kg', '60.000')
        ->assertJsonValidationErrors('inputs.0.quantity_kg');

    trt25Put($this, $this->c->gestorOperations, $first, ['expected_version' => 1, 'inputs' => [['lot_uuid' => $this->l['w1Partial']->uuid, 'quantity_kg' => '35']]])->assertOk();

    // El segundo tratamiento toma lo que queda (25) y no más.
    $second = trt25Create($this, $this->c->gestorOperations, trt25Body($this, 'A', ['w1Partial']))->assertCreated();
    expect($second->json('data.inputs.0.quantity_kg'))->toBe('25.000')
        ->and($second->json('data.inputs.0.balance_kg'))->toBe('25.000');

    trt25Put($this, $this->c->gestorOperations, $second->json('data.uuid'), ['expected_version' => 1, 'inputs' => [['lot_uuid' => $this->l['w1Partial']->uuid, 'quantity_kg' => '26']]])
        ->assertUnprocessable()->assertJsonPath('code', 'QUANTITY_EXCEEDS_BALANCE')->assertJsonPath('balance_kg', '25.000');

    // Sin saldo disponible ya no se crea un tercero.
    trt25Create($this, $this->c->gestorOperations, trt25Body($this, 'A', ['w1Partial']))->assertUnprocessable()->assertJsonPath('code', 'LINE_NOT_PENDING');
});

test('spec 025 contracts §5: validación del cuerpo con claves por campo', function () {
    $uuid = trt25Create($this, $this->c->gestorOperations, trt25Body($this, 'A', ['w1Partial']))->json('data.uuid');

    trt25Put($this, $this->c->gestorOperations, $uuid, [
        'expected_version' => 1,
        'inputs' => [['lot_uuid' => $this->l['w1Partial']->uuid, 'quantity_kg' => '-1']],
        'outputs' => [['kind' => 'OTRO', 'description' => '', 'quantity' => '0', 'measurement_unit_id' => 999999]],
        'method_applied' => str_repeat('a', 201),
    ])->assertUnprocessable()->assertJsonValidationErrors([
        'inputs.0.quantity_kg', 'outputs.0.kind', 'outputs.0.description', 'outputs.0.quantity', 'outputs.0.measurement_unit_id', 'method_applied',
    ]);
});

// --- Evidencias (FR-007, contracts §6) --------------------------------------

test('spec 025 FR-007: sube, descarga y borra evidencias en proceso (PDF/JPG/PNG <= 10 MB)', function () {
    $uuid = trt25Create($this, $this->c->gestorOperations, trt25Body($this, 'A', ['w1Partial']))->json('data.uuid');

    $upload = $this->actingAs($this->c->gestorOperations)->post("/api/admin/treatment-executions/{$uuid}/evidences", [
        'file' => UploadedFile::fake()->create('acta.pdf', 50, 'application/pdf'),
    ], ['Accept' => 'application/json'])->assertCreated();

    $evidence = $upload->json('data.evidences.0');
    expect($evidence['name'])->toBe('acta.pdf')->and($evidence)->toHaveKeys(['uuid', 'name', 'size', 'uploaded_at']);

    $file = File::query()->where('uuid', $evidence['uuid'])->firstOrFail();
    expect($file->entity_type)->toBe('TREATMENT_EXECUTION')->and($file->file_category)->toBe('TREATMENT_EVIDENCE');

    $this->actingAs($this->c->gestorTechnician)->get("/api/admin/treatment-executions/{$uuid}/evidences/{$evidence['uuid']}")
        ->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
    $this->actingAs($this->c->gestor2Admin)->getJson("/api/admin/treatment-executions/{$uuid}/evidences/{$evidence['uuid']}")->assertNotFound();
    $this->actingAs($this->c->gestor2Admin)->getJson("/api/admin/files/{$file->id}/download")->assertNotFound();

    $this->actingAs($this->c->gestorOperations)->post("/api/admin/treatment-executions/{$uuid}/evidences", [
        'file' => UploadedFile::fake()->create('script.exe', 10, 'application/octet-stream'),
    ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('file');
    $this->actingAs($this->c->gestorOperations)->post("/api/admin/treatment-executions/{$uuid}/evidences", [
        'file' => UploadedFile::fake()->create('grande.pdf', 10241, 'application/pdf'),
    ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('file');

    $this->actingAs($this->c->gestorOperations)->deleteJson("/api/admin/treatment-executions/{$uuid}/evidences/{$evidence['uuid']}")
        ->assertOk()->assertJsonCount(0, 'data.evidences');

    expect($file->fresh()?->trashed() ?? true)->toBeTrue();
});

test('spec 025 FR-007 RN-TRT-024 US2-3: si el tratamiento exige evidencia, no se finaliza sin ninguna', function () {
    $this->c->treatmentA->forceFill(['requires_evidence' => true])->save();
    $uuid = trt25Create($this, $this->c->gestorOperations, trt25Body($this, 'A', ['w1Partial']))
        ->assertJsonPath('data.requires_evidence', true)->json('data.uuid');

    trt25FinalizeHttp($this, $this->c->gestorOperations, $uuid)->assertUnprocessable()->assertJsonPath('code', 'EVIDENCE_REQUIRED');

    $this->actingAs($this->c->gestorOperations)->post("/api/admin/treatment-executions/{$uuid}/evidences", [
        'file' => UploadedFile::fake()->create('foto.png', 30, 'image/png'),
    ], ['Accept' => 'application/json'])->assertCreated();

    trt25FinalizeHttp($this, $this->c->gestorOperations, $uuid)->assertOk()->assertJsonPath('data.status.code', 'FINALIZED');
});

// --- Finalizar (FR-008, FR-009, contracts §7) -------------------------------

test('spec 025 FR-008 FR-009 US2-4: finaliza con la fecha de fin, descuenta el saldo y queda inmutable', function () {
    $uuid = trt25Create($this, $this->c->gestorOperations, trt25Body($this, 'A', ['w1Partial', 'w1Remainder']))->json('data.uuid');
    trt25Put($this, $this->c->gestorOperations, $uuid, ['expected_version' => 1, 'inputs' => [['lot_uuid' => $this->l['w1Partial']->uuid, 'quantity_kg' => '40']]])->assertOk();

    $response = trt25FinalizeHttp($this, $this->c->gestorTechnician, $uuid)->assertOk();

    expect($response->json('data.status'))->toBe(['code' => 'FINALIZED', 'name' => 'Finalizado'])
        ->and($response->json('data.finished_on'))->toBe($this->today)
        ->and($response->json('data.method_applied'))->not->toBeEmpty()
        ->and($response->json('data.permissions.manage'))->toBeFalse()
        ->and(collect($response->json('data.history'))->pluck('to_status')->last())->toBe('FINALIZED')
        ->and(WorkflowLog::query()->where('process_type', 'TREATMENT_EXECUTION')->where('new_status', 'FINALIZED')->exists())->toBeTrue()
        ->and(SecurityLog::query()->where('event_type', 'TREATMENT_EXECUTION_FINALIZED')->exists())->toBeTrue();

    $pending = collect($this->actingAs($this->c->gestorOperations)->getJson('/api/admin/treatment-executions/pending')->json('data'))->keyBy('lot_uuid');
    expect($pending[$this->l['w1Partial']->uuid]['balance_kg'])->toBe('20.000')
        ->and($pending->has($this->l['w1Remainder']->uuid))->toBeFalse();

    // SC-004: inmutable.
    trt25Put($this, $this->c->gestorOperations, $uuid, ['expected_version' => trt25Version($uuid), 'observations' => 'x'])
        ->assertUnprocessable()->assertJsonPath('code', 'NOT_EDITABLE');
    trt25FinalizeHttp($this, $this->c->gestorOperations, $uuid)->assertUnprocessable()->assertJsonPath('code', 'NOT_EDITABLE');
    $this->actingAs($this->c->gestorOperations)->postJson("/api/admin/treatment-executions/{$uuid}/cancel", ['expected_version' => trt25Version($uuid), 'reason' => 'x'])
        ->assertUnprocessable()->assertJsonPath('code', 'NOT_EDITABLE');
});

test('spec 025 FR-009: fecha de fin no anterior al inicio ni futura; cantidades > 0; inicio exigido', function () {
    $uuid = trt25Create($this, $this->c->gestorOperations, trt25Body($this, 'A', ['w1Partial']))->json('data.uuid');

    trt25FinalizeHttp($this, $this->c->gestorOperations, $uuid, Carbon::now('America/Bogota')->subDays(2)->toDateString())
        ->assertUnprocessable()->assertJsonPath('code', 'INVALID_DATES')->assertJsonValidationErrors('finished_on');
    trt25FinalizeHttp($this, $this->c->gestorOperations, $uuid, Carbon::now('America/Bogota')->addDay()->toDateString())
        ->assertUnprocessable()->assertJsonPath('code', 'INVALID_DATES')->assertJsonValidationErrors('finished_on');

    trt25Put($this, $this->c->gestorOperations, $uuid, ['expected_version' => 1, 'inputs' => [['lot_uuid' => $this->l['w1Partial']->uuid, 'quantity_kg' => '0']]])->assertOk();
    trt25FinalizeHttp($this, $this->c->gestorOperations, $uuid)->assertUnprocessable()->assertJsonPath('code', 'ZERO_QUANTITY');

    $pendingUuid = trt25Create($this, $this->c->gestorOperations, trt25Body($this, 'B', ['w2'], ['started_on' => null]))->json('data.uuid');
    trt25FinalizeHttp($this, $this->c->gestorOperations, $pendingUuid)->assertUnprocessable()->assertJsonPath('code', 'INVALID_DATES')->assertJsonValidationErrors('started_on');
});

test('spec 025 FR-009: la fecha de fin no es anterior a la recepción de sus residuos', function () {
    $uuid = trt25Create($this, $this->c->gestorOperations, trt25Body($this, 'A', ['w1Partial', 'w1Remainder'], [
        'started_on' => Carbon::now('America/Bogota')->subDays(3)->toDateString(),
    ]))->assertCreated()->json('data.uuid');

    // w1Remainder se recibió hace 2 días: terminar hace 3 no vale.
    trt25FinalizeHttp($this, $this->c->gestorOperations, $uuid, Carbon::now('America/Bogota')->subDays(3)->toDateString())
        ->assertUnprocessable()->assertJsonPath('code', 'INVALID_DATES')->assertJsonValidationErrors('finished_on');
});

test('spec 025 R3: sin un rol de la transición (permiso por rol propio) el motor responde 403', function () {
    $custom = User::factory()->create(['tenant_organization_id' => $this->c->gestor->id]);
    $role = Role::factory()->create(['tenant_organization_id' => $this->c->gestor->id]);
    foreach (['treatments.executions.read', 'treatments.executions.manage'] as $code) {
        RolePermission::query()->create(['role_id' => $role->id, 'permission_id' => Permission::query()->where('code', $code)->value('id'), 'is_active' => true]);
    }
    UserRole::query()->create(['user_id' => $custom->id, 'role_id' => $role->id, 'is_active' => true]);

    trt25Create($this, $custom, trt25Body($this, 'A', ['w1Partial']))->assertForbidden();
    expect(WasteTreatmentExecution::query()->count())->toBe(0);
});

// --- Anular (FR-008, RN-199, contracts §8) ----------------------------------

test('spec 025 FR-008 RN-199 US2-5: anula con motivo, libera lo comprometido y no descuenta', function () {
    $uuid = trt25Create($this, $this->c->gestorOperations, trt25Body($this, 'B', ['w2']))->json('data.uuid');

    $this->actingAs($this->c->gestorOperations)->postJson("/api/admin/treatment-executions/{$uuid}/cancel", ['expected_version' => 1, 'reason' => ' '])
        ->assertUnprocessable()->assertJsonValidationErrors('reason');

    $response = $this->actingAs($this->c->gestorAdmin)->postJson("/api/admin/treatment-executions/{$uuid}/cancel", ['expected_version' => 1, 'reason' => 'Registro duplicado.'])
        ->assertOk();

    expect($response->json('data.status.code'))->toBe('CANCELLED')
        ->and($response->json('data.cancellation_reason'))->toBe('Registro duplicado.')
        ->and(collect($response->json('data.history'))->last()['comment'])->toBe('Registro duplicado.');

    $pending = collect($this->actingAs($this->c->gestorOperations)->getJson('/api/admin/treatment-executions/pending')->json('data'))->keyBy('lot_uuid');
    expect($pending[$this->l['w2']->uuid]['in_progress_kg'])->toBe('0.000')
        ->and($pending[$this->l['w2']->uuid]['balance_kg'])->toBe('30.000');
});

// --- Cierre de saldo (FR-010, contracts §9) ---------------------------------

test('spec 025 FR-010 US2-6: cierra el saldo restante con justificación; queda tratado y auditado', function () {
    $this->t->treat('A', [$this->l['w1Partial']->id => '45.000'], $this->yesterday, $this->today);

    $response = $this->actingAs($this->c->gestorTechnician)
        ->postJson('/api/admin/treatment-executions/balance-closures', ['lot_uuid' => $this->l['w1Partial']->uuid, 'justification' => 'Merma por humedad.'])
        ->assertOk();

    expect($response->json('data.closed_kg'))->toBe('15.000')
        ->and($response->json('data.balance_kg'))->toBe('0.000');

    $closure = WasteTreatmentBalanceClosure::query()->where('received_lot_id', $this->l['w1Partial']->id)->sole();
    expect($closure->quantity_kg)->toBe('15.000')
        ->and($closure->justification)->toBe('Merma por humedad.')
        ->and($closure->closed_by)->toBe($this->c->gestorTechnician->id)
        ->and(SecurityLog::query()->where('event_type', 'TREATMENT_BALANCE_CLOSED')->exists())->toBeTrue();

    $this->actingAs($this->c->gestorTechnician)
        ->postJson('/api/admin/treatment-executions/balance-closures', ['lot_uuid' => $this->l['w1Partial']->uuid, 'justification' => 'Otra vez.'])
        ->assertUnprocessable()->assertJsonPath('code', 'NO_BALANCE');
});

test('spec 025 FR-010: no se cierra con cantidad comprometida en proceso; exige justificación, permiso y ser el dueño', function () {
    trt25Create($this, $this->c->gestorOperations, trt25Body($this, 'B', ['w2']))->assertCreated();
    $closeLot = $this->l['w2']->uuid;

    $this->actingAs($this->c->gestorAdmin)->postJson('/api/admin/treatment-executions/balance-closures', ['lot_uuid' => $closeLot, 'justification' => 'Merma.'])->assertUnprocessable()->assertJsonPath('code', 'LINE_IN_PROGRESS');
    $this->actingAs($this->c->gestorAdmin)->postJson('/api/admin/treatment-executions/balance-closures', ['lot_uuid' => $this->l['w1Partial']->uuid, 'justification' => ''])
        ->assertUnprocessable()->assertJsonValidationErrors('justification');
    $this->actingAs($this->c->gestorLogistics)->postJson('/api/admin/treatment-executions/balance-closures', ['lot_uuid' => $closeLot, 'justification' => 'Merma.'])->assertForbidden();
    $this->actingAs($this->c->gestor2Admin)->postJson('/api/admin/treatment-executions/balance-closures', ['lot_uuid' => $closeLot, 'justification' => 'Merma.'])->assertNotFound();
    $this->actingAs($this->c->gestorAdmin)->postJson('/api/admin/treatment-executions/balance-closures', ['lot_uuid' => fake()->uuid(), 'justification' => 'Merma.'])->assertNotFound();
});

// --- Acceso y concurrencia --------------------------------------------------

test('spec 025 FR-017: el detalle y sus acciones responden 404 idéntico fuera del gestor dueño', function () {
    $uuid = trt25Create($this, $this->c->gestorOperations, trt25Body($this, 'A', ['w1Partial']))->json('data.uuid');
    $missing = $this->actingAs($this->c->gestor2Admin)->getJson('/api/admin/treatment-executions/'.fake()->uuid())->assertNotFound()->json('message');

    // Decisión 1 (2026-11-27): el staff ya no está aquí; ve en solo lectura (TreatmentDecisionsTest).
    foreach (['gestor2Admin', 'generatorAdmin', 'subgestorAdmin'] as $actor) {
        $user = $this->c->{$actor};
        expect($this->actingAs($user)->getJson("/api/admin/treatment-executions/{$uuid}")->assertNotFound()->json('message'))->toBe($missing);
        $this->actingAs($user)->putJson("/api/admin/treatment-executions/{$uuid}", ['expected_version' => 1])->assertNotFound();
        $this->actingAs($user)->postJson("/api/admin/treatment-executions/{$uuid}/finalize", ['expected_version' => 1, 'finished_on' => $this->today])->assertNotFound();
    }

    $this->actingAs($this->c->gestorAdmin)->getJson('/api/admin/treatment-executions/no-es-uuid')->assertNotFound();
    $this->actingAs($this->c->gestorLogistics)->getJson("/api/admin/treatment-executions/{$uuid}")->assertForbidden();
});

test('spec 025 SC-002: dos tratamientos sobre la misma línea finalizan sin superar lo distribuido', function () {
    $first = trt25Create($this, $this->c->gestorOperations, trt25Body($this, 'B', ['w2']))->json('data.uuid');
    trt25Put($this, $this->c->gestorOperations, $first, ['expected_version' => 1, 'inputs' => [['lot_uuid' => $this->l['w2']->uuid, 'quantity_kg' => '20']]])->assertOk();
    $second = trt25Create($this, $this->c->gestorOperations, trt25Body($this, 'B', ['w2']))->assertJsonPath('data.inputs.0.quantity_kg', '10.000')->json('data.uuid');

    trt25FinalizeHttp($this, $this->c->gestorOperations, $second)->assertOk();
    trt25FinalizeHttp($this, $this->c->gestorOperations, $first)->assertOk();

    expect(TreatmentBalance::forLots([$this->l['w2']->id])[$this->l['w2']->id]['balance_kg'])->toBe('0.000');
});
