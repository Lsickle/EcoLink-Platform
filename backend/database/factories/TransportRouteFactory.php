<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Organization;
use App\Models\TransportPersonnel;
use App\Models\TransportRoute;
use App\Models\TransportStatus;
use App\Models\Vehicle;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TransportRoute>
 */
class TransportRouteFactory extends Factory
{
    protected $model = TransportRoute::class;

    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'route_code' => strtoupper(fake()->unique()->lexify('RUTA-??????')),
            'name' => fake()->words(2, true),
            'route_date' => null,
            'observations' => null,
            'is_active' => true,
        ];
    }

    /**
     * Spec 012 (research R1): recorrido de recolección en Borrador, con
     * vehículo, conductor y base de la MISMA organización (D-PRG-03).
     */
    public function trip(string $statusCode = 'BOR'): static
    {
        return $this->state(fn (array $attributes) => [
            'route_kind' => TransportRoute::KIND_TRIP,
            'transport_status_id' => fn () => TransportStatus::query()->where('code', $statusCode)->value('id')
                ?? TransportStatus::factory()->create(['code' => $statusCode])->id,
            'vehicle_id' => fn (array $attributes) => Vehicle::factory()->create(['organization_id' => $attributes['organization_id']])->id,
            'transport_personnel_id' => fn (array $attributes) => TransportPersonnel::factory()->create(['organization_id' => $attributes['organization_id']])->id,
            'start_branch_id' => fn (array $attributes) => Branch::factory()->create(['organization_id' => $attributes['organization_id']])->id,
            'departure_at' => now()->addDay()->setTime(12, 0),
            'route_date' => now()->addDay()->toDateString(),
            'version' => 1,
        ]);
    }
}
