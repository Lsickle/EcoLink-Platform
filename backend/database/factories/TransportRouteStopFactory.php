<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\TransportRoute;
use App\Models\TransportRouteStop;
use App\Models\TransportSchedule;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TransportRouteStop>
 */
class TransportRouteStopFactory extends Factory
{
    protected $model = TransportRouteStop::class;

    public function definition(): array
    {
        return [
            'transport_route_id' => TransportRoute::factory(),
            'transport_schedule_id' => TransportSchedule::factory(),
            'stop_sequence' => 1,
            'observations' => null,
        ];
    }

    /** Spec 012: recolección de un recorrido (pendiente de ejecutar). */
    public function pickup(): static
    {
        return $this->state(fn () => [
            'stop_type' => TransportRouteStop::TYPE_PICKUP,
            'execution_status' => TransportRouteStop::STATUS_PENDING,
        ]);
    }

    /** Spec 012: descargue en una planta (sin programación). */
    public function unload(?Branch $branch = null): static
    {
        return $this->state(fn () => [
            'stop_type' => TransportRouteStop::TYPE_UNLOAD,
            'transport_schedule_id' => null,
            'unload_branch_id' => $branch?->id ?? Branch::factory(),
            'execution_status' => TransportRouteStop::STATUS_PENDING,
        ]);
    }
}
