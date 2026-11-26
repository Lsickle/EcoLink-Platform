<?php

use App\Models\Certificate;
use App\Models\CertificateStatus;
use App\Models\SecurityLog;
use App\Models\TransportScheduleItem;
use App\Models\WasteServiceRequestItem;
use App\Models\WorkflowLog;
use App\Services\Certificates\CertificateReadiness;
use App\Services\Certificates\CertificateService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CertificateScenario;
use Tests\Support\ManifestLoadScenario;

// Spec 021 (T031; contracts §7; FR-020, FR-021; Clarifications 14, 18, 27,
// 28; RN-130 a RN-133, D-CER-04): revocar un emitido con motivo y la nueva
// versión en borrador en la misma transacción.

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    $this->s = CertificateScenario::make($this);
    $this->issued = cer21RevokeIssue($this->s, $this->s->direct);
});

/** Borrador por Readiness, con fechas y método, y emitido por el servicio. */
function cer21RevokeIssue(CertificateScenario $s, array $case): Certificate
{
    $draft = app(CertificateReadiness::class)->evaluate($case['request']->id, $s->gestor->id)['certificate'];
    $today = Carbon::now('America/Bogota')->toDateString();

    foreach ($draft->items()->get() as $item) {
        $item->forceFill(['treated_from' => $item->first_received_on->toDateString(), 'treated_until' => $today, 'disposal_method' => "Método {$item->waste_id}"])->save();
    }

    return CertificateService::issue($draft->fresh(), $s->gestorTechnician, [
        'expected_version' => $draft->fresh()->version,
        'signature' => ManifestLoadScenario::signaturePng(),
        'signer_name' => 'Laura Técnica',
        'signer_document_type' => 'CC',
        'signer_document_number' => '1020304050',
    ]);
}

function cer21Revoke($test, $actor, Certificate $certificate, array $overrides = [])
{
    return $test->actingAs($actor)->postJson("/api/admin/certificates/{$certificate->uuid}/revoke", [
        'expected_version' => $certificate->fresh()->version,
        'reason' => 'Fecha de tratamiento errada en el residuo 2.',
        ...$overrides,
    ]);
}

test('spec 021 FR-020 FR-021: el Administrador del emisor revoca con motivo y nace el borrador de la nueva versión', function () {
    $response = cer21Revoke($this, $this->s->gestorAdmin, $this->issued)->assertOk();
    $revoked = $this->issued->fresh();
    $draft = Certificate::query()->where('replaces_certificate_id', $revoked->id)->sole();

    expect($response->json('data.status.code'))->toBe(CertificateStatus::REVOKED)
        ->and($response->json('data.replaced_by'))->toBe(['uuid' => $draft->uuid])
        ->and($revoked->statusCode())->toBe(CertificateStatus::REVOKED)
        ->and($revoked->is_current)->toBeFalse()
        ->and($revoked->revoked_at)->not->toBeNull()
        ->and($revoked->revoked_by_user_id)->toBe($this->s->gestorAdmin->id)
        ->and($revoked->revocation_reason)->toBe('Fecha de tratamiento errada en el residuo 2.')
        ->and($revoked->version)->toBe($this->issued->version + 1)
        ->and($revoked->certificate_code)->toBe($this->issued->certificate_code);

    expect($draft->isDraft())->toBeTrue()
        ->and($draft->is_current)->toBeTrue()
        ->and($draft->version_number)->toBe(2)
        ->and($draft->statusCode())->toBe(CertificateStatus::DRAFT)
        ->and($draft->gestor_organization_id)->toBe($revoked->gestor_organization_id)
        ->and($draft->service_request_id)->toBe($revoked->service_request_id);

    // Fechas y método precargados del revocado; cantidades y fuentes de la distribución vigente.
    $old = $revoked->items()->get()->keyBy('waste_id');
    foreach ($draft->items()->with('sources')->get() as $item) {
        $previous = $old->get($item->waste_id);
        expect($item->treated_from->toDateString())->toBe($previous->treated_from->toDateString())
            ->and($item->treated_until->toDateString())->toBe($previous->treated_until->toDateString())
            ->and($item->disposal_method)->toBe($previous->disposal_method)
            ->and((string) $item->quantity_kg)->toBe($this->s->distributedKg($this->s->direct['request'], $item->waste))
            ->and($item->sources)->not->toBeEmpty();
    }
    expect($draft->items()->count())->toBe($revoked->items()->count());

    expect(WorkflowLog::query()->where('process_type', 'CERTIFICATE')->where('process_id', $revoked->id)->where('new_status', 'REVOKED')->exists())->toBeTrue();
});

test('spec 021 FR-020 D-CER-04: el Administrador de EcoLink revoca cualquiera', function () {
    cer21Revoke($this, $this->s->staff, $this->issued)->assertOk()->assertJsonPath('data.status.code', 'REVOKED');

    expect($this->issued->fresh()->revoked_by_user_id)->toBe($this->s->staff->id)
        ->and(Certificate::query()->where('replaces_certificate_id', $this->issued->id)->exists())->toBeTrue();
});

