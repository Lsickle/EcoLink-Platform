<?php

use App\Models\Branch;
use App\Models\File;
use App\Models\User;
use App\Models\WasteTreatmentExecution;
use App\Models\WasteTreatmentExecutionInput;
use App\Services\StoredFileWriter;
use App\Services\Treatments\ServiceRequestTreatmentStatus;
use App\Services\Treatments\TreatmentExecutionService;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\TreatmentScenario;

// Spec 025, revisión de seguridad (2026-11-27): M1 (tope de evidencias y
// cuota diaria), M2 (vigencia de la habilitación en el periodo, Clarification
// 14), M3 (triggers de coherencia), B1 (bloquear solo lo propio), B2 (sede
// activa), B3 (el gestor destino solo ve el estado de sus ítems,
// Clarification 15), B5 (nombre original saneado).

beforeEach(function () {
    Storage::fake(config('filesystems.default'));
    $this->t = TreatmentScenario::make($this);
    $this->c = $this->t->c;
    $this->l = $this->t->lines;
    $this->day = fn (int $days) => Carbon::now('America/Bogota')->subDays($days)->toDateString();
});

function trt25SrCreate($test, array $lineKeys, string $key = 'A', array $overrides = []): string
{
    return $test->actingAs($test->c->gestorOperations)->postJson('/api/admin/treatment-executions', [
        'branch_id' => $test->c->plant->id,
        'treatment_id' => ($key === 'A' ? $test->c->treatmentA : $test->c->treatmentB)->id,
        'line_ids' => array_map(fn ($lineKey) => $test->l[$lineKey]->id, $lineKeys),
        'started_on' => ($test->day)(1),
        ...$overrides,
    ])->assertCreated()->json('data.uuid');
}

function trt25SrUpload($test, string $uuid, string $name = 'acta.pdf', int $kb = 20)
{
    return $test->actingAs($test->c->gestorOperations)->post("/api/admin/treatment-executions/{$uuid}/evidences", [
        'file' => UploadedFile::fake()->create($name, $kb, 'application/pdf'),
    ], ['Accept' => 'application/json']);
}

// --- M2 (Clarification 14) --------------------------------------------------

test('spec 025 M2 Clarification 14: el periodo del tratamiento debe caer en la vigencia de la habilitación', function () {
    $uuid = trt25SrCreate($this, ['w2'], 'B');
    $this->c->branchTreatments['B']->forceFill(['valid_from' => ($this->day)(0)])->save();

    $response = $this->actingAs($this->c->gestorOperations)->postJson("/api/admin/treatment-executions/{$uuid}/finalize", [
        'expected_version' => 1, 'finished_on' => ($this->day)(0),
    ])->assertUnprocessable()->assertJsonPath('code', 'TREATMENT_NOT_VALID_ON_DATES');

    expect($response->json('message'))->toContain(Carbon::now('America/Bogota')->format('d/m/Y'));

    $this->c->branchTreatments['B']->forceFill(['valid_from' => null, 'valid_until' => ($this->day)(1)])->save();
    $this->actingAs($this->c->gestorOperations)->postJson("/api/admin/treatment-executions/{$uuid}/finalize", ['expected_version' => 1, 'finished_on' => ($this->day)(0)])
        ->assertUnprocessable()->assertJsonPath('code', 'TREATMENT_NOT_VALID_ON_DATES');

    $this->c->branchTreatments['B']->forceFill(['valid_until' => null])->save();
    $this->actingAs($this->c->gestorOperations)->postJson("/api/admin/treatment-executions/{$uuid}/finalize", ['expected_version' => 1, 'finished_on' => ($this->day)(0)])->assertOk();
});

