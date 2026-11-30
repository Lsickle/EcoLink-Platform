<?php

use App\Models\Certificate;
use App\Models\CertificateLotCommitment;
use App\Models\ReceptionGroupHandling;
use App\Services\Certificates\CertificateLotAvailability;
use App\Services\Certificates\CertificateReadiness;
use App\Services\Treatments\TreatmentBalance;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\GroupedLotScenario as G;
use Tests\Support\ManifestLoadScenario;

// Spec 028 (T010; contracts §3; FR-007 a FR-013, FR-012a; US3 a US5;
// quickstart escenario 1; SC-002 a SC-004): cada certificado se emite cuando
// lo tratado y aún no comprometido de su lote alcanza lo distribuido; los
// kilos se comprometen en orden cronológico (fechas y método de los
// tratamientos usados), el cierre de saldo cuenta y revocar los libera.

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
});

function s28Issue($test, Certificate $certificate)
{
    // Spec 029 (FR-003): tres casillas; el ADMINISTRADOR firma las tres (antes, una firma del Técnico).
    return certificateSignAllHttp($test, $test->g->c->gestorAdmin, $certificate, [
        'signature' => ManifestLoadScenario::signaturePng(),
        'signer_name' => 'Laura Técnica',
        'signer_document_type' => 'CC',
        'signer_document_number' => '1020304050',
    ]);
}

function s28Summary($test, Certificate $certificate, $actor = null): array
{
    return $test->actingAs($actor ?? $test->g->c->gestorOperations)->getJson("/api/admin/certificates/{$certificate->uuid}")->assertOk()->json('data.items.0.treatment_summary');
}

