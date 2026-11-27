<?php

namespace Database\Factories;

use App\Models\MeasurementUnit;
use App\Models\WasteTreatmentExecution;
use App\Models\WasteTreatmentOutput;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<WasteTreatmentOutput>
 */
class WasteTreatmentOutputFactory extends Factory
{
    protected $model = WasteTreatmentOutput::class;

    public function definition(): array
    {
        return [
            'waste_treatment_execution_id' => WasteTreatmentExecution::factory(),
            'kind' => WasteTreatmentOutput::KIND_SUBPRODUCT,
            'description' => 'Cenizas',
            'quantity' => '10.000',
            'measurement_unit_id' => fn () => MeasurementUnit::query()->where('code', 'KG')->value('id') ?? MeasurementUnit::factory(),
            'destination' => 'Celda de seguridad',
        ];
    }
}
