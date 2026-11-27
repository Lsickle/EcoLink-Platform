<?php

namespace Database\Factories;

use App\Models\WasteTreatmentExecution;
use App\Models\WasteTreatmentExecutionInput;
use App\Models\WeightDistributionLine;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Spec 025 (T004). La línea debe ser de una distribución confirmada (trigger).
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
            'weight_distribution_line_id' => WeightDistributionLine::factory(),
            'quantity_kg' => '0.000',
        ];
    }
}
