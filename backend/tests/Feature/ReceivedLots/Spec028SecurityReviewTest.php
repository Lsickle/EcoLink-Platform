<?php

use App\Http\Resources\ReceptionGroupHandlingResource;
use App\Models\ReceptionGroupHandling;
use App\Models\SecurityLog;
use App\Services\Certificates\CertificateInboxQuery;
use App\Services\Quantities\WasteQuantityLedger;
use App\Services\Treatments\TreatmentExecutionService;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\GroupedLotScenario as G;
use Tests\Support\TreatmentScenario;

// Spec 028, revisión de seguridad (2026-11-28): M2 / Clarification 22 (tope
// del cierre de saldo de un agrupado), M1 (rollback), B1 a B7 y los ajustes
// para la web.

function s28Fail(callable $statement, string $message): void
{
    expect(fn () => DB::transaction($statement))->toThrow(QueryException::class, $message);
}

function s28CloseGrouped($test, $actor, array $body, array $files = [])
{
    return $test->actingAs($actor)->post('/api/admin/treatment-executions/balance-closures', [
        'lot_uuid' => $test->g->lot->uuid, 'justification' => 'Merma por humedad.', ...$body, ...($files === [] ? [] : ['evidences' => $files]),
    ], ['Accept' => 'application/json']);
}

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    Storage::fake(config('filesystems.default'));
});

describe('M2 Clarification 22: cierre de saldo de un agrupado', function () {
    beforeEach(function () {
        $this->g = G::make($this); // tope 1.500 → libre hasta 75 kg (5 %)
        $this->g->treat('1400.000', G::daysAgo(3), G::daysAgo(2));
    });

    test('spec 028 Clarification 22: Operaciones cierra hasta el 5 % del tope sumando sus cierres; más, solo el Administrador', function () {
        expect(TreatmentExecutionService::GROUPED_CLOSURE_FREE_PERCENT)->toBe('5');

        s28CloseGrouped($this, $this->g->c->gestorOperations, ['quantity_kg' => '50'])->assertOk();
        s28CloseGrouped($this, $this->g->c->gestorTechnician, ['quantity_kg' => '25'])->assertOk();
        s28CloseGrouped($this, $this->g->c->gestorOperations, ['quantity_kg' => '0.001'])
            ->assertUnprocessable()->assertJsonPath('code', 'CLOSURE_REQUIRES_ADMIN');
    });

    test('spec 028 Clarification 22: por encima del 5 %, el Administrador cierra con evidencia obligatoria; queda auditado', function () {
        s28CloseGrouped($this, $this->g->c->gestorAdmin, ['quantity_kg' => '100'])
            ->assertUnprocessable()->assertJsonPath('code', 'EVIDENCE_REQUIRED');
        s28CloseGrouped($this, $this->g->c->gestorAdmin, ['quantity_kg' => '100'], [UploadedFile::fake()->create('script.exe', 5, 'application/octet-stream')])
            ->assertUnprocessable()->assertJsonValidationErrors('evidences.0');

        $response = s28CloseGrouped($this, $this->g->c->gestorAdmin, ['quantity_kg' => '100'], [
            UploadedFile::fake()->create('acta-merma.pdf', 40, 'application/pdf'),
            UploadedFile::fake()->create('foto.png', 30, 'image/png'),
        ])->assertOk()->assertJsonPath('data.closed_kg', '100.000');

        $closureId = (int) DB::table('waste_treatment_balance_closures')->where('received_lot_id', $this->g->lot->id)->value('id');
        $log = SecurityLog::query()->where('event_type', 'TREATMENT_BALANCE_CLOSED')->latest('id')->firstOrFail();

        expect(DB::table('waste_treatment_balance_closure_files')->where('waste_treatment_balance_closure_id', $closureId)->count())->toBe(2)
            ->and(DB::table('files')->where('entity_type', 'TREATMENT_BALANCE_CLOSURE')->where('entity_id', $closureId)->where('file_category', 'CLOSURE_EVIDENCE')->count())->toBe(2)
            ->and($log->metadata['exceeds_free_limit'])->toBeTrue()
            ->and($log->metadata['evidence_file_ids'])->toHaveCount(2)
            ->and($response->json('data.lot_uuid'))->toBe($this->g->lot->uuid);
    });

    test('spec 028 Clarification 22: en la base, un cierre del agrupado sobre el 5 % sin evidencia no se confirma', function () {
        $row = [
            'uuid' => (string) Str::uuid(), 'received_lot_id' => $this->g->lot->id, 'organization_id' => $this->g->c->gestor->id,
            'quantity_kg' => '80.000', 'justification' => 'x', 'closed_by' => $this->g->c->gestorAdmin->id, 'created_at' => now(),
        ];

        s28Fail(function () use ($row) {
            DB::table('waste_treatment_balance_closures')->insert($row);
            DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        }, 'evidencia');

        // Dentro del 5 %, sin evidencia, sí.
        DB::transaction(function () use ($row) {
            DB::table('waste_treatment_balance_closures')->insert([...$row, 'uuid' => (string) Str::uuid(), 'quantity_kg' => '75.000']);
            DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        });
    });
});

