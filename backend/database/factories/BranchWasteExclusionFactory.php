<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\BranchWasteExclusion;
use App\Models\Waste;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Sede y residuo de la MISMA organización (FR-004): el residuo se crea en la
 * organización de la sede salvo que se indiquen explícitamente.
 *
 * @extends Factory<BranchWasteExclusion>
 */
class BranchWasteExclusionFactory extends Factory
{
    protected $model = BranchWasteExclusion::class;

    public function definition(): array
    {
        return [
            'branch_id' => Branch::factory(),
            'organization_id' => fn (array $attributes) => Branch::query()->find($attributes['branch_id'])->organization_id,
            'tenant_organization_id' => fn (array $attributes) => $attributes['organization_id'],
            'waste_id' => fn (array $attributes) => Waste::factory()->create(['organization_id' => $attributes['organization_id']])->id,
            'created_by' => null,
        ];
    }
}
