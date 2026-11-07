<?php

use App\Models\Branch;
use App\Models\Organization;
use App\Models\UnloadRequest;
use App\Models\UnloadRequestStatus;
use App\Models\WorkflowLog;
use App\Services\UnloadRequestWorkflowService;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\PlatformOrganizationSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UnloadRequestStatusSeeder;
use Database\Seeders\UnloadRequestWorkflowSeeder;

// Spec 009 (research R3, data-model.md): al pasar a INTERMEDIARY_APPROVED se
// registra quién aprobó el PRIMER paso (Subgestor) en columnas propias;
// `decided_by/at` siguen siendo la decisión FINAL (cita y manifiesto no
// cambian, FR-027).

beforeEach(function () {
    $this->seed(OrganizationStatusSeeder::class);
    $this->seed(PlatformOrganizationSeeder::class);
    $this->seed(RoleSeeder::class);
    $this->seed(PermissionSeeder::class);
    $this->seed(UnloadRequestStatusSeeder::class);
    $this->seed(UnloadRequestWorkflowSeeder::class);

    $this->carrier = Organization::factory()->create();
    $this->gestorBranch = Branch::factory()->create();
});

function uwsRequest(string $statusCode, int $carrierOrganizationId, Branch $receivingBranch): UnloadRequest
{
    return UnloadRequest::factory()->create([
        'tenant_organization_id' => $carrierOrganizationId,
        'carrier_organization_id' => $carrierOrganizationId,
        'receiving_branch_id' => $receivingBranch->id,
        'unload_request_status_id' => UnloadRequestStatus::query()->where('code', $statusCode)->value('id'),
    ]);
}

test('spec 009 R3: SUBMITTED -> INTERMEDIARY_APPROVED llena intermediary_decided_by/at y no decided_by/at', function () {
    $request = uwsRequest('SUBMITTED', $this->carrier->id, $this->gestorBranch);
    $actor = actorWithSeededRoles(['OPERACIONES'], Organization::factory()->create()->id);

    $result = UnloadRequestWorkflowService::transition($request, $actor, 'INTERMEDIARY_APPROVED');

    expect($result->unloadRequestStatus->code)->toBe('INTERMEDIARY_APPROVED')
        ->and($result->intermediary_decided_by)->toBe($actor->id)
        ->and($result->intermediary_decided_at)->not->toBeNull()
        ->and($result->decided_by)->toBeNull()
        ->and($result->decided_at)->toBeNull();

    expect(WorkflowLog::query()->where('process_type', 'UNLOAD_REQUEST')->where('process_id', $request->id)
        ->where('event_code', 'UNLOAD_REQUEST_INTERMEDIARY_APPROVED')->exists())->toBeTrue();
});

test('spec 009 R3: INTERMEDIARY_APPROVED -> APPROVED llena decided_by/at y conserva el primer paso', function () {
    $request = uwsRequest('SUBMITTED', $this->carrier->id, $this->gestorBranch);
    $subgestorActor = actorWithSeededRoles(['OPERACIONES'], Organization::factory()->create()->id);
    $gestorActor = actorWithSeededRoles(['OPERACIONES'], $this->gestorBranch->organization_id);

    UnloadRequestWorkflowService::transition($request, $subgestorActor, 'INTERMEDIARY_APPROVED');
    $result = UnloadRequestWorkflowService::transition($request->fresh(), $gestorActor, 'APPROVED');

    expect($result->unloadRequestStatus->code)->toBe('APPROVED')
        ->and($result->decided_by)->toBe($gestorActor->id)
        ->and($result->decided_at)->not->toBeNull()
        ->and($result->intermediary_decided_by)->toBe($subgestorActor->id);
});

test('spec 009 R3: INTERMEDIARY_APPROVED -> REJECTED llena decided_by/at', function () {
    $request = uwsRequest('INTERMEDIARY_APPROVED', $this->carrier->id, $this->gestorBranch);
    $gestorActor = actorWithSeededRoles(['OPERACIONES'], $this->gestorBranch->organization_id);

    $result = UnloadRequestWorkflowService::transition($request, $gestorActor, 'REJECTED');

    expect($result->unloadRequestStatus->code)->toBe('REJECTED')
        ->and($result->decided_by)->toBe($gestorActor->id)
        ->and($result->intermediary_decided_by)->toBeNull();
});

test('spec 009: SUBMITTED -> APPROVED sigue llenando decided_by/at como hoy (un paso)', function () {
    $request = uwsRequest('SUBMITTED', $this->carrier->id, $this->gestorBranch);
    $actor = actorWithSeededRoles(['OPERACIONES'], $this->gestorBranch->organization_id);

    $result = UnloadRequestWorkflowService::transition($request, $actor, 'APPROVED');

    expect($result->decided_by)->toBe($actor->id)
        ->and($result->intermediary_decided_by)->toBeNull()
        ->and($result->intermediary_decided_at)->toBeNull();
});

dataset('transiciones con solo ADMINISTRADOR (R4)', [
    'enviar' => ['DRAFT', 'SUBMITTED'],
    'aprobar en un paso' => ['SUBMITTED', 'APPROVED'],
    'rechazar' => ['SUBMITTED', 'REJECTED'],
    'aprobar el primer paso' => ['SUBMITTED', 'INTERMEDIARY_APPROVED'],
    'confirmar el segundo paso' => ['INTERMEDIARY_APPROVED', 'APPROVED'],
    'rechazar el segundo paso' => ['INTERMEDIARY_APPROVED', 'REJECTED'],
]);

test('spec 009 R4: un usuario con solo ADMINISTRADOR pasa el motor en todas las transiciones', function (string $from, string $to) {
    $request = uwsRequest($from, $this->carrier->id, $this->gestorBranch);
    $actor = actorWithSeededRoles(['ADMINISTRADOR'], $this->carrier->id);

    $result = UnloadRequestWorkflowService::transition($request, $actor, $to);

    expect($result->unloadRequestStatus->code)->toBe($to);
})->with('transiciones con solo ADMINISTRADOR (R4)');

test('spec 009 R4: un rol ajeno al workflow sigue recibiendo 403 del motor', function () {
    $request = uwsRequest('SUBMITTED', $this->carrier->id, $this->gestorBranch);
    $actor = actorWithSeededRoles(['TECNICO_AMBIENTAL'], $this->gestorBranch->organization_id);

    UnloadRequestWorkflowService::transition($request, $actor, 'INTERMEDIARY_APPROVED');
})->throws(\Symfony\Component\HttpKernel\Exception\HttpException::class);