test('spec 028 Clarification 22: en Por residuo no cambia nada (Operaciones cierra todo el saldo sin evidencia)', function () {
    $this->g = G::make($this, mode: ReceptionGroupHandling::MODE_PER_WASTE);
    $lot = $this->g->handling->lots()->orderBy('id')->firstOrFail();
    $this->g->treat('400.000', G::daysAgo(3), G::daysAgo(2), lot: $lot);
    $this->g->distribute(['A' => '700.000', 'B' => '300.000', 'C' => '500.000']);

    $this->actingAs($this->g->c->gestorOperations)->postJson('/api/admin/treatment-executions/balance-closures', [
        'lot_uuid' => $lot->uuid, 'justification' => 'Merma.',
    ])->assertOk()->assertJsonPath('data.closed_kg', '300.000');
});

test('spec 028 M1: los rollbacks de las migraciones 000001 a 000003 no corren en producción', function () {
    $env = app()['env'];
    app()['env'] = 'production';

    try {
        foreach (['2026_12_01_000001_create_received_lots_tables', '2026_12_01_000002_move_treatments_to_received_lots', '2026_12_01_000003_spec028_security_review_guards'] as $file) {
            expect(fn () => (require database_path("migrations/{$file}.php"))->down())->toThrow(RuntimeException::class, 'producción');
        }
    } finally {
        app()['env'] = $env;
    }
});

test('spec 028 M1: el rollback restaura el guard de cierres de la 025 (exige un tratamiento finalizado con cantidad)', function () {
    $t = TreatmentScenario::make($this);
    (require database_path('migrations/2026_12_01_000003_spec028_security_review_guards.php'))->down();
    (require database_path('migrations/2026_12_01_000002_move_treatments_to_received_lots.php'))->down();

    s28Fail(fn () => DB::table('waste_treatment_balance_closures')->insert([
        'uuid' => (string) Str::uuid(), 'weight_distribution_line_id' => $t->lines['w2']->id, 'organization_id' => $t->c->gestor->id,
        'quantity_kg' => '1.000', 'justification' => 'x', 'closed_by' => $t->c->gestorOperations->id, 'created_at' => now(),
    ]), 'tratamiento finalizado');
});

