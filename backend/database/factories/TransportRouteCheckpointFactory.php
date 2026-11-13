<?php

namespace Database\Factories;

use App\Models\TransportRoute;
use App\Models\TransportRouteCheckpoint;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TransportRouteCheckpoint>
 */
class TransportRouteCheckpointFactory extends Factory
{
    protected $model = TransportRouteCheckpoint::class;

    public function definition(): array
    {
        return [
            'transport_route_id' => TransportRoute::factory(),
            'tenant_organization_id' => fn (array $attributes) => TransportRoute::query()->whereKey($attributes['transport_route_id'])->value('organization_id'),
            'transport_route_stop_id' => null,
            'checkpoint_type' => TransportRouteCheckpoint::TYPE_DEPARTURE,
            'recorded_at' => now(),
            'recorded_by' => User::factory(),
            'source' => TransportRouteCheckpoint::SOURCE_USER,
        ];
    }

    /** FR-014: marca anulada (nace anulada; el trigger solo restringe UPDATE). */
    public function voided(string $reason = 'Marca registrada por error.'): static
    {
        return $this->state(fn () => [
            'voided_at' => now(),
            'voided_by' => User::factory(),
            'void_reason' => $reason,
        ]);
    }

    /** FR-026: completada al desplegar. */
    public function backfill(): static
    {
        return $this->state(fn () => [
            'source' => TransportRouteCheckpoint::SOURCE_BACKFILL,
            'recorded_by' => null,
        ]);
    }
}
