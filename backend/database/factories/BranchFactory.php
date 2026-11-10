<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\BranchType;
use App\Models\Organization;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Branch>
 */
class BranchFactory extends Factory
{
    protected $model = Branch::class;

    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'branch_type_id' => BranchType::factory(),
            'code' => strtoupper(fake()->unique()->lexify('BRA_??????')),
            'name' => fake()->unique()->company().' - Sucursal',
            'status' => 'ACTIVE',
            'country_id' => null,
            'department_id' => null,
            'municipality_id' => null,
            'locality_id' => null,
            'address' => fake()->streetAddress(),
            'phone' => fake()->phoneNumber(),
            'email' => fake()->unique()->companyEmail(),
            'environmental_license' => null,
            'license_expiration_date' => null,
            'operational_capacity_kg' => null,
            'operational_capacity_liters' => null,
            'operational_capacity_m3' => null,
            'observations' => null,
            'is_active' => true,
        ];
    }

    /** Spec 012b (FR-001): ubicación confirmada por una persona de la organización dueña. */
    public function confirmedAt(float $latitude, float $longitude): static
    {
        return $this->state(fn (array $attributes) => [
            'latitude' => $latitude,
            'longitude' => $longitude,
            'location_status' => 'CONFIRMED',
            'location_source' => 'MANUAL',
            'location_confirmed_at' => now(),
            'location_version' => 1,
        ])->afterCreating(function ($branch) {
            $branch->forceFill(['location_confirmed_by_organization_id' => $branch->organization_id])->saveQuietly();
        });
    }

    /** Spec 012b (FR-001): por confirmar, con su punto sugerido. */
    public function pendingAt(float $latitude, float $longitude): static
    {
        return $this->state(fn (array $attributes) => [
            'location_status' => 'PENDING',
            'suggested_latitude' => $latitude,
            'suggested_longitude' => $longitude,
            'location_suggested_at' => now(),
            'location_suggestion_status' => 'FOUND',
            'location_suggestion_provider' => 'fake',
            'location_version' => 1,
        ]);
    }
}
