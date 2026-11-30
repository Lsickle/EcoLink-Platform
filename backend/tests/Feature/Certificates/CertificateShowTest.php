<?php

use App\Models\Certificate;
use App\Models\CertificateDeliveryEvent;
use App\Models\CertificateStatus;
use App\Services\Certificates\CertificateReadiness;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Support\CertificateScenario;

// Spec 021 (T014; contracts §2; FR-017, FR-018; Clarification 28): detalle
// del certificado, con permisos y línea de tiempo por perspectiva.

beforeEach(function () {
    Notification::fake();
    $this->s = CertificateScenario::make($this);
    $this->draft = app(CertificateReadiness::class)->evaluate($this->s->direct['request']->id, $this->s->gestor->id)['certificate'];
});

function cer21Show($test, $actor, Certificate $certificate)
{
    return $test->actingAs($actor)->getJson("/api/admin/certificates/{$certificate->uuid}");
}

test('spec 021 contracts §2: forma del detalle de un borrador', function () {
    $response = cer21Show($this, $this->s->gestorAdmin, $this->draft)->assertOk();
    $request = $this->s->direct['request'];

    $response->assertJsonPath('data.uuid', $this->draft->uuid)
        ->assertJsonPath('data.certificate_code', null)
        ->assertJsonPath('data.status', ['code' => 'DRAFT', 'name' => 'Borrador'])
        ->assertJsonPath('data.delivery_status', null)
        ->assertJsonPath('data.version', 1)
        ->assertJsonPath('data.version_number', 1)
        ->assertJsonPath('data.service_request', ['uuid' => $request->uuid, 'code' => $request->request_code])
        ->assertJsonPath('data.generator', ['id' => $this->s->generator->id, 'name' => $this->s->generator->legal_name])
        ->assertJsonPath('data.branch', ['id' => $this->s->branch->id, 'name' => $this->s->branch->name])
        ->assertJsonPath('data.gestor', ['id' => $this->s->gestor->id, 'name' => $this->s->gestor->legal_name])
        ->assertJsonPath('data.subgestor', null)
        ->assertJsonPath('data.issued_at', null)
        ->assertJsonPath('data.signer', null)
        // Spec 029 (FR-003, FR-004): las tres casillas, sin firmar; sin `expires_at` ni `is_expired`.
        ->assertJsonPath('data.signatures.*.slot', ['OPERATIONS', 'PLANT_DIRECTION', 'LOGISTICS'])
        ->assertJsonPath('data.signatures.*.signed', [false, false, false])
        ->assertJsonPath('data.signatures.*.can_sign', [true, true, true])
        ->assertJsonPath('data.replaces', null)
        ->assertJsonPath('data.replaced_by', null)
        ->assertJsonPath('data.timeline.0.type', 'DRAFT_CREATED')
        ->assertJsonPath('data.permissions', [
            'edit' => true, 'sign' => true, 'enable' => false, 'retain' => false, 'request_correction' => false,
            'answer_correction' => false, 'revoke' => false, 'download' => false,
        ]);

    $items = $response->json('data.items');
    $w1 = collect($items)->firstWhere('waste.id', $this->s->direct['wastes'][1]->id);

    // Spec 025 (T014, contracts §10): cada ítem trae además `treatment_summary` (lo tratado).
    expect($items)->toHaveCount(2)
        ->and(array_keys($w1))->toEqualCanonicalizing(['id', 'waste', 'quantity_kg', 'treatment', 'disposal_method', 'first_received_on', 'treated_from', 'treated_until', 'sources', 'treatment_summary'])
        // Spec 028 (contracts §3): por lote de origen, lo necesario, disponible y faltante.
        ->and(collect($w1['treatment_summary'])->except('lots')->all())->toBe(['ready' => false, 'treated_from' => null, 'treated_until' => null, 'methods' => [], 'executions' => [], 'balance_kg' => '100.000', 'is_treated' => false])
        ->and(collect($w1['treatment_summary']['lots'])->pluck('missing_kg')->all())->toBe(['60.000', '40.000'])
        ->and(array_keys($w1['waste']))->toEqualCanonicalizing(['id', 'name', 'streams', 'hazard'])
        ->and($w1['quantity_kg'])->toBe('100.000')
        ->and($w1['treatment'])->toBe(['id' => $this->s->treatmentA->id, 'name' => $this->s->treatmentA->name])
        ->and($w1['first_received_on'])->toMatch('/^\d{4}-\d{2}-\d{2}$/')
        ->and($w1['sources'])->toHaveCount(2)
        ->and(array_keys($w1['sources'][0]))->toEqualCanonicalizing(['reception_uuid', 'route_code', 'quantity_kg'])
        ->and(collect($w1['sources'])->pluck('reception_uuid')->all())->toEqualCanonicalizing([$this->s->direct['partial']->uuid, $this->s->direct['remainder']->uuid]);
});