describe('ejemplo de referencia (agrupado)', function () {
    beforeEach(function () {
        $this->g = G::make($this);
        $this->monday = G::daysAgo(6);
        $this->tuesday = G::daysAgo(5);
        $this->thursday = G::daysAgo(3);
        $this->e1 = $this->g->treat('100.000', $this->monday, $this->monday, 'Incineración lunes');
        $this->e2 = $this->g->treat('400.000', $this->tuesday, $this->tuesday, 'Incineración martes');
        $this->g->conciliate('1545.000');
        $this->g->distribute();
        $this->drafts = $this->g->drafts();
    });

    test('spec 028 FR-007 FR-008 FR-012 US3-1 US3-2: con 500 tratados, B (320) se puede emitir; A y C dicen cuánto falta', function () {
        $b = s28Summary($this, $this->drafts['B']);
        $a = s28Summary($this, $this->drafts['A']);
        $c = s28Summary($this, $this->drafts['C']);

        expect($b['ready'])->toBeTrue()
            ->and($b['lots'])->toBe([[
                'lot_uuid' => $this->g->lot->uuid, 'kind' => 'GROUPED', 'name' => $this->g->handling->grouped_name,
                'needed_kg' => '320.000', 'available_kg' => '500.000', 'missing_kg' => '0.000',
            ]])
            ->and($b['treated_from'])->toBe($this->monday)
            ->and($b['treated_until'])->toBe($this->tuesday)
            ->and($a['ready'])->toBeFalse()
            ->and($a['lots'][0]['missing_kg'])->toBe('200.000')
            ->and($c['ready'])->toBeFalse()
            ->and($c['lots'][0]['missing_kg'])->toBe('25.000');

        s28Issue($this, $this->drafts['A'])->assertUnprocessable()
            ->assertJsonPath('code', 'TREATMENT_PENDING')
            ->assertJsonPath('missing.0.lot_uuid', $this->g->lot->uuid)
            ->assertJsonPath('missing.0.needed_kg', '700.000')
            ->assertJsonPath('missing.0.available_kg', '500.000')
            ->assertJsonPath('missing.0.missing_kg', '200.000');
    });

    test('spec 028 FR-012 contracts §3: la bandeja filtra los borradores listos para emitir', function () {
        $uuids = fn (array $query) => collect($this->actingAs($this->g->c->gestorOperations)->getJson('/api/admin/certificates?'.http_build_query(['tab' => 'drafts', ...$query]))
            ->assertOk()->json('data'))->pluck('uuid')->sort()->values()->all();

        expect($uuids(['ready_to_issue' => 1]))->toBe([$this->drafts['B']->uuid])
            ->and($uuids([]))->toHaveCount(3);

        $rows = collect($this->actingAs($this->g->c->gestorOperations)->getJson('/api/admin/certificates?tab=drafts')->json('data'))->keyBy('uuid');

        expect($rows[$this->drafts['B']->uuid]['ready_to_issue'])->toBeTrue()
            ->and($rows[$this->drafts['A']->uuid]['ready_to_issue'])->toBeFalse();
    });

    test('spec 028 FR-009 FR-010 FR-011 US3 US4 US5 SC-003 SC-004: escenario completo del ejemplo de referencia', function () {
        // B (320): lunes 100 + martes 220 → lunes a martes, con los dos métodos.
        s28Issue($this, $this->drafts['B'])->assertOk()->assertJsonPath('data.status.code', 'ISSUED');
        $b = $this->drafts['B']->fresh()->items()->sole();

        expect($b->treated_from->toDateString())->toBe($this->monday)
            ->and($b->treated_until->toDateString())->toBe($this->tuesday)
            ->and($b->disposal_method)->toBe('Incineración lunes · Incineración martes')
            ->and(CertificateLotCommitment::query()->where('certificate_id', $this->drafts['B']->id)->orderBy('id')->get()
                ->map(fn ($k) => [$k->waste_treatment_execution_id, $k->quantity_kg])->all())
            ->toBe([[$this->e1->id, '100.000'], [$this->e2->id, '220.000']]);

        // US3-3: C ve 180 disponibles y le faltan 345.
        expect(s28Summary($this, $this->drafts['C'])['lots'][0])->toMatchArray(['available_kg' => '180.000', 'missing_kg' => '345.000']);

        // Jueves 1.000 → A (700): martes 180 + jueves 520, martes a jueves.
        $e3 = $this->g->treat('1000.000', $this->thursday, $this->thursday, 'Incineración jueves');
        s28Issue($this, $this->drafts['A'])->assertOk();
        $a = $this->drafts['A']->fresh()->items()->sole();

        expect($a->treated_from->toDateString())->toBe($this->tuesday)
            ->and($a->treated_until->toDateString())->toBe($this->thursday)
            ->and(CertificateLotCommitment::query()->where('certificate_id', $this->drafts['A']->id)->orderBy('id')->get()
                ->map(fn ($k) => [$k->waste_treatment_execution_id, $k->quantity_kg])->all())
            ->toBe([[$this->e2->id, '180.000'], [$e3->id, '520.000']]);

        // C (525): quedan 480; con el cierre de 45 kg se emite, con las fechas del jueves (US5-1).
        s28Issue($this, $this->drafts['C'])->assertUnprocessable()->assertJsonPath('missing.0.missing_kg', '45.000');
        $this->actingAs($this->g->c->gestorOperations)->postJson('/api/admin/treatment-executions/balance-closures', [
            'lot_uuid' => $this->g->lot->uuid, 'justification' => 'Merma por humedad.',
        ])->assertOk()->assertJsonPath('data.closed_kg', '45.000');
        s28Issue($this, $this->drafts['C'])->assertOk();
        $c = $this->drafts['C']->fresh()->items()->sole();

        expect($c->treated_from->toDateString())->toBe($this->thursday)
            ->and($c->treated_until->toDateString())->toBe($this->thursday)
            ->and($c->disposal_method)->toBe('Incineración jueves');

        // SC-003: lo certificado = lo tratado + lo cerrado = 1.545 = lo distribuido.
        expect((string) CertificateLotCommitment::query()->where('received_lot_id', $this->g->lot->id)->whereNull('released_at')->sum('quantity_kg'))->toBe('1545.000');

        // FR-011 US3-6: revocar B libera sus 320; el nuevo borrador los vuelve a necesitar y se puede emitir.
        $this->actingAs($this->g->c->gestorAdmin)->postJson("/api/admin/certificates/{$this->drafts['B']->uuid}/revoke", [
            'expected_version' => $this->drafts['B']->fresh()->version, 'reason' => 'Error en el NIT.',
        ])->assertOk();

        expect(CertificateLotCommitment::query()->where('certificate_id', $this->drafts['B']->id)->whereNull('released_at')->count())->toBe(0);

        $newB = Certificate::query()->where('service_request_id', $this->g->requests['B']->id)->whereNull('issued_at')->sole();
        $summary = s28Summary($this, $newB);

        expect($summary['ready'])->toBeTrue()
            ->and($summary['lots'][0])->toMatchArray(['needed_kg' => '320.000', 'available_kg' => '320.000']);

        s28Issue($this, $newB)->assertOk();
    });

    test('spec 028 FR-009 US3-4: dos emisiones del mismo agrupado con disponible para una: la segunda recibe el disponible real', function () {
        $this->g->treat('100.000', $this->thursday, $this->thursday); // 600 tratados: B (320) y C (525) alcanzan cada uno por separado.

        expect(s28Summary($this, $this->drafts['B'])['ready'])->toBeTrue()
            ->and(s28Summary($this, $this->drafts['C'])['ready'])->toBeTrue();

        $statements = [];
        DB::listen(function ($query) use (&$statements) {
            $statements[] = strtolower($query->sql);
        });

        s28Issue($this, $this->drafts['B'])->assertOk();

        $handlingLock = collect($statements)->search(fn (string $sql) => str_contains($sql, 'from "reception_group_handlings"') && str_contains($sql, 'for update'));
        $certificateLock = collect($statements)->search(fn (string $sql) => str_contains($sql, 'from "certificates"') && str_contains($sql, 'for update'));

        expect($handlingLock)->not->toBeFalse()
            ->and($certificateLock)->toBeGreaterThan($handlingLock);

        s28Issue($this, $this->drafts['C'])->assertUnprocessable()
            ->assertJsonPath('code', 'TREATMENT_PENDING')
            ->assertJsonPath('missing.0.available_kg', '280.000');

        // SC-002: nunca más comprometido que tratado + cerrado.
        expect((string) CertificateLotCommitment::query()->where('received_lot_id', $this->g->lot->id)->whereNull('released_at')->sum('quantity_kg'))->toBe('320.000');
    });
});

