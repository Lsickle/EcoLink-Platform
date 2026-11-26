<?php

use App\Jobs\PrepareCertificates;
use App\Models\Certificate;
use App\Models\CertificateItemSource;
use App\Models\SecurityLog;
use App\Models\WeightDistributionLine;
use App\Models\WeightDistributionStatus;
use App\Services\Certificates\CertificateReadiness;
use App\Services\Certificates\CertificateService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CertificateScenario;
use Tests\Support\ManifestLoadScenario;

// Spec 021 (T032; FR-022, ECO-441, research R13, Clarification 13): una
// distribución que respalda un certificado emitido vigente no se anula; con
// solo un borrador, se anula y el borrador se descarta y luego se regenera.

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    Queue::fake();
    $this->s = CertificateScenario::make($this);
    $this->distribution = $this->s->chain['distribution'];
    $this->draft = app(CertificateReadiness::class)->evaluate($this->s->chain['request']->id, $this->s->gestor->id)['certificate'];
});

function cer21GuardIssue(Certificate $draft, $actor): Certificate
{
    $today = Carbon::now('America/Bogota')->toDateString();

    foreach ($draft->items()->get() as $item) {
        $item->forceFill(['treated_from' => $item->first_received_on->toDateString(), 'treated_until' => $today])->save();
    }

    return CertificateService::issue($draft->fresh(), $actor, [
        'expected_version' => $draft->fresh()->version,
        'signature' => ManifestLoadScenario::signaturePng(),
        'signer_name' => 'Laura Técnica',
        'signer_document_type' => 'CC',
        'signer_document_number' => '1020304050',
    ]);
}

function cer21GuardAnnul($test, $actor, $distribution)
{
    return $test->actingAs($actor)->postJson("/api/admin/weight-distributions/{$distribution->uuid}/annul", [
        'expected_version' => $distribution->fresh()->version,
        'reason' => 'Error de reparto entre sedes.',
    ]);
}

test('spec 021 FR-022 ECO-441: con un certificado emitido vigente, anular → 422 CERTIFIED y permissions.annul=false', function () {
    $this->actingAs($this->s->subgestorOperations)->getJson("/api/admin/weight-distributions/{$this->distribution->uuid}")
        ->assertOk()->assertJsonPath('data.permissions.annul', true);

    cer21GuardIssue($this->draft, $this->s->gestorTechnician);

    cer21GuardAnnul($this, $this->s->subgestorOperations, $this->distribution)
        ->assertUnprocessable()
        ->assertJsonPath('code', 'CERTIFIED');

    expect($this->distribution->fresh()->annulled_at)->toBeNull();
    $this->actingAs($this->s->subgestorOperations)->getJson("/api/admin/weight-distributions/{$this->distribution->uuid}")
        ->assertOk()->assertJsonPath('data.permissions.annul', false);
});

test('spec 021 FR-022 R6: con solo un borrador, la anulación pasa, el borrador se borra y se regenera al confirmar la nueva distribución', function () {
    cer21GuardAnnul($this, $this->s->subgestorOperations, $this->distribution)->assertOk()->assertJsonPath('data.status.code', 'ANNULLED');

    expect(Certificate::query()->whereKey($this->draft->id)->exists())->toBeFalse()
        ->and(CertificateItemSource::query()->whereIn('weight_distribution_line_id', WeightDistributionLine::query()->where('weight_distribution_id', $this->distribution->id)->select('id'))->exists())->toBeFalse();

    $log = SecurityLog::query()->where('event_type', 'CERTIFICATE_DRAFT_DISCARDED')->sole();
    expect($log->metadata['certificate_id'])->toBe($this->draft->id)
        ->and($log->metadata['weight_distribution_id'])->toBe($this->distribution->id);

    // La nueva distribución confirmada dispara `PrepareCertificates`.
    $replacement = $this->s->distribute($this->s->chain['reception']->fresh());
    (new PrepareCertificates($replacement->id, $this->s->subgestorOperations->id))->handle(app(CertificateReadiness::class));

    $regenerated = Certificate::query()->current()->where('service_request_id', $this->s->chain['request']->id)->sole();
    $lineIds = WeightDistributionLine::query()->where('weight_distribution_id', $replacement->id)->pluck('id')->all();

    expect($regenerated->id)->not->toBe($this->draft->id)
        ->and($regenerated->isDraft())->toBeTrue()
        ->and($regenerated->replaces_certificate_id)->toBeNull()
        ->and($regenerated->version_number)->toBe(1)
        ->and(CertificateItemSource::query()->whereIn('certificate_item_id', $regenerated->items()->select('id'))->pluck('weight_distribution_line_id')->all())->toEqualCanonicalizing($lineIds);
});

test('spec 021 FR-022: después de revocar, anular pasa y descarta el borrador de la nueva versión', function () {
    $issued = cer21GuardIssue($this->draft, $this->s->gestorTechnician);
    CertificateService::revoke($issued, $this->s->gestorAdmin, $issued->version, 'Fecha errada.');
    $newVersion = Certificate::query()->where('replaces_certificate_id', $issued->id)->sole();

    $this->actingAs($this->s->subgestorOperations)->getJson("/api/admin/weight-distributions/{$this->distribution->uuid}")
        ->assertOk()->assertJsonPath('data.permissions.annul', true);
    cer21GuardAnnul($this, $this->s->subgestorOperations, $this->distribution)->assertOk();

    expect(Certificate::query()->whereKey($newVersion->id)->exists())->toBeFalse()
        ->and($issued->fresh()->isRevoked())->toBeTrue();

    // Regenerado con la nueva distribución, vuelve a enlazar al revocado.
    $replacement = $this->s->distribute($this->s->chain['reception']->fresh());
    (new PrepareCertificates($replacement->id, null))->handle(app(CertificateReadiness::class));

    $regenerated = Certificate::query()->current()->where('service_request_id', $this->s->chain['request']->id)->sole();
    expect($regenerated->replaces_certificate_id)->toBe($issued->id)->and($regenerated->version_number)->toBe(2);
});

test('spec 021 R13: el trigger impide anular por SQL directo con un emitido vigente', function () {
    cer21GuardIssue($this->draft, $this->s->gestorTechnician);

    expect(fn () => DB::transaction(fn () => DB::table('weight_distributions')->where('id', $this->distribution->id)->update([
        'weight_distribution_status_id' => WeightDistributionStatus::idFor(WeightDistributionStatus::ANNULLED),
        'version' => $this->distribution->version + 1,
        'updated_at' => now(),
        'annulled_at' => now(),
        'annulled_by_user_id' => $this->s->subgestorAdmin->id,
        'annulment_reason' => 'Directo.',
    ])))->toThrow(QueryException::class, 'certificado emitido vigente');

    expect(DB::table('weight_distributions')->where('id', $this->distribution->id)->value('annulled_at'))->toBeNull();
});
