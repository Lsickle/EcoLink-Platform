<?php

use App\Models\Certificate;
use App\Models\UnloadReception;
use App\Models\WasteServiceRequest;
use App\Models\WeightDistribution;
use App\Models\WeightDistributionStatus;
use App\Services\UnloadReceptionBuilder;
use Tests\Support\CertificateScenario;

// Spec 021 (T007): el escenario arma con datos reales del modelo los casos
// que usan Readiness (R2, R4, R5), la policy (R10) y las bandejas.

beforeEach(function () {
    $this->s = CertificateScenario::make($this);
});

test('spec 021 R2: solicitud sin Subgestor con dos residuos para el gestor en dos descargues (parcial + remanente) y distribuciones confirmadas', function () {
    $case = $this->s->direct;
    $request = $case['request']->fresh();

    expect($request->effectiveFlowType())->toBe(WasteServiceRequest::FLOW_DIRECT)
        ->and($request->computeFlowType())->toBe(WasteServiceRequest::FLOW_DIRECT)
        ->and($request->counterparty_organization_id)->toBe($this->s->gestor->id)
        ->and($case['partial']->transport_route_id)->toBe($case['remainder']->transport_route_id)
        ->and($case['partial']->stop->stop_sequence)->toBeLessThan($case['remainder']->stop->stop_sequence)
        ->and($case['partial']->tenant_organization_id)->toBe($this->s->plainCarrier->id)
        ->and($case['partial']->receiving_organization_id)->toBe($this->s->gestor->id)
        ->and($case['partial']->status)->toBe(UnloadReception::STATUS_CLOSED);

    // R2.3: tras el segundo descargue no queda remanente en el recorrido.
    expect(UnloadReceptionBuilder::remainders((int) $case['partial']->transport_route_id))->toBe([]);

    foreach ($case['distributions'] as $distribution) {
        expect($distribution->fresh()->statusCode())->toBe(WeightDistributionStatus::CONFIRMED)
            ->and($distribution->mode)->toBe(WeightDistribution::MODE_AUTOMATIC);
    }

    // Cantidades: W1 = 60 + 40 del parcial y el remanente; W2 = 30.
    expect($this->s->distributedKg($request, $case['wastes'][1]))->toBe('100.000')
        ->and($this->s->distributedKg($request, $case['wastes'][2]))->toBe('30.000');
});

test('spec 021 R2: sin el segundo descargue queda el remanente pendiente; con la distribución en borrador no está confirmada', function () {
    $pending = $this->s->directCase(withRemainder: false);
    $draft = $this->s->directCase(confirm: false);

    expect(UnloadReceptionBuilder::remainders((int) $pending['partial']->transport_route_id))->not->toBe([])
        ->and($pending['remainder'])->toBeNull()
        ->and(collect($draft['distributions'])->every(fn (WeightDistribution $d) => $d->fresh()->statusCode() === WeightDistributionStatus::DRAFT))->toBeTrue();
});

test('spec 021 R2 Assumptions: el ítem retirado en sitio y el de programación cancelada son de la misma solicitud y no tienen programación activa', function () {
    $case = $this->s->direct;

    expect($case['withdrawn']->service_request_id)->toBe($case['request']->id)
        ->and($case['withdrawn']->withdrawn_at)->not->toBeNull()
        ->and($case['withdrawn']->itemStatus->code)->toBe('ACCEPTED')
        ->and($case['withdrawn']->activeTransportScheduleItem)->toBeNull()
        ->and($case['cancelled']->service_request_id)->toBe($case['request']->id)
        ->and($case['cancelled']->itemStatus->code)->toBe('ACCEPTED')
        ->and($case['cancelled']->activeTransportScheduleItem)->toBeNull();
});

test('spec 021 R4: solicitud CHAIN y DELEGATED con contraparte Subgestor (rol SUBGESTOR activo), transportada por ella en modo SUBGESTOR', function (string $flow) {
    $case = $flow === WasteServiceRequest::FLOW_CHAIN ? $this->s->chain : $this->s->chainCase(WasteServiceRequest::FLOW_DELEGATED);
    $request = $case['request']->fresh();

    expect($request->flow_type)->toBe($flow)
        ->and($request->computeFlowType())->toBe($flow)
        ->and($request->counterparty_organization_id)->toBe($this->s->subgestor->id)
        ->and($request->gestor_organization_id)->toBe($this->s->gestor->id)
        ->and($this->s->subgestor->activeBusinessRoleCodes())->toContain('SUBGESTOR')
        ->and($case['reception']->tenant_organization_id)->toBe($this->s->subgestor->id)
        ->and($case['distribution']->mode)->toBe(WeightDistribution::MODE_SUBGESTOR)
        ->and($case['distribution']->fresh()->statusCode())->toBe(WeightDistributionStatus::CONFIRMED);
})->with([WasteServiceRequest::FLOW_CHAIN, WasteServiceRequest::FLOW_DELEGATED]);

