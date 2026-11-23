<?php

use App\Models\Conciliation;
use App\Models\ConciliationStatus;
use App\Models\Role;
use App\Models\Workflow;
use App\Models\WorkflowLog;
use App\Models\WorkflowServiceBinding;
use App\Models\WorkflowTransition;
use App\Models\WorkflowTransitionRole;
use App\Models\WorkflowVersion;
use App\Services\ConciliationWorkflowService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\ConciliationScenario;

// Spec 019 (research R2, D-WF-06, T008): la transición OPEN -> AGREED pasa por
// el motor de workflow, escribe el estado y el acuerdo en una sola escritura y
// deja su WorkflowLog con el tenant de la transportadora.

beforeEach(function () {
    $this->c = ConciliationScenario::make($this);
    $this->conciliation = $this->c->conciliation($this->c->outOfToleranceGroup);
});

/** @return array<string, mixed> */
function c19AgreedPayload(ConciliationScenario $c): array
{
    return [
        'agreed_quantity_kg' => '95.000',
        'agreed_at' => now(),
        'agreed_by_user_id' => $c->receiverLogistics->id,
        'agreed_by_organization_id' => $c->receiver->id,
        'awaiting_organization_id' => null,
        'version' => 2,
    ];
}

/**
 * Workflow propio de `$organizationId` (patrón de `WorkflowController::clone()`):
 * copia la transición del base con `$roleCodes`, o sin transiciones.
 *
 * @param  list<string>|null  $roleCodes  null = sin la transición OPEN -> AGREED
 */
function c19CustomWorkflow(int $organizationId, ?array $roleCodes): Workflow
{
    $base = Workflow::query()->where('code', 'CONCILIATION')->whereNull('tenant_organization_id')->firstOrFail();
    $custom = Workflow::query()->create([
        'tenant_organization_id' => $organizationId, 'code' => $base->code, 'name' => 'Conciliación propia',
        'entity_type' => $base->entity_type, 'is_system' => false, 'is_active' => true,
    ]);
    $version = WorkflowVersion::query()->create(['workflow_id' => $custom->id, 'version_number' => 1, 'status' => 'PUBLISHED', 'published_at' => now()]);
    $custom->forceFill(['current_version_id' => $version->id])->save();

    if ($roleCodes !== null) {
        $transition = WorkflowTransition::query()->create([
            'workflow_version_id' => $version->id, 'from_status_code' => 'OPEN', 'to_status_code' => 'AGREED',
            'is_automatic' => false, 'requires_approval' => false,
        ]);

        foreach (Role::query()->whereIn('code', $roleCodes)->pluck('id') as $roleId) {
            WorkflowTransitionRole::query()->create(['workflow_transition_id' => $transition->id, 'role_id' => $roleId]);
        }
    }

    WorkflowServiceBinding::query()->create(['workflow_id' => $custom->id, 'scope_type' => 'organization', 'scope_id' => $organizationId]);

    return $custom;
}

test('spec 019 R2: OPEN -> AGREED escribe el estado y el acuerdo en una sola escritura y deja el WorkflowLog', function () {
    $result = ConciliationWorkflowService::transition($this->conciliation, $this->c->receiverLogistics, ConciliationStatus::AGREED, c19AgreedPayload($this->c));

    expect($result->statusCode())->toBe('AGREED')
        ->and($result->isAgreed())->toBeTrue()
        ->and($result->agreed_quantity_kg)->toBe('95.000')
        ->and($result->awaiting_organization_id)->toBeNull()
        ->and($result->version)->toBe(2);

    $log = WorkflowLog::query()->where('process_type', 'CONCILIATION')->where('process_id', $this->conciliation->id)->sole();

    expect($log->tenant_organization_id)->toBe($this->c->carrier->id)
        ->and($log->user_id)->toBe($this->c->receiverLogistics->id)
        ->and($log->previous_status)->toBe('OPEN')
        ->and($log->new_status)->toBe('AGREED')
        ->and($log->event_code)->toBe('CONCILIATION_AGREED');
});

test('spec 019 R2: una sola parte se inserta OPEN y se acuerda por el motor en la misma transacción', function () {
    $single = Conciliation::factory()->create([
        'unload_reception_group_id' => $this->c->sameOrganizationGroup()->id,
        'mode' => Conciliation::MODE_SINGLE_PARTY,
        'opened_by_user_id' => $this->c->carrierLogistics->id,
        'opened_by_organization_id' => $this->c->carrier->id,
    ]);

    $result = DB::transaction(fn () => ConciliationWorkflowService::transition($single, $this->c->carrierLogistics, ConciliationStatus::AGREED, [
        ...c19AgreedPayload($this->c), 'agreed_by_user_id' => $this->c->carrierLogistics->id, 'agreed_by_organization_id' => $this->c->carrier->id,
    ]));

    expect($result->statusCode())->toBe('AGREED')
        ->and(WorkflowLog::query()->where('process_type', 'CONCILIATION')->where('process_id', $single->id)->count())->toBe(1);
});

test('spec 019 R2: sin la transición configurada en el workflow de sistema responde 422 y no escribe nada', function () {
    $base = Workflow::query()->where('entity_type', 'CONCILIATION')->whereNull('tenant_organization_id')->firstOrFail();
    WorkflowTransition::query()->where('workflow_version_id', $base->current_version_id)->delete();

    expect(fn () => ConciliationWorkflowService::transition($this->conciliation, $this->c->receiverLogistics, ConciliationStatus::AGREED, c19AgreedPayload($this->c)))
        ->toThrow(ValidationException::class);

    expect($this->conciliation->fresh()->statusCode())->toBe('OPEN')
        ->and(WorkflowLog::query()->where('process_type', 'CONCILIATION')->count())->toBe(0);
});

test('spec 019 R2 (H1, flujo único): un clon de la transportadora creado en BD se ignora; vale el workflow de sistema', function () {
    // El clon quita LOGÍSTICA de la transición: si se usara, LOGÍSTICA recibiría 403.
    c19CustomWorkflow($this->c->carrier->id, roleCodes: ['ADMINISTRADOR']);

    $result = ConciliationWorkflowService::transition($this->conciliation, $this->c->receiverLogistics, ConciliationStatus::AGREED, c19AgreedPayload($this->c));

    expect($result->statusCode())->toBe('AGREED');
});

test('spec 019 R2 (H1, flujo único): un clon sin transiciones (de la transportadora o la receptora) se ignora', function () {
    c19CustomWorkflow($this->c->carrier->id, roleCodes: null);
    c19CustomWorkflow($this->c->receiver->id, roleCodes: null);

    $result = ConciliationWorkflowService::transition($this->conciliation, $this->c->receiverLogistics, ConciliationStatus::AGREED, c19AgreedPayload($this->c));

    expect($result->statusCode())->toBe('AGREED');
});

test('spec 019 R2: un rol fuera de la transición (CONDUCTOR_AUXILIAR) recibe 403', function () {
    expect(fn () => ConciliationWorkflowService::transition($this->conciliation, $this->c->receiverDriver, ConciliationStatus::AGREED, c19AgreedPayload($this->c)))
        ->toThrow(HttpException::class);
});