test('spec 025 M2: la habilitación inactiva, borrada o con la sede inactiva no deja finalizar', function (string $case) {
    $uuid = trt25SrCreate($this, ['w2'], 'B');
    $branchTreatment = $this->c->branchTreatments['B'];

    match ($case) {
        'inactiva' => $branchTreatment->forceFill(['is_active' => false])->save(),
        'borrada' => $branchTreatment->delete(),
        'sede inactiva' => $this->c->plant->forceFill(['is_active' => false])->save(),
    };

    $this->actingAs($this->c->gestorOperations)->postJson("/api/admin/treatment-executions/{$uuid}/finalize", ['expected_version' => 1, 'finished_on' => ($this->day)(0)])
        ->assertUnprocessable()->assertJsonPath('code', 'TREATMENT_NOT_VALID_ON_DATES');
})->with(['inactiva', 'borrada', 'sede inactiva']);

// --- B3 (Clarification 15) --------------------------------------------------

test('spec 025 B3 Clarification 15: el gestor destino solo ve treatment_status de sus ítems; generador y staff ven todos', function () {
    $this->t->treat('gestor2A', [$this->l['gestor2']->id => '15.000'], ($this->day)(1), ($this->day)(0));
    $request = $this->c->twoGestors['request'];
    [$mine, $other] = $this->c->twoGestors['items'];

    $asGestor = collect($this->actingAs($this->c->gestorAdmin)->getJson("/api/admin/service-requests/{$request->id}")->assertOk()->json('service_request.items'))->keyBy('id');
    expect($asGestor[$mine->id]['treatment_status'])->toBe('PENDING')
        ->and($asGestor[$other->id]['treatment_status'])->toBeNull()
        ->and($asGestor[$other->id]['treated_until'])->toBeNull();

    foreach (['generatorAdmin', 'staff'] as $actor) {
        $items = collect($this->actingAs($this->c->{$actor})->getJson("/api/admin/service-requests/{$request->id}")->assertOk()->json('service_request.items'))->keyBy('id');
        expect($items[$other->id]['treatment_status'])->toBe('TREATED');
    }
});

// --- M1 ---------------------------------------------------------------------

test('spec 025 M1: el tope de 20 evidencias cuenta también las quitadas', function () {
    $uuid = trt25SrCreate($this, ['w2'], 'B');

    for ($i = 0; $i < 20; $i++) {
        $evidence = trt25SrUpload($this, $uuid, "e{$i}.pdf", 1)->assertCreated()->json('data.evidences.0.uuid');
        $this->actingAs($this->c->gestorOperations)->deleteJson("/api/admin/treatment-executions/{$uuid}/evidences/{$evidence}")->assertOk();
    }

    trt25SrUpload($this, $uuid, 'e21.pdf', 1)->assertUnprocessable()->assertJsonPath('code', 'EVIDENCE_LIMIT');
});

test('spec 025 M1: tope total de 100 MB por tratamiento', function () {
    $uuid = trt25SrCreate($this, ['w2'], 'B');
    $execution = WasteTreatmentExecution::query()->where('uuid', $uuid)->firstOrFail();
    File::factory()->create(['entity_type' => 'TREATMENT_EXECUTION', 'entity_id' => $execution->id, 'file_category' => 'TREATMENT_EVIDENCE', 'file_size_bytes' => 100 * 1024 * 1024 - 1000])->delete();

    trt25SrUpload($this, $uuid, 'acta.pdf', 20)->assertUnprocessable()->assertJsonPath('code', 'EVIDENCE_LIMIT');
});

