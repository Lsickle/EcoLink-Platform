<?php

use App\Models\Role;
use App\Models\WeightDistributionStatus;
use App\Models\Workflow;
use App\Models\WorkflowLog;
use App\Models\WorkflowServiceBinding;
use App\Models\WorkflowTransition;
use App\Models\WorkflowTransitionRole;
use App\Models\WorkflowVersion;
use App\Services\WeightDistribution\WeightDistributionWorkflowService;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\WeightDistributionScenario;

// Spec 020 (research R2, D-WF-06, T009): DRAFT -> CONFIRMED pasa por el motor
// de workflow. La confirmación del Subgestor valida el rol; la automática
// (`transitionAsSystem`) no, y su WorkflowLog queda con source = system y el
// usuario que la disparó.

beforeEach(function () {
    $this->s = WeightDistributionScenario::make($this);
    $this->distribution = $this->s->distribution();
});

/** @return array<string, mixed> */
function wd20ConfirmPayload(?int $userId): array
{
    return ['confirmed_at' => now(), 'confirmed_by_user_id' => $userId, 'version' => 2];
}

test('spec 020 R2: DRAFT -> CONFIRMED escribe el estado y la confirmación y deja el WorkflowLog', function () {
    $actor = $this->s->subgestorLogistics;

    $result = WeightDistributionWorkflowService::transition($this->distribution, $actor, WeightDistributionStatus::CONFIRMED, wd20ConfirmPayload($actor->id));

    expect($result->statusCode())->toBe('CONFIRMED')
        ->and($result->isConfirmed())->toBeTrue()
        ->and($result->confirmed_by_user_id)->toBe($actor->id)
        ->and($result->version)->toBe(2);

    $log = WorkflowLog::query()->where('process_type', 'WEIGHT_DISTRIBUTION')->where('process_id', $this->distribution->id)->sole();

    expect($log->tenant_organization_id)->toBe($this->s->subgestor->id)
        ->and($log->user_id)->toBe($actor->id)
        ->and($log->previous_status)->toBe('DRAFT')
        ->and($log->new_status)->toBe('CONFIRMED')
        ->and($log->event_code)->toBe('WEIGHT_DISTRIBUTION_CONFIRMED')
        ->and($log->source)->toBe('api');
});

test('spec 020 R2: transitionAsSystem confirma sin revisar el rol y registra source = system con el usuario que la disparó', function () {
    $automatic = $this->s->distribution($this->s->gestorPickupReception(), states: ['automatic']);
    $trigger = $this->s->subgestorDriver;

    $result = WeightDistributionWorkflowService::transitionAsSystem($automatic, $trigger, WeightDistributionStatus::CONFIRMED, wd20ConfirmPayload(null));

    expect($result->statusCode())->toBe('CONFIRMED')
        ->and($result->confirmed_by_user_id)->toBeNull();

    $log = WorkflowLog::query()->where('process_type', 'WEIGHT_DISTRIBUTION')->where('process_id', $automatic->id)->sole();

    expect($log->source)->toBe('system')
        ->and($log->user_id)->toBe($trigger->id)
        ->and($log->tenant_organization_id)->toBe($this->s->receiver->id)
        ->and($log->previous_status)->toBe('DRAFT')
        ->and($log->new_status)->toBe('CONFIRMED');
});

test('spec 020 R2: transitionAsSystem sin usuario disparador deja user_id NULL', function () {
    $automatic = $this->s->distribution($this->s->gestorPickupReception(), states: ['automatic']);

    WeightDistributionWorkflowService::transitionAsSystem($automatic, null, WeightDistributionStatus::CONFIRMED, wd20ConfirmPayload(null));

    expect(WorkflowLog::query()->where('process_type', 'WEIGHT_DISTRIBUTION')->where('process_id', $automatic->id)->sole()->user_id)->toBeNull();
});

