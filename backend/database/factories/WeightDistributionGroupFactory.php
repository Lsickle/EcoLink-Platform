<?php

namespace Database\Factories;

use App\Models\UnloadReceptionGroup;
use App\Models\WeightDistribution;
use App\Models\WeightDistributionGroup;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Spec 020 (T005): base SCALE de 100 kg de un grupo de la recepción de la
 * distribución. Todo en el INSERT: el trigger congela la fila.
 *
 * @extends Factory<WeightDistributionGroup>
 */
class WeightDistributionGroupFactory extends Factory
{
    protected $model = WeightDistributionGroup::class;

    public function definition(): array
    {
        return [
            'weight_distribution_id' => WeightDistribution::factory(),
            'unload_reception_group_id' => fn (array $attributes) => UnloadReceptionGroup::factory()->create([
                'unload_reception_id' => WeightDistribution::query()->whereKey($attributes['weight_distribution_id'])->value('unload_reception_id'),
            ])->id,
            'base_kg' => '100.000',
            'base_source' => WeightDistributionGroup::BASE_SCALE,
            'conciliation_id' => null,
        ];
    }
}