test('spec 021 FR-020 Clarification 18: Operaciones y Técnico del emisor, Subgestor y generador → 403; ajena → 404', function () {
    foreach ([$this->s->gestorOperations, $this->s->gestorTechnician, $this->s->gestorLogistics, $this->s->generatorAdmin] as $actor) {
        cer21Revoke($this, $actor, $this->issued)->assertForbidden();
    }

    $chain = cer21RevokeIssue($this->s, $this->s->chain);
    cer21Revoke($this, $this->s->subgestorAdmin, $chain)->assertForbidden();

    cer21Revoke($this, $this->s->strangerAdmin, $this->issued)->assertNotFound();
    cer21Revoke($this, $this->s->gestor2Admin, $this->issued)->assertNotFound();
    cer21Revoke($this, $this->s->carrierAdmin, $this->issued)->assertNotFound();
    $this->actingAs($this->s->gestorAdmin)->postJson('/api/admin/certificates/no-es-uuid/revoke', ['expected_version' => 1, 'reason' => 'x'])->assertNotFound();

    expect($this->issued->fresh()->isRevoked())->toBeFalse();
});

test('spec 021 FR-020 RN-133: el motivo es obligatorio (1–2000)', function () {
    cer21Revoke($this, $this->s->gestorAdmin, $this->issued, ['reason' => '   '])->assertUnprocessable()->assertJsonValidationErrors(['reason']);
    cer21Revoke($this, $this->s->gestorAdmin, $this->issued, ['reason' => str_repeat('a', 2001)])->assertUnprocessable()->assertJsonValidationErrors(['reason']);
    cer21Revoke($this, $this->s->gestorAdmin, $this->issued, ['expected_version' => null])->assertUnprocessable()->assertJsonValidationErrors(['expected_version']);

    expect($this->issued->fresh()->isRevoked())->toBeFalse();
});

test('spec 021 Clarification 27: vencido → 422 EXPIRED; borrador → 422 NOT_ISSUED; ya revocado → NOT_ISSUED; versión vieja → 409', function () {
    $this->travelTo(now()->addYears(5)->addDay());
    cer21Revoke($this, $this->s->gestorAdmin, $this->issued)->assertUnprocessable()->assertJsonPath('code', 'EXPIRED');
    $this->travelBack();

    cer21Revoke($this, $this->s->gestorAdmin, $this->issued, ['expected_version' => $this->issued->version + 7])
        ->assertStatus(409)->assertJsonPath('code', 'CERTIFICATE_CHANGED');

    $draft = app(CertificateReadiness::class)->evaluate($this->s->twoGestors['request']->id, $this->s->gestor->id)['certificate'];
    cer21Revoke($this, $this->s->gestorAdmin, $draft)->assertUnprocessable()->assertJsonPath('code', 'NOT_ISSUED');

    cer21Revoke($this, $this->s->gestorAdmin, $this->issued)->assertOk();
    cer21Revoke($this, $this->s->gestorAdmin, $this->issued)->assertUnprocessable()->assertJsonPath('code', 'NOT_ISSUED');
});

test('spec 021 FR-021 RN-131: la nueva versión, al emitirse, recibe un número nuevo; el revocado sigue consultable y descargable', function () {
    cer21Revoke($this, $this->s->gestorAdmin, $this->issued)->assertOk();
    $draft = Certificate::query()->where('replaces_certificate_id', $this->issued->id)->sole();

    $this->actingAs($this->s->gestorTechnician)->postJson("/api/admin/certificates/{$draft->uuid}/issue", [
        'expected_version' => $draft->version,
        'signature' => ManifestLoadScenario::signaturePng(),
        'signer_name' => 'Laura Técnica',
        'signer_document_type' => 'CC',
        'signer_document_number' => '1020304050',
    ])->assertOk();

    $newVersion = $draft->fresh();
    expect($newVersion->certificate_code)->not->toBeNull()->not->toBe($this->issued->certificate_code)
        ->and($newVersion->replaces_certificate_id)->toBe($this->issued->id);

    $this->actingAs($this->s->gestorAdmin)->getJson("/api/admin/certificates/{$this->issued->uuid}")->assertOk()
        ->assertJsonPath('data.status.code', 'REVOKED')
        ->assertJsonPath('data.replaced_by.uuid', $newVersion->uuid);
    $this->actingAs($this->s->gestorAdmin)->get("/api/admin/certificates/{$this->issued->uuid}/pdf")->assertOk();
    $this->actingAs($this->s->generatorAdmin)->get("/api/admin/certificates/{$this->issued->uuid}/pdf")->assertOk();
});