test('spec 020 R2: sin la transición configurada responde 422 y no escribe nada, por los dos caminos', function () {
    $base = Workflow::query()->where('entity_type', 'WEIGHT_DISTRIBUTION')->whereNull('tenant_organization_id')->firstOrFail();
    WorkflowTransition::query()->where('workflow_version_id', $base->current_version_id)->delete();
    // H3 (T054): transitionAsSystem solo acepta una AUTOMATIC.
    $automatic = $this->s->distribution($this->s->gestorPickupReception(), states: ['automatic']);

    expect(fn () => WeightDistributionWorkflowService::transition($this->distribution, $this->s->subgestorLogistics, WeightDistributionStatus::CONFIRMED, wd20ConfirmPayload($this->s->subgestorLogistics->id)))
        ->toThrow(ValidationException::class)
        ->and(fn () => WeightDistributionWorkflowService::transitionAsSystem($automatic, null, WeightDistributionStatus::CONFIRMED, wd20ConfirmPayload(null)))
        ->toThrow(ValidationException::class);

    expect($this->distribution->fresh()->statusCode())->toBe('DRAFT')
        ->and($automatic->fresh()->statusCode())->toBe('DRAFT')
        ->and(WorkflowLog::query()->where('process_type', 'WEIGHT_DISTRIBUTION')->count())->toBe(0);
});

test('spec 020 R2: un rol fuera de la transición (CONDUCTOR_AUXILIAR) recibe 403 en transition', function () {
    expect(fn () => WeightDistributionWorkflowService::transition($this->distribution, $this->s->subgestorDriver, WeightDistributionStatus::CONFIRMED, wd20ConfirmPayload($this->s->subgestorDriver->id)))
        ->toThrow(fn (HttpException $exception) => expect($exception->getStatusCode())->toBe(403));

    expect($this->distribution->fresh()->statusCode())->toBe('DRAFT');
});

test('spec 020 R2 (flujo único): un clon de la transportadora creado en BD se ignora; vale el workflow de sistema', function () {
    $base = Workflow::query()->where('code', 'WEIGHT_DISTRIBUTION')->whereNull('tenant_organization_id')->firstOrFail();
    $custom = Workflow::query()->create([
        'tenant_organization_id' => $this->s->subgestor->id, 'code' => $base->code, 'name' => 'Distribución propia',
        'entity_type' => $base->entity_type, 'is_system' => false, 'is_active' => true,
    ]);
    $version = WorkflowVersion::query()->create(['workflow_id' => $custom->id, 'version_number' => 1, 'status' => 'PUBLISHED', 'published_at' => now()]);
    $custom->forceFill(['current_version_id' => $version->id])->save();
    $transition = WorkflowTransition::query()->create([
        'workflow_version_id' => $version->id, 'from_status_code' => 'DRAFT', 'to_status_code' => 'CONFIRMED',
        'is_automatic' => false, 'requires_approval' => false,
    ]);
    WorkflowTransitionRole::query()->create(['workflow_transition_id' => $transition->id, 'role_id' => Role::query()->where('code', 'ADMINISTRADOR')->value('id')]);
    WorkflowServiceBinding::query()->create(['workflow_id' => $custom->id, 'scope_type' => 'organization', 'scope_id' => $this->s->subgestor->id]);

    // El clon deja solo ADMINISTRADOR: si se usara, LOGÍSTICA recibiría 403.
    $result = WeightDistributionWorkflowService::transition($this->distribution, $this->s->subgestorLogistics, WeightDistributionStatus::CONFIRMED, wd20ConfirmPayload($this->s->subgestorLogistics->id));

    expect($result->statusCode())->toBe('CONFIRMED')
        ->and(WeightDistributionWorkflowService::actorMayConfirm($this->s->subgestorOperations, $this->distribution))->toBeTrue();
});

test('spec 020 R2: actorMayConfirm es verdadero para los roles de la transición y falso para los demás', function () {
    foreach ([$this->s->subgestorAdmin, $this->s->subgestorLogistics, $this->s->subgestorOperations] as $actor) {
        expect(WeightDistributionWorkflowService::actorMayConfirm($actor, $this->distribution))->toBeTrue();
    }

    expect(WeightDistributionWorkflowService::actorMayConfirm($this->s->subgestorDriver, $this->distribution))->toBeFalse();
});
