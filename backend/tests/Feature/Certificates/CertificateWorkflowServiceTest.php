<?php

use App\Models\Certificate;
use App\Models\CertificateStatus;
use App\Models\File;
use App\Models\Role;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowLog;
use App\Models\WorkflowTransition;
use App\Models\WorkflowTransitionRole;
use App\Models\WorkflowVersion;
use App\Services\Certificates\CertificateWorkflowService;
use Database\Factories\CertificateSignatureFactory;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\CertificateScenario;

// Spec 021 (T008; research R6, D-WF-06, FR-007, FR-020, FR-028): DRAFT ->
// ISSUED e ISSUED -> REVOKED pasan por el motor de workflow con revisión de
// rol (sin transición "de sistema": siempre firma o revoca una persona). El
// WorkflowLog queda con el tenant del gestor emisor.

beforeEach(function () {
    $this->s = CertificateScenario::make($this);
    $this->draft = $this->s->certificate($this->s->direct);
});

/** @return array<string, mixed> columnas de la emisión, para que pase el CHECK `certificates_issued_check`. */
function cer21IssuePayload(Certificate $certificate, User $signer): array
{
    $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    // Spec 029 (B5): el trigger exige las tres casillas firmadas.
    CertificateSignatureFactory::completeSlots($certificate->id);

    return [
        'certificate_code' => 'CER-2026-000001',
        'issued_at' => now(),
        'expires_at' => now()->addYears(5),
        'retain_until' => now()->addYears(5),
        'pdf_file_id' => File::factory()->create(['tenant_organization_id' => $certificate->gestor_organization_id])->id,
        'pdf_sha256' => str_repeat('a', 64),
        'verification_token_hash' => hash('sha256', $token),
        'signed_by_user_id' => $signer->id,
        'delivery_status' => Certificate::DELIVERY_AVAILABLE,
        'version' => $certificate->version + 1,
    ];
}

/** @return array<string, mixed> */
function cer21RevokePayload(Certificate $certificate, User $actor): array
{
    return [
        'is_current' => false,
        'revoked_at' => now(),
        'revoked_by_user_id' => $actor->id,
        'revocation_reason' => 'Fecha de tratamiento errada.',
        'version' => $certificate->version + 1,
    ];
}

test('spec 021 FR-007: DRAFT -> ISSUED escribe el estado y la emisión y deja el WorkflowLog con el tenant del gestor', function (string $actorKey) {
    $actor = $this->s->{$actorKey};

    $result = CertificateWorkflowService::transition($this->draft, $actor, CertificateStatus::ISSUED, cer21IssuePayload($this->draft, $actor));

    expect($result->statusCode())->toBe(CertificateStatus::ISSUED)
        ->and($result->isIssued())->toBeTrue()
        ->and($result->certificate_code)->toBe('CER-2026-000001')
        ->and($result->signed_by_user_id)->toBe($actor->id)
        ->and($result->version)->toBe(2);

    $log = WorkflowLog::query()->where('process_type', 'CERTIFICATE')->where('process_id', $this->draft->id)->sole();

    expect($log->tenant_organization_id)->toBe($this->s->gestor->id)
        ->and($log->user_id)->toBe($actor->id)
        ->and($log->previous_status)->toBe('DRAFT')
        ->and($log->new_status)->toBe('ISSUED')
        ->and($log->event_code)->toBe('CERTIFICATE_ISSUED')
        ->and($log->source)->toBe('api');
})->with(['gestorAdmin', 'gestorOperations', 'gestorTechnician']);

// Spec 029 (Clarification 11): DRAFT -> ISSUED no restringe roles; quién firma lo decide CertificatePolicy por permiso.
test('spec 029 Clarification 11: el motor no exige rol para DRAFT -> ISSUED', function () {
    $actor = $this->s->gestorDriver;

    expect(CertificateWorkflowService::actorMayIssue($actor))->toBeTrue();

    CertificateWorkflowService::transition($this->draft, $actor, CertificateStatus::ISSUED, cer21IssuePayload($this->draft, $actor));
    expect($this->draft->fresh()->statusCode())->toBe(CertificateStatus::ISSUED);
});

test('spec 021 FR-020: ISSUED -> REVOKED solo con ADMINISTRADOR', function () {
    $issued = $this->s->certificate($this->s->twoGestors, ['issued']);

    expect(fn () => CertificateWorkflowService::transition($issued, $this->s->gestorOperations, CertificateStatus::REVOKED, cer21RevokePayload($issued, $this->s->gestorOperations)))
        ->toThrow(HttpException::class);

    $result = CertificateWorkflowService::transition($issued, $this->s->gestorAdmin, CertificateStatus::REVOKED, cer21RevokePayload($issued, $this->s->gestorAdmin));

    expect($result->statusCode())->toBe(CertificateStatus::REVOKED)
        ->and($result->isRevoked())->toBeTrue()
        ->and($result->is_current)->toBeFalse()
        ->and(WorkflowLog::query()->where('process_id', $issued->id)->where('event_code', 'CERTIFICATE_REVOKED')->value('tenant_organization_id'))->toBe($this->s->gestor->id);
});

