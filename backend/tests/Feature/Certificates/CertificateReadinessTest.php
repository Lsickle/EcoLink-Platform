<?php

use App\Models\Certificate;
use App\Models\CertificateItem;
use App\Models\CertificateItemSource;
use App\Models\CertificateStatus;
use App\Models\SecurityLog;
use App\Models\WasteServiceRequest;
use App\Models\WeightDistribution;
use App\Models\WeightDistributionLine;
use App\Models\WeightDistributionStatus;
use App\Services\Certificates\CertificateReadiness;
use Illuminate\Support\Facades\Notification;
use Tests\Support\CertificateScenario;

// Spec 021 (T010; research R2, R4, R5; FR-001 a FR-004, Clarification 25):
// el borrador del certificado nace solo cuando todo lo de la solicitud para
// un gestor está recibido, cerrado, sin remanente y con distribución
// confirmada vigente.

beforeEach(function () {
    Notification::fake();
    $this->s = CertificateScenario::make($this);
    $this->readiness = app(CertificateReadiness::class);
});

function cer21Ready($test, WasteServiceRequest $request, int $gestorId): ?Certificate
{
    return $test->readiness->evaluate($request->id, $gestorId)['certificate'];
}

test('spec 021 FR-001 FR-002: con todo recibido y confirmado crea el borrador con un residuo por fila y la suma de los descargues', function () {
    $case = $this->s->direct;
    $certificate = cer21Ready($this, $case['request'], $this->s->gestor->id);

    expect($certificate)->not->toBeNull()
        ->and($certificate->statusCode())->toBe(CertificateStatus::DRAFT)
        ->and($certificate->isDraft())->toBeTrue()
        ->and($certificate->gestor_organization_id)->toBe($this->s->gestor->id)
        ->and($certificate->tenant_organization_id)->toBe($this->s->gestor->id)
        ->and($certificate->generator_organization_id)->toBe($this->s->generator->id)
        ->and($certificate->generator_branch_id)->toBe($this->s->branch->id)
        ->and($certificate->subgestor_organization_id)->toBeNull()
        ->and($certificate->is_current)->toBeTrue()
        ->and($certificate->version_number)->toBe(1);

    $items = $certificate->items()->get()->keyBy('waste_id');

    // Retirado en sitio y con la programación cancelada no cuentan (ni bloquean ni aparecen).
    expect($items)->toHaveCount(2)
        ->and($items[$case['wastes'][1]->id]->quantity_kg)->toBe('100.000')
        ->and($items[$case['wastes'][2]->id]->quantity_kg)->toBe('30.000')
        ->and($items[$case['wastes'][1]->id]->quantity_kg)->toBe($this->s->distributedKg($case['request'], $case['wastes'][1]))
        ->and($items[$case['wastes'][1]->id]->treatment_id)->toBe($this->s->treatmentA->id)
        ->and($items[$case['wastes'][2]->id]->treatment_id)->toBe($this->s->treatmentB->id)
        ->and($items[$case['wastes'][1]->id]->treatment_name_snapshot)->toBe($this->s->treatmentA->name)
        ->and($items[$case['wastes'][1]->id]->disposal_method)->toStartWith($this->s->treatmentA->name)
        ->and($items[$case['wastes'][1]->id]->treated_from)->toBeNull()
        ->and($items[$case['wastes'][1]->id]->treated_until)->toBeNull();
});

test('spec 021 R1: certificate_item_sources enlaza cada línea de distribución confirmada con su ítem de la solicitud', function () {
    $case = $this->s->direct;
    $certificate = cer21Ready($this, $case['request'], $this->s->gestor->id);
    $w1 = $certificate->items()->where('waste_id', $case['wastes'][1]->id)->sole();
    $w2 = $certificate->items()->where('waste_id', $case['wastes'][2]->id)->sole();

    $sources = CertificateItemSource::query()->where('certificate_item_id', $w1->id)->orderBy('quantity_kg')->get();

    expect($sources)->toHaveCount(2)
        ->and($sources->pluck('quantity_kg')->all())->toBe(['40.000', '60.000'])
        ->and($sources->pluck('waste_service_request_item_id')->unique()->all())->toBe([$case['items'][1]->id])
        ->and(CertificateItemSource::query()->where('certificate_item_id', $w2->id)->count())->toBe(1);

    foreach ($sources as $source) {
        $line = WeightDistributionLine::query()->findOrFail($source->weight_distribution_line_id);
        expect($line->quantity_kg)->toBe($source->quantity_kg);
    }
});

