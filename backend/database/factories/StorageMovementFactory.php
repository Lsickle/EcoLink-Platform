<?php

namespace Database\Factories;

use App\Models\BranchLocation;
use App\Models\ReceivedLot;
use App\Models\StorageMovement;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Spec 027 (/code-review 3): movimiento del libro escrito directo, para
 * probar cálculos sobre el libro (`UnplacedQuantity`). No mueve estancias.
 * `forLot($lot)` es obligatorio (organización y lote, trigger B4); los
 * estados `placed()` y `shrinkage()` dan las formas más usadas.
 *
 * @extends Factory<StorageMovement>
 */
class StorageMovementFactory extends Factory
{
    protected $model = StorageMovement::class;

    public function definition(): array
    {
        return [
            'uuid' => (string) Str::uuid(),
            'type' => StorageMovement::PLACE,
            'quantity_kg' => '10.000',
            'balances' => [],
        ];
    }

    public function forLot(ReceivedLot $lot): static
    {
        return $this->state(fn () => ['received_lot_id' => $lot->id, 'organization_id' => $lot->gestor_organization_id]);
    }

    public function placed(ReceivedLot $lot, BranchLocation $space): static
    {
        return $this->forLot($lot)->state(fn () => ['type' => StorageMovement::PLACE, 'to_location_id' => $space->id]);
    }

    public function shrinkage(ReceivedLot $lot, BranchLocation $space, string $reason = 'Ajuste'): static
    {
        return $this->forLot($lot)->state(fn () => ['type' => StorageMovement::SHRINKAGE, 'from_location_id' => $space->id, 'reason' => $reason]);
    }
}