test('spec 028 FR-008 US3-5: un certificado con residuos de dos lotes no se emite si uno no alcanza, y dice cuál', function () {
    $this->g = G::make($this);
    $t = $this->g->t;
    $certificate = app(CertificateReadiness::class)->evaluate($this->g->c->direct['request']->id, $this->g->c->gestor->id)['certificate'];
    $t->treat('A', [$t->lots['w1Partial']->id => '60.000'], G::daysAgo(2), G::daysAgo(1));
    $t->treat('B', [$t->lots['w2']->id => '30.000'], G::daysAgo(2), G::daysAgo(1));

    $response = s28Issue($this, $certificate)->assertUnprocessable()->assertJsonPath('code', 'TREATMENT_PENDING');

    expect($response->json('missing'))->toHaveCount(1)
        ->and($response->json('missing.0'))->toMatchArray(['lot_uuid' => $t->lots['w1Remainder']->uuid, 'needed_kg' => '40.000', 'available_kg' => '0.000', 'missing_kg' => '40.000']);

    $t->treat('A', [$t->lots['w1Remainder']->id => '40.000'], G::daysAgo(1), G::daysAgo(0));

    s28Issue($this, $certificate)->assertOk();
});

test('spec 028 FR-012a Clarification 9: Por residuo, lo tratado de más queda como diferencia y no sirve a otros residuos', function () {
    $this->g = G::make($this, mode: ReceptionGroupHandling::MODE_PER_WASTE);
    $lots = $this->g->handling->lots()->orderBy('id')->get()->values();
    $this->g->treat('750.000', G::daysAgo(5), G::daysAgo(4), lot: $lots[0]);
    $this->g->distribute(['A' => '700.000', 'B' => '300.000', 'C' => '500.000']);
    $drafts = $this->g->drafts();

    expect(s28Summary($this, $drafts['A'])['lots'][0])->toMatchArray(['needed_kg' => '700.000', 'available_kg' => '700.000', 'missing_kg' => '0.000'])
        ->and(s28Summary($this, $drafts['B'])['lots'][0])->toMatchArray(['available_kg' => '0.000', 'missing_kg' => '300.000']);

    s28Issue($this, $drafts['A'])->assertOk();

    expect(CertificateLotAvailability::lotsInfo([$lots[0]->id])[$lots[0]->id]['available_kg'])->toBe('0.000');
});

