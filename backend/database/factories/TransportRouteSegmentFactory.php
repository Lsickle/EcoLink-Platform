<?php

namespace Database\Factories;

use App\Models\TransportRoute;
use App\Models\TransportRouteSegment;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Spec 016 (T003): por defecto, el tramo START con los recursos vigentes del
 * recorrido (usar `TransportRoute::factory()->trip(...)`).
 *
 * @extends Factory<TransportRouteSegment>
 */
class TransportRouteSegmentFactory extends Factory
{
    protected $model = TransportRouteSegment::class;

    public function definition(): array
    {
        return [
            'transport_route_id' => TransportRoute::factory()->trip('EJEC'),
            'tenant_organization_id' => fn (array $attributes) => self::routeValue($attributes, 'organization_id'),
            'sequence' => 1,
            'kind' => TransportRouteSegment::KIND_START,
            'vehicle_id' => fn (array $attributes) => self::routeValue($attributes, 'vehicle_id'),
            'transport_personnel_id' => fn (array $attributes) => self::routeValue($attributes, 'transport_personnel_id'),
            'assistant_personnel_id' => fn (array $attributes) => self::routeValue($attributes, 'assistant_personnel_id'),
            'started_at' => now(),
            'recorded_by' => User::factory(),
            'reason' => null,
            'source' => TransportRouteSegment::SOURCE_USER,
        ];
    }

    /** Completado al desplegar (sin autor). */
    public function backfill(): static
    {
        return $this->state(fn () => [
            'source' => TransportRouteSegment::SOURCE_BACKFILL,
            'recorded_by' => null,
        ]);
    }

    private static function routeValue(array $attributes, string $column): mixed
    {
        return TransportRoute::query()->whereKey($attributes['transport_route_id'])->value($column);
    }
}