// Spec 029 (FR-002): LOGÍSTICA firma la casilla de Logística; el Técnico edita y no firma.
test('spec 021 Clarification 29 spec 029: LOGÍSTICA edita y firma su casilla; el Técnico edita sin firmar; staff solo lectura', function () {
    cer21Show($this, $this->s->gestorLogistics, $this->draft)->assertOk()
        ->assertJsonPath('data.permissions.edit', true)->assertJsonPath('data.permissions.sign', true)
        ->assertJsonPath('data.signatures.*.can_sign', [false, false, true]);
    cer21Show($this, $this->s->gestorTechnician, $this->draft)->assertOk()
        ->assertJsonPath('data.permissions.edit', true)->assertJsonPath('data.permissions.sign', false);
    cer21Show($this, $this->s->staff, $this->draft)->assertOk()
        ->assertJsonPath('data.permissions.edit', false)->assertJsonPath('data.permissions.sign', false);
});

test('spec 021 FR-017: el borrador es invisible (404) para Subgestor, generador, matriz, transportador y ajena', function () {
    foreach (['subgestorAdmin', 'generatorAdmin', 'parentAdmin', 'carrierAdmin', 'strangerAdmin'] as $actorKey) {
        cer21Show($this, $this->s->{$actorKey}, $this->draft)->assertNotFound()->assertJsonPath('message', Certificate::NOT_FOUND_MESSAGE);
    }

    cer21Show($this, $this->s->gestorAdmin, $this->draft)->assertOk();
});

test('spec 021 contracts §2: permisos por perspectiva de un certificado por habilitar', function () {
    $pending = $this->s->certificate($this->s->chain, ['pendingEnablement'], ['subgestor_organization_id' => $this->s->subgestor->id]);

    cer21Show($this, $this->s->subgestorLogistics, $pending)->assertOk()
        ->assertJsonPath('data.permissions.enable', true)
        ->assertJsonPath('data.permissions.retain', true)
        ->assertJsonPath('data.permissions.request_correction', true)
        ->assertJsonPath('data.permissions.download', true)
        ->assertJsonPath('data.permissions.revoke', false)
        ->assertJsonPath('data.subgestor', ['id' => $this->s->subgestor->id, 'name' => $this->s->subgestor->legal_name]);

    cer21Show($this, $this->s->gestorAdmin, $pending)->assertOk()
        ->assertJsonPath('data.permissions.enable', false)
        ->assertJsonPath('data.permissions.revoke', true)
        ->assertJsonPath('data.permissions.edit', false);

    cer21Show($this, $this->s->generator2Admin, $pending)->assertNotFound();
});

