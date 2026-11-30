<?php

use App\Models\Branch;
use App\Models\BranchTreatment;
use App\Models\CertificateItem;
use App\Models\CertificateItemSource;
use App\Models\WasteTreatmentExecution;
use App\Services\Certificates\CertificateReadiness;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ManifestLoadScenario;
use Tests\Support\TreatmentScenario;

// Spec 025, /code-review (2026-11-27): código TRT por gestor (1), ítem sin
// fechas no se emite (2), `item_id` en TREATMENT_PENDING (3), límites del día
// de Bogotá en la lista (4), filtros nuevos de pendientes (6).

beforeEach(function () {
    $this->t = TreatmentScenario::make($this);
    $this->c = $this->t->c;
    // Spec 028 (research R3): tratamientos sobre lotes recibidos (`lot_uuid`).
    $this->l = $this->t->lots;
    $this->day = fn (int $days) => Carbon::now('America/Bogota')->subDays($days)->toDateString();
});

function trt25CrIssue($test, $certificate)
{
    // Spec 029 (FR-003): tres casillas; el ADMINISTRADOR firma las tres (antes, una firma del Técnico).
    return certificateSignAllHttp($test, $test->c->gestorAdmin, $certificate, [
        'signature' => ManifestLoadScenario::signaturePng(),
        'signer_name' => 'Laura Técnica',
        'signer_document_type' => 'CC',
        'signer_document_number' => '1020304050',
    ]);
}

test('spec 025 code-review 1: dos gestores reciben cada uno TRT-{año}-000001 (código único por organización)', function () {
    $year = Carbon::now('America/Bogota')->year;

    $first = $this->actingAs($this->c->gestorOperations)->postJson('/api/admin/treatment-executions', [
        'branch_id' => $this->c->plant->id, 'treatment_id' => $this->c->treatmentA->id, 'lot_uuids' => [$this->l['w1Partial']->uuid], 'started_on' => ($this->day)(1),
    ])->assertCreated();
    $second = $this->actingAs($this->c->gestor2Admin)->postJson('/api/admin/treatment-executions', [
        'branch_id' => $this->c->plant2->id, 'treatment_id' => $this->c->treatmentA->id, 'lot_uuids' => [$this->l['gestor2']->uuid], 'started_on' => ($this->day)(0),
    ])->assertCreated();

    expect($first->json('data.code'))->toBe(sprintf('TRT-%d-000001', $year))
        ->and($second->json('data.code'))->toBe(sprintf('TRT-%d-000001', $year));
});

test('spec 025 code-review 2 y 3: un ítem sin fechas de tratamiento no se emite; pending trae item_id', function () {
    Notification::fake();
    Storage::fake('manifests');
    $certificate = app(CertificateReadiness::class)->evaluate($this->c->chain['request']->id, $this->c->gestor->id)['certificate'];
    TreatmentScenario::treatCertificate($certificate);

    // Un ítem cuyas fuentes son solo líneas de 0 kg: saldo 0 y ningún tratamiento.
    $zero = $this->c->zeroKgCase(allZero: true);
    $zeroLine = $zero['distribution']->lines()->firstOrFail();
    $item = CertificateItem::query()->create([
        'certificate_id' => $certificate->id, 'waste_id' => $zero['wastes'][0]->id, 'quantity_kg' => '1.000',
        'treatment_id' => $this->c->treatmentB->id, 'treatment_name_snapshot' => 'B', 'disposal_method' => 'B',
    ]);
    CertificateItemSource::query()->insert([
        'certificate_item_id' => $item->id, 'weight_distribution_line_id' => $zeroLine->id,
        'waste_service_request_item_id' => $zero['items'][0]->id, 'quantity_kg' => '0.000',
    ]);

    $response = trt25CrIssue($this, $certificate)->assertUnprocessable()->assertJsonPath('code', 'TREATMENT_PENDING');

    expect($response->json('pending'))->toHaveCount(1)
        ->and($response->json('pending.0.item_id'))->toBe($item->id)
        ->and($response->json('pending.0.waste.id'))->toBe($zero['wastes'][0]->id)
        ->and($response->json('pending.0.balance_kg'))->toBe('0.000')
        ->and($certificate->fresh()->isDraft())->toBeTrue();
});

