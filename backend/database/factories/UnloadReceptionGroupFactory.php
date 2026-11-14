<?php

namespace Database\Factories;

use App\Models\Organization;
use App\Models\Treatment;
use App\Models\UnloadReception;
use App\Models\UnloadReceptionGroup;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Spec 015 (T004): grupo tratamiento + gestor sin declarar.
 *
 * @extends Factory<UnloadReceptionGroup>
 */
class UnloadReceptionGroupFactory extends Factory
{
    protected $model = UnloadReceptionGroup::class;

    public function definition(): array
    {
        return [
            'unload_reception_id' => UnloadReception::factory(),
            'treatment_id' => Treatment::factory(),
            'gestor_organization_id' => Organization::factory(),
            'waste_count' => 1,
            'generator_count' => 1,
            'loaded_weight_kg' => '100.000',
            'missing_weight_count' => 0,
        ];
    }
}
