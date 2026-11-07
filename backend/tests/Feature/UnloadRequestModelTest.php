<?php

use App\Models\Branch;
use App\Models\Organization;
use App\Models\UnloadRequest;
use App\Models\UnloadRequestStatus;
use App\Models\User;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PlatformOrganizationSeeder;
use Database\Seeders\UnloadRequestStatusSeeder;

// Spec 009 (research R2/R14, data-model.md "Derivados"): quién decide cada
// paso y quién ve la solicitud, derivados de `target_organization_id` y de la
// organización dueña de la sede receptora. Nada de esto se guarda.

beforeEach(function () {
    $this->seed(OrganizationStatusSeeder::class);
    $this->seed(PlatformOrganizationSeeder::class);
    $this->seed(UnloadRequestStatusSeeder::class);

    $this->carrier = Organization::factory()->create();
    $this->subgestor = Organization::factory()->create();
    $this->gestor = Organization::factory()->create();
    $this->subgestorBranch = Branch::factory()->create(['organization_id' => $this->subgestor->id]);
    $this->gestorBranch = Branch::factory()->create(['organization_id' => $this->gestor->id]);
});

function umRequest(string $statusCode, ?int $targetOrganizationId, Branch $receivingBranch, ?int $carrierOrganizationId = null): UnloadRequest
{
    $request = UnloadRequest::factory()->create([
        'tenant_organization_id' => $carrierOrganizationId ?? $receivingBranch->organization_id,
        'carrier_organization_id' => $carrierOrganizationId,
        'receiving_branch_id' => $receivingBranch->id,
        'unload_request_status_id' => UnloadRequestStatus::query()->where('code', $statusCode)->value('id'),
    ]);

    $request->forceFill(['target_organization_id' => $targetOrganizationId])->save();

    return $request->fresh();
}

test('spec 009 R2: requiresIntermediaryApproval es falso sin destinatario (solicitud automática, FR-026)', function () {
    $request = umRequest('SUBMITTED', null, $this->gestorBranch, $this->carrier->id);

    expect($request->requiresIntermediaryApproval())->toBeFalse();
});

test('spec 009 R2: requiresIntermediaryApproval es falso si el destinatario es dueño de la sede receptora (FR-019)', function () {
    $request = umRequest('SUBMITTED', $this->gestor->id, $this->gestorBranch, $this->carrier->id);

    expect($request->requiresIntermediaryApproval())->toBeFalse();
});

test('spec 009 R2: requiresIntermediaryApproval es verdadero si el destinatario no es dueño de la sede receptora (FR-020)', function () {
    $request = umRequest('SUBMITTED', $this->subgestor->id, $this->gestorBranch, $this->carrier->id);

    expect($request->requiresIntermediaryApproval())->toBeTrue();
});

test('spec 009 (T007): target_organization_id está en fillable para la creación manual', function () {
    $request = new UnloadRequest(['target_organization_id' => $this->subgestor->id]);

    expect($request->target_organization_id)->toBe($this->subgestor->id);
});

dataset('decisor pendiente por estado', [
    'Borrador, un paso' => ['DRAFT', false, null],
    'Borrador, dos pasos' => ['DRAFT', true, null],
    'Enviada, un paso: la receptora' => ['SUBMITTED', false, 'receiving'],
    'Enviada, dos pasos: el destinatario (Subgestor)' => ['SUBMITTED', true, 'target'],
    'Pendiente del Gestor: la receptora' => ['INTERMEDIARY_APPROVED', true, 'receiving'],
    'Aprobada: nadie' => ['APPROVED', true, null],
    'Rechazada: nadie' => ['REJECTED', false, null],
]);

