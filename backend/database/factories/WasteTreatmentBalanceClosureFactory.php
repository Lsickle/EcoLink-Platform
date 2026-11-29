<?php

namespace Database\Factories;

use App\Models\WasteTreatmentBalanceClosure;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<WasteTreatmentBalanceClosure>
 */
class WasteTreatmentBalanceClosureFactory extends Factory
{
    protected $model = WasteTreatmentBalanceClosure::class;

    public function definition(): array
    {
        return [
            'received_lot_id' => fn () => throw new \LogicException('Indique received_lot_id (spec 028).'),
            'organization_id' => fn () => throw new \LogicException('Indique organization_id del gestor.'),
            'quantity_kg' => '1.000',
            'justification' => 'Merma por humedad.',
            'closed_by' => fn () => throw new \LogicException('Indique closed_by.'),
        ];
    }
}
