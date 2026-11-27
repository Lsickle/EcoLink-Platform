<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\BranchTreatment;
use App\Models\Organization;
use App\Models\TreatmentExecutionStatus;
use App\Models\User;
use App\Models\WasteTreatmentExecution;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Spec 025 (T004): tratamiento EN PROCESO (Clarification 4) de una
 * habilitación (`forBranchTreatment()`), iniciado ayer. Estados
 * `finalized()` y `cancelled()` en el INSERT (los triggers congelan el
 * UPDATE). El estado se busca por código; si no está sembrado
 * (`TreatmentExecutionStatusSeeder`), se crea.
 *
 * @extends Factory<WasteTreatmentExecution>
 */
class WasteTreatmentExecutionFactory extends Factory
{
    protected $model = WasteTreatmentExecution::class;

    public function definition(): array
    {
        return [
            'code' => fn () => sprintf('TRT-%d-%06d', now()->year, fake()->unique()->numberBetween(1, 999999)),
            // M3: la habilitación por defecto es de una sede de la misma organización.
            'branch_treatment_id' => fn () => BranchTreatment::factory()->create([
                'organization_id' => $organization = Organization::factory()->create(),
                'branch_id' => Branch::factory()->create(['organization_id' => $organization->id])->id,
            ])->id,
            'organization_id' => fn (array $attributes) => BranchTreatment::query()->findOrFail($attributes['branch_treatment_id'])->organization_id,
            'branch_id' => fn (array $attributes) => BranchTreatment::query()->findOrFail($attributes['branch_treatment_id'])->branch_id,
            'treatment_id' => fn (array $attributes) => BranchTreatment::query()->findOrFail($attributes['branch_treatment_id'])->treatment_id,
            'treatment_execution_status_id' => fn () => self::statusId(TreatmentExecutionStatus::IN_PROGRESS),
            'started_on' => now('America/Bogota')->subDay()->toDateString(),
            'responsible_user_id' => fn (array $attributes) => User::factory()->create(['tenant_organization_id' => $attributes['organization_id']])->id,
            'created_by' => fn (array $attributes) => $attributes['responsible_user_id'],
            'version' => 1,
        ];
    }

    public function forBranchTreatment(BranchTreatment $branchTreatment, ?User $actor = null): static
    {
        return $this->state(array_filter([
            'branch_treatment_id' => $branchTreatment->id,
            'organization_id' => $branchTreatment->organization_id,
            'branch_id' => $branchTreatment->branch_id,
            'treatment_id' => $branchTreatment->treatment_id,
            'responsible_user_id' => $actor?->id,
            'created_by' => $actor?->id,
        ], fn ($value) => $value !== null));
    }

    public function finalized(?string $finishedOn = null): static
    {
        return $this->state([
            'treatment_execution_status_id' => fn () => self::statusId(TreatmentExecutionStatus::FINALIZED),
            'finished_on' => $finishedOn ?? now('America/Bogota')->toDateString(),
            'finalized_at' => now(),
            'finalized_by' => fn (array $attributes) => $attributes['responsible_user_id'],
        ]);
    }

    public function cancelled(): static
    {
        return $this->state([
            'treatment_execution_status_id' => fn () => self::statusId(TreatmentExecutionStatus::CANCELLED),
            'cancelled_at' => now(),
            'cancelled_by' => fn (array $attributes) => $attributes['responsible_user_id'],
            'cancellation_reason' => 'Registro duplicado.',
        ]);
    }

    public static function statusId(string $code): int
    {
        return TreatmentExecutionStatus::query()->where('code', $code)->orderBy('id')->value('id')
            ?? TreatmentExecutionStatus::factory()->create([
                'code' => $code,
                'tenant_organization_id' => Organization::query()->where('is_platform_tenant', true)->value('id') ?? Organization::factory(),
                'is_initial' => $code === TreatmentExecutionStatus::PENDING,
                'is_final' => in_array($code, [TreatmentExecutionStatus::FINALIZED, TreatmentExecutionStatus::CANCELLED], true),
            ])->id;
    }
}
