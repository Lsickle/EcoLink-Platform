<?php

namespace Database\Factories;

use App\Models\WasteTreatmentExecution;
use App\Models\WasteTreatmentExecutionInput;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Spec 025 (T004). Desde la spec 028 la entrada es un lote recibido del mismo
 * gestor y tratamiento (trigger): indique `received_lot_id`.
 *
 * @extends Factory<WasteTreatmentExecutionInput>
 */
class WasteTreatmentExecutionInputFactory extends Factory
{
    protected $model = WasteTreatmentExecutionInput::class;

    public function definition(): array
    {
        return [
            'waste_treatment_execution_id' => WasteTreatmentExecution::factory(),
            'received_lot_id' => fn () => throw new \LogicException('Indique received_lot_id (spec 028).'),
            'quantity_kg' => '0.000',
        ];
    }
}
