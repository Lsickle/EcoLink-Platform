<?php

use App\Models\Organization;
use App\Models\SecurityLog;
use App\Models\User;
use App\Models\Waste;
use App\Models\WasteTreatmentApproval;
use App\Services\WasteEvaluationStatusService;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PlatformOrganizationSeeder;
use Database\Seeders\RespelStatusSeeder;

// Spec 008 (T005, research R2): solo lo técnico decide el estado del residuo.
//
// | Técnica del Gestor | Técnica del Subgestor | Residuo           |
// |--------------------|-----------------------|-------------------|
// | APPROVED           | no aplica (directa)   | APR               |
// | APPROVED           | PENDING               | CLS               |
// | APPROVED           | APPROVED              | APR               |
// | REJECTED, o Subgestor REJECTED             | DEC si está ocioso |

beforeEach(function () {
    $this->seed(OrganizationStatusSeeder::class);
    $this->seed(PlatformOrganizationSeeder::class);
    $this->seed(RespelStatusSeeder::class);
});

/**
 * @param  array<string, mixed>  $attributes
 */
function statusServiceApproval(string $wasteStatus, array $attributes = []): WasteTreatmentApproval
{
    $waste = Waste::factory()->create(['status' => $wasteStatus]);

    return WasteTreatmentApproval::factory()->create(['waste_id' => $waste->id, ...$attributes])->fresh();
}

function syncAfterTechnical(WasteTreatmentApproval $approval): void
{
    app(WasteEvaluationStatusService::class)->syncAfterTechnicalChange(request(), User::factory()->create(), $approval);
}

test('spec 008 FR-001: directa con la técnica del Gestor aprobada deja el residuo Aprobado', function () {
    $approval = statusServiceApproval(Waste::STATUS_IN_REVIEW, ['technical_status' => 'APPROVED']);

    syncAfterTechnical($approval);

    expect($approval->waste->fresh()->status)->toBe(Waste::STATUS_APPROVED)
        ->and(SecurityLog::query()->where('event_type', 'WASTE_APPROVED')->exists())->toBeTrue();
});

test('spec 008 FR-002: en cadena, la técnica del Gestor deja Clasificado y la del Subgestor Aprobado', function () {
    $approval = statusServiceApproval(Waste::STATUS_IN_REVIEW, [
        'technical_status' => 'APPROVED',
        'forwarded_by_organization_id' => Organization::factory()->create()->id,
    ]);

    syncAfterTechnical($approval);
    expect($approval->waste->fresh()->status)->toBe(Waste::STATUS_CLASSIFIED);

    $approval->forceFill(['intermediary_technical_status' => 'APPROVED'])->save();
    syncAfterTechnical($approval->fresh());
    expect($approval->waste->fresh()->status)->toBe(Waste::STATUS_APPROVED);
});

test('spec 008 FR-004: el rechazo del Subgestor devuelve el residuo a Declarado si no queda trabajo activo', function () {
    $approval = statusServiceApproval(Waste::STATUS_CLASSIFIED, [
        'technical_status' => 'APPROVED',
        'forwarded_by_organization_id' => Organization::factory()->create()->id,
    ]);
    $approval->forceFill(['intermediary_technical_status' => 'REJECTED'])->save();

    syncAfterTechnical($approval->fresh());

    expect($approval->waste->fresh()->status)->toBe(Waste::STATUS_DECLARED);
});

test('spec 008 FR-004: el rechazo del Gestor no devuelve a Declarado si otra evaluación sigue activa', function () {
    $approval = statusServiceApproval(Waste::STATUS_IN_REVIEW, ['technical_status' => 'REJECTED']);
    WasteTreatmentApproval::factory()->create(['waste_id' => $approval->waste_id, 'technical_status' => 'PENDING']);

    syncAfterTechnical($approval);

    expect($approval->waste->fresh()->status)->toBe(Waste::STATUS_IN_REVIEW);
});

test('spec 008 R3: una cadena con la técnica del Gestor rechazada no cuenta como trabajo activo', function () {
    $approval = statusServiceApproval(Waste::STATUS_IN_REVIEW, [
        'technical_status' => 'REJECTED',
        'forwarded_by_organization_id' => Organization::factory()->create()->id,
    ]);

    expect(app(WasteEvaluationStatusService::class)->hasActiveEvaluationWork($approval->waste))->toBeFalse();
});

test('spec 008 R3: una cadena con la técnica del Subgestor pendiente sí cuenta como trabajo activo', function () {
    $approval = statusServiceApproval(Waste::STATUS_CLASSIFIED, [
        'technical_status' => 'APPROVED',
        'forwarded_by_organization_id' => Organization::factory()->create()->id,
    ]);

    expect(app(WasteEvaluationStatusService::class)->hasActiveEvaluationWork($approval->waste))->toBeTrue();
});

test('spec 008 R2: APR nunca se alcanza desde Suspendido ni desde Borrador', function (string $status) {
    $approval = statusServiceApproval($status, ['technical_status' => 'APPROVED']);

    syncAfterTechnical($approval);

    expect($approval->waste->fresh()->status)->toBe($status);
})->with([Waste::STATUS_SUSPENDED, Waste::STATUS_DRAFT]);

test('spec 008 R2: transitionWaste ya no deja entrar a APR desde Suspendido', function () {
    $waste = Waste::factory()->create(['status' => Waste::STATUS_SUSPENDED]);

    $changed = app(WasteEvaluationStatusService::class)->transitionWaste(
        request(), User::factory()->create(), $waste, Waste::STATUS_APPROVED, 'WASTE_APPROVED', 'x',
    );

    expect($changed)->toBeFalse()->and($waste->fresh()->status)->toBe(Waste::STATUS_SUSPENDED);
});

test('spec 008 FR-010: un residuo ya Aprobado no cambia aunque su evaluación quede rechazada', function () {
    $approval = statusServiceApproval(Waste::STATUS_APPROVED, ['technical_status' => 'REJECTED']);

    syncAfterTechnical($approval);

    expect($approval->waste->fresh()->status)->toBe(Waste::STATUS_APPROVED);
});

test('T031 B5: el evento de Clasificado en una cadena no revela que hay un Gestor detrás', function () {
    $approval = statusServiceApproval(Waste::STATUS_IN_REVIEW, [
        'technical_status' => 'APPROVED',
        'forwarded_by_organization_id' => Organization::factory()->create()->id,
    ]);

    syncAfterTechnical($approval);

    expect(SecurityLog::query()->where('event_type', 'WASTE_CLASSIFIED')->sole()->description)
        ->toBe('Residuo clasificado: falta la aprobación técnica del Subgestor.');
});
