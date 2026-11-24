<?php

namespace Database\Factories;

use App\Models\User;
use App\Models\WeightDistribution;
use App\Models\WeightDistributionImport;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Spec 020 (T005): carga aceptada de una plantilla, sin errores.
 *
 * @extends Factory<WeightDistributionImport>
 */
class WeightDistributionImportFactory extends Factory
{
    protected $model = WeightDistributionImport::class;

    public function definition(): array
    {
        return [
            'weight_distribution_id' => WeightDistribution::factory(),
            'uploaded_by' => User::factory(),
            'original_filename' => 'distribucion.xlsx',
            'file_sha256' => fn () => hash('sha256', fake()->uuid()),
            'status' => WeightDistributionImport::STATUS_ACCEPTED,
            'error_count' => 0,
            'errors' => null,
        ];
    }

    public function rejected(int $errorCount = 1): static
    {
        return $this->state([
            'status' => WeightDistributionImport::STATUS_REJECTED,
            'error_count' => $errorCount,
            'errors' => [['row' => 5, 'column' => 'C', 'header' => 'Grupo / Residuo', 'code' => 'NOT_NUMERIC', 'message' => 'No es un número.']],
        ]);
    }
}
