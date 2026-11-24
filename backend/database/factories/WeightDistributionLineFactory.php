<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Organization;
use App\Models\UnloadReceptionGroupItem;
use App\Models\Waste;
use App\Models\WeightDistributionGroup;
use App\Models\WeightDistributionLine;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Spec 020 (T005): línea de 100 kg (sugerida y en el borrador) de una línea
 * del grupo de la spec 015. La distribución se toma del grupo.
 *
 * @extends Factory<WeightDistributionLine>
 */
class WeightDistributionLineFactory extends Factory
{
    protected $model = WeightDistributionLine::class;

    public function definition(): array
    {
        return [
            'weight_distribution_group_id' => WeightDistributionGroup::factory(),
            'weight_distribution_id' => fn (array $attributes) => self::group($attributes)->weight_distribution_id,
            'unload_reception_group_item_id' => fn (array $attributes) => UnloadReceptionGroupItem::factory()->create([
                'unload_reception_group_id' => self::group($attributes)->unload_reception_group_id,
            ])->id,
            'generator_organization_id' => Organization::factory(),
            'generator_branch_id' => fn (array $attributes) => Branch::factory()->create(['organization_id' => $attributes['generator_organization_id']])->id,
            'waste_id' => Waste::factory(),
            'suggested_kg' => '100.000',
            'quantity_kg' => '100.000',
        ];
    }

    private static function group(array $attributes): WeightDistributionGroup
    {
        return WeightDistributionGroup::query()->findOrFail($attributes['weight_distribution_group_id']);
    }
}
