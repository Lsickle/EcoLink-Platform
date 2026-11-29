<?php

namespace Database\Factories;

use App\Models\BranchLocation;
use App\Models\ReceivedLot;
use App\Models\StoragePlacement;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Spec 027 (/code-review 3): estancia de un residuo recibido en un espacio.
 * Un residuo recibido solo existe tras cerrar un descargue (spec 028), así
 * que la factory no lo inventa: `in($lot, $space)` es obligatorio y llena el
 * área, la organización y los litros según la unidad del espacio, como piden
 * los triggers de `storage_placements`. No valida cupo ni Por ubicar (eso es
 * del servicio): úsese en tests de lectura y de la 026.
 *
 * @extends Factory<StoragePlacement>
 */
class StoragePlacementFactory extends Factory
{
    protected $model = StoragePlacement::class;

    public function definition(): array
    {
        return [
            'uuid' => (string) Str::uuid(),
            'quantity_kg' => '10.000',
            'quantity_l' => null,
            'first_placed_at' => now(),
            'last_moved_at' => now(),
        ];
    }

    public function in(ReceivedLot $lot, BranchLocation $space): static
    {
        return $this->state(fn (array $attributes) => [
            'received_lot_id' => $lot->id,
            'branch_location_id' => $space->id,
            'storage_area_id' => $space->storage_area_id,
            'organization_id' => $lot->gestor_organization_id,
            'quantity_l' => $space->capacity_unit === BranchLocation::UNIT_LITERS ? ($attributes['quantity_l'] ?? $attributes['quantity_kg']) : null,
        ]);
    }
}