describe('triggers de la base', function () {
    beforeEach(function () {
        $this->g = G::make($this);
    });

    test('spec 028 B1: la base no deja cambiar el modo de un grupo con movimiento', function () {
        $this->g->treat('10.000', G::daysAgo(3), G::daysAgo(2));

        s28Fail(fn () => DB::table('reception_group_handlings')->where('id', $this->g->handling->id)->update(['mode' => 'PER_WASTE', 'grouped_name' => null]), 'movimiento');
    });

    test('spec 028 B2: los compromisos vigentes de un lote no superan lo tratado más lo cerrado (también con los heredados)', function () {
        $draft = (function () {
            $this->g->distribute();

            return $this->g->drafts()['B'];
        })();
        $item = $draft->items()->sole();
        $execution = $this->g->treat('10.000', G::daysAgo(3), G::daysAgo(2));
        $row = [
            'certificate_id' => $draft->id, 'certificate_item_id' => $item->id, 'waste_service_request_item_id' => $this->g->items['B']->id,
            'received_lot_id' => $this->g->lot->id, 'waste_treatment_execution_id' => null, 'waste_treatment_balance_closure_id' => null,
            'quantity_kg' => '50.000', 'is_legacy' => true, 'created_at' => now(),
        ];

        // Un heredado de 50 kg (como los deja la migración) ya ocupa más que lo tratado.
        DB::statement('ALTER TABLE certificate_lot_commitments DISABLE TRIGGER certificate_lot_commitments_guard');
        DB::table('certificate_lot_commitments')->insert($row);
        DB::statement('ALTER TABLE certificate_lot_commitments ENABLE TRIGGER certificate_lot_commitments_guard');

        s28Fail(fn () => DB::table('certificate_lot_commitments')->insert([...$row, 'is_legacy' => false, 'waste_treatment_execution_id' => $execution->id, 'quantity_kg' => '10.000']), 'lote');
    });

    test('spec 028 B2: Por residuo, los compromisos tampoco superan lo distribuido', function () {
        $this->g = G::make($this, mode: ReceptionGroupHandling::MODE_PER_WASTE);
        $lot = $this->g->handling->lots()->orderBy('id')->firstOrFail();
        $execution = $this->g->treat('750.000', G::daysAgo(3), G::daysAgo(2), lot: $lot);
        $this->g->distribute(['A' => '700.000', 'B' => '300.000', 'C' => '500.000']);
        $draft = $this->g->drafts()['A'];
        $row = [
            'certificate_id' => $draft->id, 'certificate_item_id' => $draft->items()->sole()->id, 'waste_service_request_item_id' => $this->g->items['A']->id,
            'received_lot_id' => $lot->id, 'waste_treatment_execution_id' => $execution->id, 'quantity_kg' => '700.000', 'created_at' => now(),
        ];

        DB::table('certificate_lot_commitments')->insert($row);
        s28Fail(fn () => DB::table('certificate_lot_commitments')->insert([...$row, 'quantity_kg' => '10.000']), 'distribuido');
    });

    test('spec 028 B3: no se truncan compromisos, manejos ni lotes', function (string $table) {
        s28Fail(fn () => DB::statement("TRUNCATE {$table} CASCADE"), 'no se trunca');
    })->with(['certificate_lot_commitments', 'reception_group_handlings', 'received_lots']);
});