test('spec 025 code-review 3: los pendientes por saldo también traen item_id', function () {
    Notification::fake();
    $certificate = app(CertificateReadiness::class)->evaluate($this->c->chain['request']->id, $this->c->gestor->id)['certificate'];

    trt25CrIssue($this, $certificate)->assertUnprocessable()
        ->assertJsonPath('pending.0.item_id', $certificate->items()->value('id'))
        ->assertJsonPath('pending.0.balance_kg', '50.000');
});

test('spec 025 code-review 2: los residuos de 0 kg no salen en pendientes y cuentan como sin saldo', function () {
    $zero = $this->c->zeroKgCase(allZero: true);
    $zeroLine = $zero['distribution']->lines()->firstOrFail();

    expect(collect($this->actingAs($this->c->gestorAdmin)->getJson('/api/admin/treatment-executions/pending?per_page=100')->json('data'))->pluck('lot_uuid'))
        ->not->toContain(TreatmentScenario::lotOfLine($zeroLine)->uuid);
});

test('spec 025 code-review 4: los filtros from/to de la lista usan el día de Bogotá', function () {
    // Creado el día D a las 22:00 en Bogotá (= D+1 03:00 UTC), sin fechas propias.
    $bogotaDay = Carbon::now('America/Bogota')->subDays(2)->setTime(22, 0);
    $execution = WasteTreatmentExecution::factory()->forBranchTreatment($this->c->branchTreatments['A'], $this->c->gestorOperations)->create(['started_on' => null]);
    DB::table('waste_treatment_executions')->where('id', $execution->id)->update(['created_at' => $bogotaDay->copy()->utc()]);
    $day = $bogotaDay->toDateString();
    $next = $bogotaDay->copy()->addDay()->toDateString();
    $uuids = fn (array $query) => collect($this->actingAs($this->c->gestorOperations)->getJson('/api/admin/treatment-executions?'.http_build_query($query))->assertOk()->json('data'))->pluck('uuid')->all();

    expect($uuids(['to' => $day]))->toBe([$execution->uuid])
        ->and($uuids(['from' => $next]))->toBe([])
        ->and($uuids(['from' => $day, 'to' => $day]))->toBe([$execution->uuid]);
});

test('spec 025 code-review 6: pendientes filtran por sede elegible y solo con saldo disponible', function () {
    $plant3 = Branch::factory()->create(['organization_id' => $this->c->gestor->id]);
    BranchTreatment::factory()->create(['organization_id' => $this->c->gestor->id, 'branch_id' => $plant3->id, 'treatment_id' => $this->c->treatmentB->id]);
    $ids = fn (array $query) => collect($this->actingAs($this->c->gestorOperations)->getJson('/api/admin/treatment-executions/pending?'.http_build_query($query))->assertOk()->json('data'))->pluck('lot_uuid')->sort()->values()->all();

    expect($ids(['eligible_branch_id' => $plant3->id]))->toBe([$this->l['w2']->uuid])
        ->and($ids(['eligible_branch_id' => $this->c->plant->id]))->toHaveCount(5);

    // w2 queda comprometida por completo en un tratamiento en proceso.
    $this->actingAs($this->c->gestorOperations)->postJson('/api/admin/treatment-executions', [
        'branch_id' => $this->c->plant->id, 'treatment_id' => $this->c->treatmentB->id, 'lot_uuids' => [$this->l['w2']->uuid], 'started_on' => ($this->day)(1),
    ])->assertCreated();

    expect($ids([]))->toContain($this->l['w2']->uuid)
        ->and($ids(['available_only' => 1]))->not->toContain($this->l['w2']->uuid)
        ->and($ids(['available_only' => 1]))->toHaveCount(4);

    $this->actingAs($this->c->gestorOperations)->getJson('/api/admin/treatment-executions/pending?per_page=100')->assertOk()->assertJsonPath('meta.per_page', 100);
    $this->actingAs($this->c->gestorOperations)->getJson('/api/admin/treatment-executions/pending?per_page=101')->assertUnprocessable();
});
