<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\TransportRoute;
use App\Models\TransportRouteStop;
use App\Models\UnloadReception;
use App\Models\UnloadRequest;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Spec 015 (T004): recepción OPEN de una parada UNLOAD de un recorrido, en una
 * planta cuya organización es la receptora.
 *
 * @extends Factory<UnloadReception>
 */
class UnloadReceptionFactory extends Factory
{
    protected $model = UnloadReception::class;

    public function definition(): array
    {
        return [
            'transport_route_id' => TransportRoute::factory(),
            'tenant_organization_id' => fn (array $attributes) => TransportRoute::query()->whereKey($attributes['transport_route_id'])->value('organization_id'),
            'receiving_branch_id' => Branch::factory(),
            'receiving_organization_id' => fn (array $attributes) => Branch::query()->whereKey($attributes['receiving_branch_id'])->value('organization_id'),
            'transport_route_stop_id' => fn (array $attributes) => TransportRouteStop::factory()
                ->unload(Branch::query()->find($attributes['receiving_branch_id']))
                ->create(['transport_route_id' => $attributes['transport_route_id'], 'stop_sequence' => 2])->id,
            'unload_request_id' => fn (array $attributes) => UnloadRequest::factory()->create([
                'tenant_organization_id' => $attributes['receiving_organization_id'],
                'receiving_branch_id' => $attributes['receiving_branch_id'],
            ])->id,
            'mode' => UnloadReception::MODE_PLATFORM,
            'status' => UnloadReception::STATUS_OPEN,
            'observations' => null,
        ];
    }

    public function external(): static
    {
        return $this->state(['mode' => UnloadReception::MODE_EXTERNAL]);
    }
}