// Spec 028 Clarification 20 (decisión del usuario 2026-11-28): en Por residuo
// el cierre de saldo no cuenta contra el tope del grupo; se limita al saldo
// del lote (distribuido − tratado − cerrado). El control duro del grupo queda
// solo para lo tratado.
test('spec 028 Clarification 20: con el grupo en su tope, Y cierra su saldo y se certifica con las fechas de sus tratamientos', function () {
    $this->g = G::make($this, outOfTolerance: false, mode: ReceptionGroupHandling::MODE_PER_WASTE);
    $lots = $this->g->handling->lots()->orderBy('id')->get()->values(); // A = X, B = Y
    $this->g->treat('1050.000', G::daysAgo(5), G::daysAgo(5), 'Incineración X', lot: $lots[0]);
    $this->g->treat('450.000', G::daysAgo(4), G::daysAgo(3), 'Incineración Y', lot: $lots[1]); // tope 1.500 alcanzado
    $this->g->distribute(['A' => '900.000', 'B' => '600.000', 'C' => '0.000']);

    // Y: saldo 150 aunque el grupo esté en su tope; X queda con 150 de diferencia.
    $this->actingAs($this->g->c->gestorOperations)->postJson('/api/admin/treatment-executions/balance-closures', [
        'lot_uuid' => $lots[1]->uuid, 'quantity_kg' => '150.001', 'justification' => 'Merma.',
    ])->assertUnprocessable()->assertJsonPath('code', 'QUANTITY_EXCEEDS_BALANCE')->assertJsonPath('available_kg', '150.000');
    $this->actingAs($this->g->c->gestorOperations)->postJson('/api/admin/treatment-executions/balance-closures', [
        'lot_uuid' => $lots[1]->uuid, 'justification' => 'Merma por humedad.',
    ])->assertOk()->assertJsonPath('data.closed_kg', '150.000')->assertJsonPath('data.balance_kg', '0.000');

    app(CertificateReadiness::class)->evaluate($this->g->requests['B']->id, $this->g->c->gestor->id);
    $certificate = Certificate::query()->where('service_request_id', $this->g->requests['B']->id)->whereNull('issued_at')->sole();

    s28Issue($this, $certificate)->assertOk();
    $item = $certificate->fresh()->items()->sole();

    expect($item->treated_from->toDateString())->toBe(G::daysAgo(4))
        ->and($item->treated_until->toDateString())->toBe(G::daysAgo(3))
        ->and($item->disposal_method)->toBe('Incineración Y');

    // El tope sigue valiendo para lo tratado: el grupo ya no admite más.
    expect(TreatmentBalance::forLots([$lots[2]->id])[$lots[2]->id]['available_kg'])->toBe('0.000');
});