test('spec 021 R4 (fallback): solicitud antigua sin contraparte, transportada por el Subgestor en modo SUBGESTOR', function () {
    $case = $this->s->legacySubgestorCase();

    expect($case['request']->counterparty_organization_id)->toBeNull()
        ->and($case['distribution']->mode)->toBe(WeightDistribution::MODE_SUBGESTOR)
        ->and($case['distribution']->carrier_organization_id)->toBe($this->s->subgestor->id);
});

test('spec 021 Clarification 5: solicitud con residuos para dos gestores, cada uno con su descargue confirmado', function () {
    $case = $this->s->twoGestors;

    expect($case['receptions'][0]->receiving_organization_id)->toBe($this->s->gestor->id)
        ->and($case['receptions'][1]->receiving_organization_id)->toBe($this->s->gestor2->id)
        ->and($this->s->gestorOf($case['items'][0]))->toBe($this->s->gestor->id)
        ->and($this->s->gestorOf($case['items'][1]))->toBe($this->s->gestor2->id)
        ->and($this->s->distributedKg($case['request'], $case['wastes'][0]))->toBe('25.000')
        ->and($this->s->distributedKg($case['request'], $case['wastes'][1]))->toBe('15.000');
});

test('spec 021 Clarification 25: residuo con 0 kg y caso con todo en 0 kg', function () {
    $mixed = $this->s->zeroKgCase();
    $allZero = $this->s->zeroKgCase(allZero: true);

    expect($this->s->distributedKg($mixed['request'], $mixed['wastes'][0]))->toBe('50.000')
        ->and($this->s->distributedKg($mixed['request'], $mixed['wastes'][1]))->toBe('0.000')
        ->and($this->s->distributedKg($allZero['request'], $allZero['wastes'][0]))->toBe('0.000')
        ->and($mixed['distribution']->fresh()->statusCode())->toBe(WeightDistributionStatus::CONFIRMED);
});

test('spec 021 R3: descargue EXTERNAL a un gestor externo con distribución confirmada', function () {
    $case = $this->s->externalCase();

    expect($case['reception']->mode)->toBe(UnloadReception::MODE_EXTERNAL)
        ->and($case['reception']->receiving_organization_id)->toBe($this->s->externalGestor->id)
        ->and($case['distribution']->fresh()->statusCode())->toBe(WeightDistributionStatus::CONFIRMED);
});

test('spec 021 RN-188: el generador G1 tiene organización matriz; el transportador T no tiene rol Subgestor', function () {
    expect($this->s->generator->fresh()->parent_organization_id)->toBe($this->s->parent->id)
        ->and($this->s->generator2->fresh()->parent_organization_id)->toBeNull()
        ->and($this->s->plainCarrier->activeBusinessRoleCodes())->not->toContain('SUBGESTOR')
        ->and($this->s->staff->isPlatformStaff())->toBeTrue();
});

test('spec 021 T007: usuarios por rol y organización', function () {
    expect($this->s->gestorAdmin->hasRole('ADMINISTRADOR'))->toBeTrue()
        ->and($this->s->gestorOperations->hasRole('OPERACIONES'))->toBeTrue()
        ->and($this->s->gestorTechnician->hasRole('TECNICO_AMBIENTAL'))->toBeTrue()
        ->and($this->s->gestorLogistics->hasRole('LOGÍSTICA'))->toBeTrue()
        ->and($this->s->gestorDriver->hasRole('CONDUCTOR_AUXILIAR'))->toBeTrue()
        ->and($this->s->gestorAdmin->tenant_organization_id)->toBe($this->s->gestor->id)
        ->and($this->s->subgestorAdmin->tenant_organization_id)->toBe($this->s->subgestor->id)
        ->and($this->s->generatorAdmin->tenant_organization_id)->toBe($this->s->generator->id)
        ->and($this->s->parentAdmin->tenant_organization_id)->toBe($this->s->parent->id)
        ->and($this->s->carrierAdmin->tenant_organization_id)->toBe($this->s->plainCarrier->id)
        ->and($this->s->strangerAdmin->tenant_organization_id)->toBe($this->s->stranger->id)
        ->and($this->s->gestor2Admin->tenant_organization_id)->toBe($this->s->gestor2->id)
        ->and($this->s->generatorAdmin->hasPermission('certificates.read'))->toBeTrue();
});

test('spec 021 T007: certificate() arma un certificado por factory para el caso dado', function () {
    $draft = $this->s->certificate($this->s->direct);
    $pending = $this->s->certificate($this->s->chain, ['pendingEnablement']);

    expect($draft->isDraft())->toBeTrue()
        ->and($draft->service_request_id)->toBe($this->s->direct['request']->id)
        ->and($draft->gestor_organization_id)->toBe($this->s->gestor->id)
        ->and($draft->generator_organization_id)->toBe($this->s->generator->id)
        ->and($draft->subgestor_organization_id)->toBeNull()
        ->and($pending->subgestor_organization_id)->toBe($this->s->subgestor->id)
        ->and($pending->delivery_status)->toBe(Certificate::DELIVERY_PENDING_ENABLEMENT);
});