describe('B7 y ajustes para la web', function () {
    beforeEach(function () {
        $this->g = G::make($this);
    });

    test('spec 028 B7 contracts §1: el renombre se audita con el nombre anterior y el nuevo; sin cambios no audita ni sube la versión', function () {
        $url = "/api/admin/reception-group-handlings/{$this->g->handling->id}";
        $old = $this->g->handling->grouped_name;

        $this->actingAs($this->g->c->gestorOperations)->putJson($url, ['expected_version' => 1, 'mode' => 'GROUPED', 'grouped_name' => $old])
            ->assertOk()->assertJsonPath('data.version', 1);
        expect(SecurityLog::query()->where('event_type', 'RECEPTION_GROUP_HANDLING_CHANGED')->count())->toBe(0);

        $this->actingAs($this->g->c->gestorOperations)->putJson($url, ['expected_version' => 1, 'mode' => 'GROUPED', 'grouped_name' => 'Nuevo nombre'])
            ->assertOk()->assertJsonPath('data.version', 2);
        $log = SecurityLog::query()->where('event_type', 'RECEPTION_GROUP_HANDLING_CHANGED')->sole();

        expect($log->metadata)->toMatchArray(['renamed' => true, 'from_name' => $old, 'to_name' => 'Nuevo nombre', 'from_mode' => 'GROUPED', 'to_mode' => 'GROUPED']);
    });

    test('spec 028 contracts §1: can_change (elegir el modo) y can_rename (renombrar un agrupado con movimiento) van por separado', function () {
        $this->g->treat('10.000', G::daysAgo(3), G::daysAgo(2));
        $group = collect($this->actingAs($this->g->c->gestorOperations)->getJson("/api/admin/unload-receptions/{$this->g->reception->id}")
            ->assertOk()->json('reception.groups'))->firstWhere('id', $this->g->group->id);

        expect($group['handling']['can_change'])->toBeFalse()
            ->and($group['handling']['can_rename'])->toBeTrue();

        // El técnico (sin rol Operaciones ni Administrador) no renombra.
        expect(ReceptionGroupHandlingResource::present($this->g->handling->fresh(), $this->g->c->gestorTechnician)['can_rename'])->toBeFalse();
    });

    test('spec 028 contracts §5: cada ítem de la solicitud trae lot_kind', function () {
        $item = collect($this->actingAs($this->g->c->generatorAdmin)->getJson("/api/admin/service-requests/{$this->g->requests['A']->id}")
            ->assertOk()->json('service_request.items'))->firstWhere('id', $this->g->items['A']->id);
        $direct = collect($this->actingAs($this->g->c->generatorAdmin)->getJson("/api/admin/service-requests/{$this->g->c->direct['request']->id}")
            ->assertOk()->json('service_request.items'))->keyBy('id');

        expect($item['lot_kind'])->toBe('GROUPED')
            ->and($direct[$this->g->c->direct['items'][1]->id]['lot_kind'])->toBe('PER_WASTE')
            ->and($direct[$this->g->c->direct['withdrawn']->id]['lot_kind'])->toBeNull();
    });

    test('spec 028 contracts §5: el historial distingue el sistema (user null) de otra organización (user_hidden)', function () {
        WasteQuantityLedger::onReceptionClosed($this->g->reception->fresh());
        $this->actingAs($this->g->c->subgestorAdmin)->postJson("/api/admin/service-request-items/{$this->g->items['A']->id}/quantity-corrections", [
            'stage' => 'LOADED', 'value_kg' => '690', 'reason' => 'Ajuste.',
        ])->assertOk();

        $history = collect($this->actingAs($this->g->c->generatorAdmin)->getJson("/api/admin/service-request-items/{$this->g->items['A']->id}/quantity-history")->assertOk()->json('data'));

        expect($history->firstWhere('source', 'RECEPTION_CLOSE'))->toMatchArray(['user' => null, 'user_hidden' => false])
            ->and($history->firstWhere('source', 'MANUAL'))->toMatchArray(['user' => null, 'user_hidden' => true]);
    });

    test('spec 028 B6: el filtro listos para emitir evalúa como máximo N borradores y lo indica', function () {
        $this->g->treat('500.000', G::daysAgo(3), G::daysAgo(2));
        $this->g->distribute();
        $this->g->drafts();

        $full = $this->actingAs($this->g->c->gestorOperations)->getJson('/api/admin/certificates?tab=drafts&ready_to_issue=1')->assertOk();

        expect($full->json('meta.ready_to_issue_limit'))->toBe(CertificateInboxQuery::READY_TO_ISSUE_LIMIT)
            ->and($full->json('meta.ready_to_issue_truncated'))->toBeFalse()
            ->and(CertificateInboxQuery::READY_TO_ISSUE_LIMIT)->toBe(200);

        CertificateInboxQuery::$readyToIssueLimit = 1;

        try {
            $truncated = $this->actingAs($this->g->c->gestorOperations)->getJson('/api/admin/certificates?tab=drafts&ready_to_issue=1')->assertOk();

            expect($truncated->json('meta.ready_to_issue_truncated'))->toBeTrue()
                ->and(count($truncated->json('data')))->toBeLessThanOrEqual(1);
        } finally {
            CertificateInboxQuery::$readyToIssueLimit = CertificateInboxQuery::READY_TO_ISSUE_LIMIT;
        }
    });
});