test('spec 021 US3-7 Clarification 28: el generador ve el revocado marcado, sin el motivo', function () {
    cer21Revoke($this, $this->s->gestorAdmin, $this->issued)->assertOk();

    $generator = $this->actingAs($this->s->generatorAdmin)->getJson("/api/admin/certificates/{$this->issued->uuid}")->assertOk();
    $revokedEvent = collect($generator->json('data.timeline'))->firstWhere('type', 'REVOKED');

    expect($generator->json('data.status.code'))->toBe('REVOKED')
        ->and($revokedEvent)->not->toBeNull()
        ->and($revokedEvent['detail'] ?? [])->not->toHaveKey('reason')
        ->and(json_encode($generator->json()))->not->toContain('Fecha de tratamiento errada');

    $gestor = $this->actingAs($this->s->gestorAdmin)->getJson("/api/admin/certificates/{$this->issued->uuid}")->assertOk();
    expect(collect($gestor->json('data.timeline'))->firstWhere('type', 'REVOKED')['detail']['reason'])->toBe('Fecha de tratamiento errada en el residuo 2.');

    $inbox = $this->actingAs($this->s->generatorAdmin)->getJson('/api/admin/certificates?tab=revoked')->assertOk();
    expect(collect($inbox->json('data'))->pluck('uuid')->all())->toBe([$this->issued->uuid]);
});

test('spec 021 FR-020 R11: auditoría CERTIFICATE_REVOKED y CERTIFICATE_NEW_VERSION sin el motivo en la metadata', function () {
    cer21Revoke($this, $this->s->gestorAdmin, $this->issued)->assertOk();
    $draft = Certificate::query()->where('replaces_certificate_id', $this->issued->id)->sole();

    $revoked = SecurityLog::query()->where('event_type', 'CERTIFICATE_REVOKED')->sole();
    $newVersion = SecurityLog::query()->where('event_type', 'CERTIFICATE_NEW_VERSION')->sole();

    expect($revoked->metadata['certificate_id'])->toBe($this->issued->id)
        ->and($newVersion->metadata['certificate_id'])->toBe($draft->id)
        ->and($newVersion->metadata['replaces_certificate_id'])->toBe($this->issued->id)
        ->and(json_encode([$revoked->metadata, $newVersion->metadata, $revoked->description, $newVersion->description]))->not->toContain('Fecha de tratamiento errada');
});

test('spec 021 FR-021: si la solicitud ya no está lista, revoca sin borrador; Readiness lo genera enlazado cuando vuelva a estarlo', function () {
    // Un ítem aceptado más, programado y aún sin descargar: la solicitud deja de estar lista.
    $first = $this->s->direct['items'][1];
    $pendingItem = WasteServiceRequestItem::factory()->create([
        'service_request_id' => $first->service_request_id,
        'item_sequence' => 99,
        'waste_id' => $first->waste_id,
        'waste_treatment_approval_id' => $first->waste_treatment_approval_id,
        'waste_name_snapshot' => $first->waste_name_snapshot,
        'item_status_id' => $first->item_status_id,
    ]);
    $pendingSchedule = TransportScheduleItem::factory()->create([
        'transport_schedule_id' => TransportScheduleItem::query()->where('waste_service_request_item_id', $first->id)->value('transport_schedule_id'),
        'waste_service_request_item_id' => $pendingItem->id,
        'waste_id' => $pendingItem->waste_id,
    ]);

    cer21Revoke($this, $this->s->gestorAdmin, $this->issued)->assertOk()->assertJsonPath('data.replaced_by', null);
    expect(Certificate::query()->where('service_request_id', $this->s->direct['request']->id)->current()->exists())->toBeFalse();

    // Se cancela esa programación: vuelve a estar lista.
    $pendingSchedule->forceFill(['is_active' => false])->save();
    $draft = app(CertificateReadiness::class)->evaluate($this->s->direct['request']->id, $this->s->gestor->id)['certificate'];

    expect($draft->replaces_certificate_id)->toBe($this->issued->id)
        ->and($draft->version_number)->toBe(2)
        ->and($draft->items()->first()->disposal_method)->toStartWith('Método ');
});

test('spec 021 US3-7: el generador no recibe el enlace al borrador de la nueva versión (lo vería como 404); el gestor sí', function () {
    cer21Revoke($this, $this->s->gestorAdmin, $this->issued)->assertOk();
    $draft = Certificate::query()->where('replaces_certificate_id', $this->issued->id)->sole();

    $generatorView = $this->actingAs($this->s->generatorAdmin)->getJson("/api/admin/certificates/{$this->issued->uuid}")->assertOk();

    expect($generatorView->json('data.replaced_by'))->toBeNull()
        ->and(collect($generatorView->json('data.timeline'))->firstWhere('type', 'NEW_VERSION')['detail'] ?? [])->not->toHaveKey('uuid');

    $this->actingAs($this->s->generatorAdmin)->getJson("/api/admin/certificates/{$draft->uuid}")->assertNotFound();

    $this->actingAs($this->s->gestorAdmin)->getJson("/api/admin/certificates/{$this->issued->uuid}")
        ->assertOk()
        ->assertJsonPath('data.replaced_by.uuid', $draft->uuid);
});