test('spec 021 D-CER-04: el ADMINISTRADOR de EcoLink pasa la transición (la policy decide el alcance)', function () {
    $issued = $this->s->certificate($this->s->twoGestors, ['issued']);

    $result = CertificateWorkflowService::transition($issued, $this->s->staff, CertificateStatus::REVOKED, cer21RevokePayload($issued, $this->s->staff));

    expect($result->statusCode())->toBe(CertificateStatus::REVOKED)
        ->and(WorkflowLog::query()->where('process_id', $issued->id)->value('tenant_organization_id'))->toBe($this->s->gestor->id);
});

test('spec 021 R6: una transición no configurada (DRAFT -> REVOKED) responde 422 sin escribir', function () {
    expect(fn () => CertificateWorkflowService::transition($this->draft, $this->s->gestorAdmin, CertificateStatus::REVOKED))
        ->toThrow(ValidationException::class);

    expect($this->draft->fresh()->statusCode())->toBe(CertificateStatus::DRAFT);
});

test('spec 021 R6: transicionar al mismo estado no hace nada', function () {
    $result = CertificateWorkflowService::transition($this->draft, $this->s->gestorAdmin, CertificateStatus::DRAFT);

    expect($result->id)->toBe($this->draft->id)
        ->and(WorkflowLog::query()->where('process_type', 'CERTIFICATE')->exists())->toBeFalse();
});

test('spec 021 R6 (flujo único): un clon del workflow ligado al gestor se ignora', function () {
    $clone = Workflow::query()->create([
        'tenant_organization_id' => $this->s->gestor->id,
        'code' => 'CERTIFICATE_CLON',
        'name' => 'Clon',
        'entity_type' => 'CERTIFICATE',
        'is_system' => false,
        'is_active' => true,
    ]);
    $version = WorkflowVersion::query()->create(['workflow_id' => $clone->id, 'version_number' => 1, 'status' => 'PUBLISHED', 'published_at' => now()]);
    $clone->forceFill(['current_version_id' => $version->id])->save();
    // Spec 029 (Clarification 11): DRAFT -> ISSUED ya no mira roles; el clon se prueba con ISSUED -> REVOKED.
    $transition = WorkflowTransition::query()->create(['workflow_version_id' => $version->id, 'from_status_code' => 'ISSUED', 'to_status_code' => 'REVOKED', 'is_automatic' => false, 'requires_approval' => false]);
    WorkflowTransitionRole::query()->create(['workflow_transition_id' => $transition->id, 'role_id' => Role::query()->where('code', 'OPERACIONES')->value('id')]);
    $issued = $this->s->certificate($this->s->twoGestors, ['issued']);

    expect(CertificateWorkflowService::actorMayRevoke($this->s->gestorOperations))->toBeFalse()
        ->and(fn () => CertificateWorkflowService::transition($issued, $this->s->gestorOperations, CertificateStatus::REVOKED, cer21RevokePayload($issued, $this->s->gestorOperations)))
        ->toThrow(HttpException::class);
});

test('spec 021 R6: actorMayIssue y actorMayRevoke anticipan el motor para la policy', function () {
    expect(CertificateWorkflowService::actorMayIssue($this->s->gestorAdmin))->toBeTrue()
        ->and(CertificateWorkflowService::actorMayIssue($this->s->gestorOperations))->toBeTrue()
        ->and(CertificateWorkflowService::actorMayIssue($this->s->gestorTechnician))->toBeTrue()
        ->and(CertificateWorkflowService::actorMayIssue($this->s->gestorLogistics))->toBeTrue()
        // Spec 029 (Clarification 11): emitir no depende del rol.
        ->and(CertificateWorkflowService::actorMayIssue($this->s->gestorDriver))->toBeTrue()
        ->and(CertificateWorkflowService::actorMayRevoke($this->s->gestorAdmin))->toBeTrue()
        ->and(CertificateWorkflowService::actorMayRevoke($this->s->gestorOperations))->toBeFalse()
        ->and(CertificateWorkflowService::actorMayRevoke($this->s->gestorTechnician))->toBeFalse();
});

test('spec 021 R6: no hay transición "de sistema" para certificados', function () {
    expect(method_exists(CertificateWorkflowService::class, 'transitionAsSystem'))->toBeFalse();
});