test('spec 021 contracts §2: emitido con firmante; el generador ve el detalle y descarga', function () {
    $available = $this->s->certificate($this->s->twoGestors, ['issued']);

    cer21Show($this, $this->s->generatorAdmin, $available)->assertOk()
        ->assertJsonPath('data.status.code', 'ISSUED')
        ->assertJsonPath('data.certificate_code', $available->certificate_code)
        ->assertJsonPath('data.signer.name', $available->signer_name)
        ->assertJsonPath('data.signer.document_type', 'CC')
        ->assertJsonPath('data.signer.signed_at', $available->issued_at->toIso8601ZuluString())
        ->assertJsonPath('data.permissions.download', true)
        ->assertJsonPath('data.permissions.edit', false)
        ->assertJsonPath('data.permissions.revoke', false);

    cer21Show($this, $this->s->parentAdmin, $available)->assertOk()->assertJsonPath('data.permissions.download', true);
});

test('spec 021 Clarification 28: las notas de entrega y el motivo de revocación no llegan al generador', function () {
    $certificate = $this->s->certificate($this->s->chain, ['pendingEnablement'], ['subgestor_organization_id' => $this->s->subgestor->id]);
    CertificateDeliveryEvent::query()->create(['certificate_id' => $certificate->id, 'event_type' => 'RETAINED', 'note' => 'Cartera pendiente', 'user_id' => $this->s->subgestorAdmin->id, 'organization_id' => $this->s->subgestor->id]);
    CertificateDeliveryEvent::query()->create(['certificate_id' => $certificate->id, 'event_type' => 'ENABLED', 'note' => null, 'user_id' => $this->s->subgestorAdmin->id, 'organization_id' => $this->s->subgestor->id]);
    $certificate->forceFill(['delivery_status' => 'AVAILABLE', 'made_available_at' => now()->addSecond(), 'made_available_by' => $this->s->subgestorAdmin->id])->save();
    $certificate->forceFill([
        'certificate_status_id' => CertificateStatus::idFor('REVOKED'), 'is_current' => false,
        'revoked_at' => now()->addSeconds(2), 'revoked_by_user_id' => $this->s->gestorAdmin->id, 'revocation_reason' => 'Fecha errada',
    ])->save();

    $forSubgestor = collect(cer21Show($this, $this->s->subgestorAdmin, $certificate)->assertOk()->json('data.timeline'));
    expect($forSubgestor->firstWhere('type', 'RETAINED')['detail']['note'])->toBe('Cartera pendiente')
        ->and($forSubgestor->firstWhere('type', 'REVOKED')['detail']['reason'])->toBe('Fecha errada');

    $forGenerator = cer21Show($this, $this->s->generator2Admin, $certificate)->assertOk();
    $timeline = collect($forGenerator->json('data.timeline'));

    expect($timeline->pluck('type')->all())->not->toContain('RETAINED')
        ->and($timeline->pluck('type')->all())->toContain('REVOKED')
        ->and($timeline->firstWhere('type', 'REVOKED')['detail'])->not->toHaveKey('reason')
        ->and(json_encode($forGenerator->json()))->not->toContain('Cartera pendiente')
        ->and(json_encode($forGenerator->json()))->not->toContain('Fecha errada');
});

test('spec 021 contracts §2: sin certificates.read → 403', function () {
    cer21Show($this, $this->s->gestorDriver, $this->draft)->assertForbidden();
});

test('spec 021 contracts §2: consultas acotadas (sin N+1 por residuo)', function () {
    $extra = $this->s->zeroKgCase();
    $certificate = app(CertificateReadiness::class)->evaluate($extra['request']->id, $this->s->gestor->id)['certificate'];

    cer21Show($this, $this->s->gestorAdmin, $certificate)->assertOk();
    DB::enableQueryLog();
    cer21Show($this, $this->s->gestorAdmin, $this->draft)->assertOk();
    $few = count(DB::getQueryLog());
    DB::flushQueryLog();
    cer21Show($this, $this->s->gestorAdmin, $certificate)->assertOk();
    $again = count(DB::getQueryLog());
    DB::disableQueryLog();

    // Spec 029: + las firmas y la huella del borrador (casillas por la policy, con memo).
    expect($few)->toBeLessThan(55)->and($again)->toBe($few);
});
