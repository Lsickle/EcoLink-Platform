<?php

use App\Models\Organization;
use App\Models\SecurityLog;
use App\Models\Waste;
use App\Models\WasteTreatmentApproval;
use App\Models\WasteType;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PlatformOrganizationSeeder;
use Database\Seeders\RespelStatusSeeder;

// Spec 008 (FR-015, FR-016, T030): los residuos Clasificados que esperaban
// "Aprobar Residuo" en una evaluación directa con la técnica aprobada pasan a
// Aprobado. Los de cadena con Subgestor siguen esperando su aprobación técnica.

beforeEach(function () {
    $this->seed(OrganizationStatusSeeder::class);
    $this->seed(PlatformOrganizationSeeder::class);
    $this->seed(RespelStatusSeeder::class);
});

function classifiedWasteWith(array $approvalAttributes, string $status = Waste::STATUS_CLASSIFIED): Waste
{
    $waste = Waste::factory()->create(['status' => $status]);
    WasteTreatmentApproval::factory()->create(['waste_id' => $waste->id, ...$approvalAttributes]);

    return $waste;
}

test('spec 008 FR-016: pasa a Aprobado los Clasificados de evaluación directa técnicamente aprobada y lo registra', function () {
    $direct = classifiedWasteWith(['technical_status' => 'APPROVED']);

    $this->artisan('wastes:approve-pending-classified')->assertExitCode(0);

    expect($direct->fresh()->status)->toBe(Waste::STATUS_APPROVED);

    $log = SecurityLog::query()->where('event_type', 'WASTE_APPROVED')->sole();
    expect($log->description)->toContain('paso final retirado (spec 008)')
        ->and($log->metadata['waste_id'] ?? null)->toBe($direct->id);
});

test('spec 008 FR-016: deja intactos los de cadena, los APR, los pendientes, los inactivos y los preaprobados de referencia', function () {
    $chain = classifiedWasteWith(['technical_status' => 'APPROVED', 'forwarded_by_organization_id' => Organization::factory()->create()->id]);
    $approved = classifiedWasteWith(['technical_status' => 'APPROVED'], Waste::STATUS_APPROVED);
    $pending = classifiedWasteWith(['technical_status' => 'PENDING']);
    $inactive = classifiedWasteWith(['technical_status' => 'APPROVED', 'is_active' => false]);
    $reference = classifiedWasteWith(['technical_status' => 'APPROVED']);
    $reference->forceFill(['waste_type_id' => WasteType::factory()->create(['code' => 'PREAPPROVED'])->id])->save();

    $this->artisan('wastes:approve-pending-classified')->assertExitCode(0);

    expect($chain->fresh()->status)->toBe(Waste::STATUS_CLASSIFIED)
        ->and($approved->fresh()->status)->toBe(Waste::STATUS_APPROVED)
        ->and($pending->fresh()->status)->toBe(Waste::STATUS_CLASSIFIED)
        ->and($inactive->fresh()->status)->toBe(Waste::STATUS_CLASSIFIED)
        ->and($reference->fresh()->status)->toBe(Waste::STATUS_CLASSIFIED)
        ->and(SecurityLog::query()->where('event_type', 'WASTE_APPROVED')->count())->toBe(0);
});

test('spec 008 FR-016: es idempotente', function () {
    $direct = classifiedWasteWith(['technical_status' => 'APPROVED']);

    $this->artisan('wastes:approve-pending-classified')->assertExitCode(0);
    $this->artisan('wastes:approve-pending-classified')->assertExitCode(0);

    expect($direct->fresh()->status)->toBe(Waste::STATUS_APPROVED)
        ->and(SecurityLog::query()->where('event_type', 'WASTE_APPROVED')->count())->toBe(1);
});

test('spec 008 FR-016: --dry-run lista lo que haría sin cambiar nada', function () {
    $direct = classifiedWasteWith(['technical_status' => 'APPROVED']);

    $this->artisan('wastes:approve-pending-classified', ['--dry-run' => true])
        ->expectsOutputToContain("#{$direct->id}")
        ->assertExitCode(0);

    expect($direct->fresh()->status)->toBe(Waste::STATUS_CLASSIFIED)
        ->and(SecurityLog::query()->where('event_type', 'WASTE_APPROVED')->count())->toBe(0);
});

// Decisión del usuario (2026-11-06, decisión 4 de la spec 008): el registro
// delegado cuenta como las dos aprobaciones técnicas, así que un Clasificado
// con una delegada vigente también pasa a Aprobado.
test('spec 008 FR-005/FR-016: también pasa a Aprobado los Clasificados con una evaluación delegada técnicamente completa', function () {
    $delegated = classifiedWasteWith(['technical_status' => 'APPROVED', 'delegated_by_organization_id' => Organization::factory()->create()->id]);

    $this->artisan('wastes:approve-pending-classified')->assertExitCode(0);

    expect($delegated->fresh()->status)->toBe(Waste::STATUS_APPROVED)
        ->and(SecurityLog::query()->where('event_type', 'WASTE_APPROVED')->sole()->metadata['waste_id'] ?? null)->toBe($delegated->id);
});

test('spec 008 FR-016: una delegada con la técnica del intermediario no aprobada sigue fuera', function () {
    $delegated = classifiedWasteWith(['technical_status' => 'APPROVED', 'delegated_by_organization_id' => Organization::factory()->create()->id]);
    $delegated->treatmentApprovals()->first()->forceFill(['intermediary_technical_status' => 'PENDING'])->save();

    $this->artisan('wastes:approve-pending-classified')->assertExitCode(0);

    expect($delegated->fresh()->status)->toBe(Waste::STATUS_CLASSIFIED);
});
