<?php

use App\Models\Organization;
use App\Models\Waste;
use App\Models\WasteTreatmentApproval;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PlatformOrganizationSeeder;
use Database\Seeders\RespelStatusSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Spec 008 (research R1, R5; data-model.md): aprobación técnica y registro
// comercial del Subgestor como columnas `intermediary_*` de la evaluación.
// Mismo patrón que `NormalizeOrganizationsTaxIdTest`: RefreshDatabase corre la
// migración sin datos, así que el backfill se prueba con `down()` + `up()`.

beforeEach(function () {
    $this->seed(OrganizationStatusSeeder::class);
    $this->seed(PlatformOrganizationSeeder::class);
    $this->seed(RespelStatusSeeder::class);
});

function intermediaryReviewsMigration(): object
{
    return require base_path('database/migrations/2026_11_07_000001_add_intermediary_reviews_to_waste_treatment_approvals.php');
}

function respelCodeOf(?int $id): ?string
{
    return WasteTreatmentApproval::respelStatusCodeForId($id);
}

test('spec 008 R1: existen las columnas intermediary_* de data-model.md', function () {
    expect(Schema::hasColumns('waste_treatment_approvals', [
        'intermediary_technical_status_id', 'intermediary_technical_approved_at',
        'intermediary_technical_approved_by', 'intermediary_technical_notes',
        'intermediary_commercial_status_id', 'intermediary_commercial_approved_at',
        'intermediary_commercial_approved_by', 'intermediary_unit_price',
        'intermediary_currency', 'intermediary_billing_unit', 'intermediary_commercial_notes',
    ]))->toBeTrue();
});

test('spec 008 R1: la CHECK rechaza estados intermediary_* en una evaluación directa', function () {
    $approval = WasteTreatmentApproval::factory()->create();

    expect(fn () => DB::transaction(fn () => DB::table('waste_treatment_approvals')->where('id', $approval->id)->update([
        'intermediary_technical_status_id' => WasteTreatmentApproval::respelStatusIdForCode('TECH_PENDING'),
    ])))->toThrow(QueryException::class);

    expect(fn () => DB::transaction(fn () => DB::table('waste_treatment_approvals')->where('id', $approval->id)->update([
        'intermediary_commercial_status_id' => WasteTreatmentApproval::respelStatusIdForCode('COM_DRAFT'),
    ])))->toThrow(QueryException::class);
});

test('spec 008 R1: la CHECK rechaza una evaluación con intermediario sin estados intermediary_*', function () {
    $approval = WasteTreatmentApproval::factory()->create();

    expect(fn () => DB::transaction(fn () => DB::table('waste_treatment_approvals')->where('id', $approval->id)->update([
        'forwarded_by_organization_id' => Organization::factory()->create()->id,
    ])))->toThrow(QueryException::class);
});

test('spec 008 R5: el backfill fija la técnica y la comercial del intermediario según el caso', function () {
    $migration = intermediaryReviewsMigration();

    $direct = WasteTreatmentApproval::factory()->create(['technical_status' => 'APPROVED']);
    $delegated = WasteTreatmentApproval::factory()->create(['technical_status' => 'APPROVED', 'technical_approved_at' => now()->subDay()]);
    $forwardedApproved = WasteTreatmentApproval::factory()->create([
        'technical_status' => 'APPROVED',
        'waste_id' => Waste::factory()->create(['status' => Waste::STATUS_APPROVED])->id,
    ]);
    $forwardedClassified = WasteTreatmentApproval::factory()->create([
        'technical_status' => 'APPROVED',
        'waste_id' => Waste::factory()->create(['status' => Waste::STATUS_CLASSIFIED])->id,
    ]);
    // T031 M1: residuo APR por OTRA evaluación; esta fila no tiene la técnica
    // aprobada o no está vigente, así que su técnica intermediaria es PENDING.
    $approvedWaste = Waste::factory()->create(['status' => Waste::STATUS_APPROVED]);
    $forwardedPendingOnApprovedWaste = WasteTreatmentApproval::factory()->create(['technical_status' => 'PENDING', 'waste_id' => $approvedWaste->id]);
    $forwardedInactiveOnApprovedWaste = WasteTreatmentApproval::factory()->create(['technical_status' => 'APPROVED', 'is_active' => false, 'waste_id' => $approvedWaste->id]);

    $migration->down();

    $subgestor = Organization::factory()->create();
    DB::table('waste_treatment_approvals')->where('id', $delegated->id)->update(['delegated_by_organization_id' => $subgestor->id]);
    DB::table('waste_treatment_approvals')
        ->whereIn('id', [$forwardedApproved->id, $forwardedClassified->id, $forwardedPendingOnApprovedWaste->id, $forwardedInactiveOnApprovedWaste->id])
        ->update(['forwarded_by_organization_id' => $subgestor->id]);

    $migration->up();

    $row = fn (WasteTreatmentApproval $approval) => DB::table('waste_treatment_approvals')->where('id', $approval->id)->first();

    expect(respelCodeOf($row($direct)->intermediary_technical_status_id))->toBeNull()
        ->and(respelCodeOf($row($direct)->intermediary_commercial_status_id))->toBeNull()
        ->and(respelCodeOf($row($delegated)->intermediary_technical_status_id))->toBe('TECH_APPROVED')
        ->and($row($delegated)->intermediary_technical_approved_at)->not->toBeNull()
        ->and(respelCodeOf($row($forwardedApproved)->intermediary_technical_status_id))->toBe('TECH_APPROVED')
        ->and(respelCodeOf($row($forwardedClassified)->intermediary_technical_status_id))->toBe('TECH_PENDING')
        ->and(respelCodeOf($row($forwardedPendingOnApprovedWaste)->intermediary_technical_status_id))->toBe('TECH_PENDING')
        ->and(respelCodeOf($row($forwardedInactiveOnApprovedWaste)->intermediary_technical_status_id))->toBe('TECH_PENDING');

    $withIntermediary = [$delegated, $forwardedApproved, $forwardedClassified, $forwardedPendingOnApprovedWaste, $forwardedInactiveOnApprovedWaste];

    foreach ($withIntermediary as $approval) {
        expect(respelCodeOf($row($approval)->intermediary_commercial_status_id))->toBe('COM_DRAFT')
            // T031 M1: trazabilidad de las filas que fabricó el backfill.
            ->and(json_decode($row($approval)->metadata, true)['backfilled_by'] ?? null)->toBe('spec008');
    }

    expect(json_decode($row($direct)->metadata ?? '{}', true)['backfilled_by'] ?? null)->toBeNull();
});

test('T031 B4: la CHECK rechaza términos, notas o aprobadores del intermediario en una evaluación directa', function (string $column, mixed $value) {
    $approval = WasteTreatmentApproval::factory()->create();
    $value = $value === 'user' ? \App\Models\User::factory()->create()->id : $value;

    expect(fn () => DB::transaction(fn () => DB::table('waste_treatment_approvals')->where('id', $approval->id)->update([$column => $value])))
        ->toThrow(QueryException::class);
})->with([
    ['intermediary_unit_price', 10],
    ['intermediary_commercial_notes', 'x'],
    ['intermediary_technical_notes', 'x'],
    ['intermediary_technical_approved_by', 'user'],
    ['intermediary_commercial_approved_by', 'user'],
]);