test('spec 009 (data-model.md): pendingDeciderOrganizationId según el estado y los pasos', function (string $status, bool $twoSteps, ?string $expected) {
    $receivingBranch = $twoSteps ? $this->gestorBranch : $this->subgestorBranch;
    $request = umRequest($status, $this->subgestor->id, $receivingBranch, $this->carrier->id);

    $expectedId = match ($expected) {
        'receiving' => $receivingBranch->organization_id,
        'target' => $this->subgestor->id,
        default => null,
    };

    expect($request->pendingDeciderOrganizationId())->toBe($expectedId);
})->with('decisor pendiente por estado');

test('spec 009: pendingDeciderOrganizationId en una solicitud automática Enviada es la receptora (FR-026)', function () {
    $request = umRequest('SUBMITTED', null, $this->gestorBranch, $this->gestor->id);

    expect($request->pendingDeciderOrganizationId())->toBe($this->gestor->id);
});

test('spec 009: pending_decider_organization_id se puede agregar a la serialización', function () {
    $request = umRequest('SUBMITTED', $this->subgestor->id, $this->gestorBranch, $this->carrier->id);

    expect($request->append('pending_decider_organization_id')->toArray())
        ->toHaveKey('pending_decider_organization_id', $this->subgestor->id);
});

// FR-026/FR-027: las respuestas de otros módulos que serializan una solicitud
// no cambian de forma.
test('spec 009: pending_decider_organization_id no se agrega por defecto', function () {
    $request = umRequest('SUBMITTED', $this->subgestor->id, $this->gestorBranch, $this->carrier->id);

    expect($request->toArray())->not->toHaveKey('pending_decider_organization_id');
});

test('spec 009 R14: isAccessibleBy incluye al destinatario', function () {
    $request = umRequest('SUBMITTED', $this->subgestor->id, $this->gestorBranch, $this->carrier->id);
    $subgestorUser = User::factory()->create(['tenant_organization_id' => $this->subgestor->id]);

    expect($request->isAccessibleBy($subgestorUser))->toBeTrue();
});

test('spec 009 R14: isAccessibleBy sigue incluyendo al transportador y a la receptora, y excluye a un tercero', function () {
    $request = umRequest('SUBMITTED', $this->subgestor->id, $this->gestorBranch, $this->carrier->id);

    $carrierUser = User::factory()->create(['tenant_organization_id' => $this->carrier->id]);
    $gestorUser = User::factory()->create(['tenant_organization_id' => $this->gestor->id]);
    $outsider = User::factory()->create(['tenant_organization_id' => Organization::factory()->create()->id]);

    expect($request->isAccessibleBy($carrierUser))->toBeTrue()
        ->and($request->isAccessibleBy($gestorUser))->toBeTrue()
        ->and($request->isAccessibleBy($outsider))->toBeFalse();
});

// Mismo hallazgo ALTO del 2026-07-20 (ver `UnloadRequestController::index`):
// NULL === NULL no puede abrir el acceso por el destinatario.
test('spec 009 R14: un actor sin tenant no accede a una solicitud sin destinatario ni transportador', function () {
    $request = umRequest('SUBMITTED', null, $this->gestorBranch);
    $request->forceFill(['carrier_organization_id' => null])->save();
    $tenantless = User::factory()->create(['tenant_organization_id' => null]);

    expect($request->fresh()->isAccessibleBy($tenantless))->toBeFalse();
});

test('spec 009: relaciones targetOrganization e intermediaryDecidedBy', function () {
    $request = umRequest('INTERMEDIARY_APPROVED', $this->subgestor->id, $this->gestorBranch, $this->carrier->id);
    $user = User::factory()->create();
    $request->forceFill(['intermediary_decided_by' => $user->id, 'intermediary_decided_at' => now()])->save();

    $request = $request->fresh(['targetOrganization', 'intermediaryDecidedBy']);

    expect($request->targetOrganization->id)->toBe($this->subgestor->id)
        ->and($request->intermediaryDecidedBy->id)->toBe($user->id)
        ->and($request->intermediary_decided_at)->toBeInstanceOf(\Carbon\CarbonInterface::class);
});