test('spec 021 R5: first_received_on es la fecha (Bogotá) del primer pesaje de las recepciones del residuo', function () {
    $case = $this->s->direct;
    $certificate = cer21Ready($this, $case['request'], $this->s->gestor->id);
    $w1 = $certificate->items()->where('waste_id', $case['wastes'][1]->id)->sole();

    expect($w1->first_received_on->toDateString())
        ->toBe($case['partial']->weighed_at->copy()->setTimezone('America/Bogota')->toDateString());
});

test('spec 021 R2: con un remanente pendiente no crea el borrador', function () {
    $case = $this->s->directCase(withRemainder: false);

    expect(cer21Ready($this, $case['request'], $this->s->gestor->id))->toBeNull()
        ->and(Certificate::query()->where('service_request_id', $case['request']->id)->exists())->toBeFalse();
});

test('spec 021 R2: con una distribución en borrador no crea el borrador', function () {
    $case = $this->s->directCase(confirm: false);

    expect(cer21Ready($this, $case['request'], $this->s->gestor->id))->toBeNull();
});

test('spec 021 R2: con la distribución anulada no crea el borrador', function () {
    $case = $this->s->chainCase();
    $case['distribution']->forceFill([
        'weight_distribution_status_id' => WeightDistributionStatus::idFor(WeightDistributionStatus::ANNULLED),
        'annulled_at' => now(),
        'annulled_by_user_id' => $this->s->subgestorAdmin->id,
        'annulment_reason' => 'Error de reparto.',
    ])->save();

    expect(cer21Ready($this, $case['request'], $this->s->gestor->id))->toBeNull();
});

test('spec 021 R2: con una recepción que no está CLOSED o con un grupo pending_unload no crea el borrador', function () {
    $case = $this->s->chainCase();
    $case['reception']->groups()->update(['pending_unload' => true]);

    expect(cer21Ready($this, $case['request'], $this->s->gestor->id))->toBeNull();
});

test('spec 021 Clarification 5: una solicitud con residuos para dos gestores da dos borradores con solo lo suyo', function () {
    $case = $this->s->twoGestors;
    $first = cer21Ready($this, $case['request'], $this->s->gestor->id);
    $second = cer21Ready($this, $case['request'], $this->s->gestor2->id);

    expect($first->items()->pluck('waste_id')->all())->toBe([$case['wastes'][0]->id])
        ->and($second->items()->pluck('waste_id')->all())->toBe([$case['wastes'][1]->id])
        ->and($first->items()->sole()->quantity_kg)->toBe('25.000')
        ->and($second->items()->sole()->quantity_kg)->toBe('15.000')
        ->and($second->gestor_organization_id)->toBe($this->s->gestor2->id);
});

test('spec 021 Clarification 25: el residuo con 0 kg no aparece; si todo suma 0 no hay borrador', function () {
    $case = $this->s->zeroKgCase();
    $certificate = cer21Ready($this, $case['request'], $this->s->gestor->id);

    expect($certificate->items()->pluck('waste_id')->all())->toBe([$case['wastes'][0]->id]);

    $allZero = $this->s->zeroKgCase(allZero: true);

    expect(cer21Ready($this, $allZero['request'], $this->s->gestor->id))->toBeNull()
        ->and(Certificate::query()->where('service_request_id', $allZero['request']->id)->exists())->toBeFalse();
});

test('spec 021 R4: el Subgestor es la contraparte CHAIN o DELEGATED con rol SUBGESTOR', function (string $flow) {
    $case = $this->s->chainCase($flow);

    expect(cer21Ready($this, $case['request'], $this->s->gestor->id)->subgestor_organization_id)->toBe($this->s->subgestor->id);
})->with([WasteServiceRequest::FLOW_CHAIN, WasteServiceRequest::FLOW_DELEGATED]);