test('spec 025 M1: cuota diaria de 500 evidencias por organización', function () {
    $uuid = trt25SrCreate($this, ['w2'], 'B');
    $rows = [];
    for ($i = 0; $i < TreatmentExecutionService::DAILY_EVIDENCE_QUOTA; $i++) {
        $rows[] = [
            'uuid' => (string) Str::uuid(), 'tenant_organization_id' => $this->c->gestor->id, 'entity_type' => 'TREATMENT_EXECUTION', 'entity_id' => 999999,
            'file_category' => 'TREATMENT_EVIDENCE', 'original_filename' => 'x.pdf', 'stored_filename' => Str::uuid().'.pdf', 'file_extension' => 'pdf',
            'mime_type' => 'application/pdf', 'file_size_bytes' => 1, 'storage_provider' => 'local', 'storage_path' => 'x/'.Str::uuid(), 'uploaded_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ];
    }
    DB::table('files')->insert($rows);

    trt25SrUpload($this, $uuid)->assertUnprocessable()->assertJsonPath('code', 'EVIDENCE_DAILY_QUOTA');
});

// --- M3 ---------------------------------------------------------------------

test('spec 025 M3: la base exige coherencia de organización, sede y habilitación, y no deja cambiarlas', function () {
    $foreignBranch = Branch::factory()->create();
    $base = [
        'uuid' => (string) Str::uuid(), 'code' => 'TRT-2026-999999', 'organization_id' => $this->c->gestor->id,
        'branch_id' => $this->c->plant->id, 'treatment_id' => $this->c->treatmentA->id, 'branch_treatment_id' => $this->c->branchTreatments['A']->id,
        'treatment_execution_status_id' => DB::table('treatment_execution_statuses')->where('code', 'IN_PROGRESS')->value('id'),
        'responsible_user_id' => $this->c->gestorOperations->id, 'created_by' => $this->c->gestorOperations->id, 'version' => 1,
        'created_at' => now(), 'updated_at' => now(),
    ];
    $fails = fn (array $row, string $message) => expect(fn () => DB::transaction(fn () => DB::table('waste_treatment_executions')->insert($row)))->toThrow(QueryException::class, $message);

    $fails([...$base, 'branch_id' => $foreignBranch->id], 'la sede no es de la organización');
    $fails([...$base, 'treatment_id' => $this->c->treatmentB->id], 'la habilitación no coincide');
    $fails([...$base, 'branch_treatment_id' => $this->c->branchTreatments['gestor2A']->id], 'la habilitación no coincide');

    $id = DB::table('waste_treatment_executions')->insertGetId($base);
    expect(fn () => DB::transaction(fn () => DB::table('waste_treatment_executions')->where('id', $id)->update(['branch_treatment_id' => $this->c->branchTreatments['B']->id, 'treatment_id' => $this->c->treatmentB->id])))
        ->toThrow(QueryException::class, 'no cambian');
});

test('spec 025 M3: una entrada exige que la línea sea del mismo gestor y de una recepción PLATFORM', function () {
    $gestor2Execution = WasteTreatmentExecution::factory()->forBranchTreatment($this->c->branchTreatments['gestor2A'], $this->c->gestor2Admin)->create();
    expect(fn () => DB::transaction(fn () => WasteTreatmentExecutionInput::factory()->create([
        'waste_treatment_execution_id' => $gestor2Execution->id, 'weight_distribution_line_id' => $this->l['w1Partial']->id, 'quantity_kg' => '1',
    ])))->toThrow(QueryException::class, 'del mismo gestor');

    $external = $this->c->externalCase();
    $externalExecution = WasteTreatmentExecution::factory()->forBranchTreatment($this->c->branchTreatments['externalA'])->create();
    expect(fn () => DB::transaction(fn () => WasteTreatmentExecutionInput::factory()->create([
        'waste_treatment_execution_id' => $externalExecution->id, 'weight_distribution_line_id' => $external['distribution']->lines()->value('id'), 'quantity_kg' => '1',
    ])))->toThrow(QueryException::class, 'PLATFORM');
});

test('spec 025 M3: el cierre exige la línea del gestor que cierra y un tratamiento finalizado suyo', function () {
    $this->t->treat('A', [$this->l['w1Partial']->id => '10.000'], ($this->day)(1), ($this->day)(0));

    expect(fn () => DB::transaction(fn () => DB::table('waste_treatment_balance_closures')->insert([
        'uuid' => (string) Str::uuid(), 'weight_distribution_line_id' => $this->l['w1Partial']->id, 'organization_id' => $this->c->gestor2->id,
        'quantity_kg' => '1.000', 'justification' => 'x', 'closed_by' => $this->c->gestor2Admin->id, 'created_at' => now(),
    ])))->toThrow(QueryException::class, 'del mismo gestor');
});

// --- B1 / B2 ----------------------------------------------------------------

test('spec 025 B1: líneas ajenas no se bloquean (FOR UPDATE) y responden LINE_NOT_PENDING', function () {
    $locks = [];
    DB::listen(function ($query) use (&$locks) {
        if (str_contains($query->sql, 'for update') && str_contains($query->sql, 'weight_distribution_lines')) {
            $locks[] = $query->bindings;
        }
    });

    $this->actingAs($this->c->gestorOperations)->postJson('/api/admin/treatment-executions', [
        'branch_id' => $this->c->plant->id, 'treatment_id' => $this->c->treatmentA->id, 'line_ids' => [$this->l['gestor2']->id],
    ])->assertUnprocessable()->assertJsonPath('code', 'LINE_NOT_PENDING');

    expect(collect($locks)->flatten()->contains($this->l['gestor2']->id))->toBeFalse();
});

test('spec 025 B2: no se registra en una sede inactiva o borrada aunque la habilitación siga activa', function (string $case) {
    $case === 'inactiva' ? $this->c->plant->forceFill(['is_active' => false])->save() : $this->c->plant->delete();

    $this->actingAs($this->c->gestorOperations)->postJson('/api/admin/treatment-executions', [
        'branch_id' => $this->c->plant->id, 'treatment_id' => $this->c->treatmentA->id, 'line_ids' => [$this->l['w1Partial']->id],
    ])->assertUnprocessable()->assertJsonPath('code', 'TREATMENT_NOT_ENABLED');
})->with(['inactiva', 'borrada']);

// --- B5 ---------------------------------------------------------------------

test('spec 025 B5: StoredFileWriter guarda el nombre original sin caracteres de control y con 255 como máximo', function () {
    $user = User::factory()->create();
    $file = StoredFileWriter::store(UploadedFile::fake()->create("ac\x07ta\u{202E}\n".str_repeat('n', 300).'.pdf', 5, 'application/pdf'), 'WASTE', 1, 'SDS', null, $user);

    expect(mb_strlen($file->original_filename))->toBeLessThanOrEqual(255)
        ->and($file->original_filename)->toStartWith('acta')
        ->and(preg_match('/[\p{Cc}\p{Cf}]/u', $file->original_filename))->toBe(0);
});

// La matriz hoy no abre el detalle de la solicitud (ServiceRequestPolicy: 403;
// RN-188 solo está implementada en certificados). La regla de alcance queda
// lista para cuando la abra, y se prueba directo sobre el servicio.
test('spec 025 B3 Clarification 15: la matriz del generador ve treatment_status de todos los ítems (como en la spec 021, RN-188)', function () {
    $request = $this->c->twoGestors['request'];

    expect(ServiceRequestTreatmentStatus::gestorScopeFor($this->c->parentAdmin, $request))->toBeNull()
        ->and(ServiceRequestTreatmentStatus::gestorScopeFor($this->c->generatorAdmin, $request))->toBeNull()
        ->and(ServiceRequestTreatmentStatus::gestorScopeFor($this->c->staff, $request))->toBeNull()
        ->and(ServiceRequestTreatmentStatus::gestorScopeFor($this->c->gestorAdmin, $request))->toBe($this->c->gestor->id)
        ->and(ServiceRequestTreatmentStatus::gestorScopeFor($this->c->strangerAdmin, $request))->toBe($this->c->stranger->id);

    // El acceso real al detalle sigue siendo el de la solicitud.
    $this->actingAs($this->c->parentAdmin)->getJson("/api/admin/service-requests/{$request->id}")->assertForbidden();
});