test('spec 021 R4: sin contraparte (solicitud antigua) cae a la transportadora de la distribución SUBGESTOR', function () {
    $case = $this->s->legacySubgestorCase();

    expect($case['distribution']->mode)->toBe(WeightDistribution::MODE_SUBGESTOR)
        ->and(cer21Ready($this, $case['request'], $this->s->gestor->id)->subgestor_organization_id)->toBe($this->s->subgestor->id);
});

test('spec 021 R4: una contraparte sin rol SUBGESTOR activo no es Subgestor', function () {
    $case = $this->s->chainCase();
    $this->s->subgestor->businessRoles()->updateExistingPivot(
        $this->s->subgestor->businessRoles()->where('code', 'SUBGESTOR')->value('business_roles.id'),
        ['is_active' => false],
    );

    expect(cer21Ready($this, $case['request'], $this->s->gestor->id)->subgestor_organization_id)->toBeNull();
});

test('spec 021 R3: un descargue EXTERNAL no crea certificado EcoLink', function () {
    $case = $this->s->externalCase();

    expect(cer21Ready($this, $case['request'], $this->s->externalGestor->id))->toBeNull()
        ->and($this->readiness->evaluateDistribution($case['distribution']))->toBe([])
        ->and(Certificate::query()->where('service_request_id', $case['request']->id)->exists())->toBeFalse();
});

test('spec 021 FR-003: es idempotente (una sola vigente por solicitud y gestor)', function () {
    $request = $this->s->direct['request'];
    $first = $this->readiness->evaluate($request->id, $this->s->gestor->id);
    $second = $this->readiness->evaluate($request->id, $this->s->gestor->id);

    expect($first['created'])->toBeTrue()
        ->and($second['created'])->toBeFalse()
        ->and($second['certificate']->id)->toBe($first['certificate']->id)
        ->and(Certificate::query()->where('service_request_id', $request->id)->count())->toBe(1)
        ->and(CertificateItem::query()->where('certificate_id', $first['certificate']->id)->count())->toBe(2);
});

test('spec 021 R2: evaluateDistribution evalúa los pares (solicitud, gestor) de la distribución', function () {
    $case = $this->s->direct;
    $results = $this->readiness->evaluateDistribution($case['distributions'][1]);

    expect($results)->toHaveCount(1)
        ->and($results[0]['certificate']->service_request_id)->toBe($case['request']->id)
        ->and($results[0]['created'])->toBeTrue();
});

test('spec 021 FR-004: no modifica la distribución, la recepción ni sus grupos', function () {
    $case = $this->s->direct;
    $distribution = $case['distributions'][0]->fresh();
    $reception = $case['partial']->fresh();
    $before = [
        $distribution->only(['version', 'updated_at', 'confirmed_at', 'weight_distribution_status_id']),
        $reception->only(['status', 'updated_at', 'version']),
        $reception->groups()->orderBy('id')->get(['id', 'updated_at', 'received_weight_kg'])->toArray(),
    ];

    cer21Ready($this, $case['request'], $this->s->gestor->id);

    expect([
        $distribution->fresh()->only(['version', 'updated_at', 'confirmed_at', 'weight_distribution_status_id']),
        $reception->fresh()->only(['status', 'updated_at', 'version']),
        $reception->groups()->orderBy('id')->get(['id', 'updated_at', 'received_weight_kg'])->toArray(),
    ])->toEqual($before);
});

test('spec 021 R11: audita CERTIFICATE_DRAFT_CREATED', function () {
    $certificate = $this->readiness->evaluate($this->s->direct['request']->id, $this->s->gestor->id, $this->s->staff)['certificate'];

    $log = SecurityLog::query()->where('event_type', 'CERTIFICATE_DRAFT_CREATED')->sole();

    expect($log->metadata['certificate_id'])->toBe($certificate->id)
        ->and($log->metadata['service_request_id'])->toBe($this->s->direct['request']->id)
        ->and($log->metadata['gestor_organization_id'])->toBe($this->s->gestor->id)
        ->and($log->metadata['item_count'])->toBe(2);
});
