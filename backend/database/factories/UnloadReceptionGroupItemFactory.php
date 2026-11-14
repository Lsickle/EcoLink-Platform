<?php

namespace Database\Factories;

use App\Models\TransportScheduleItem;
use App\Models\UnloadReceptionGroup;
use App\Models\UnloadReceptionGroupItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Spec 015 (T004).
 *
 * @extends Factory<UnloadReceptionGroupItem>
 */
class UnloadReceptionGroupItemFactory extends Factory
{
    protected $model = UnloadReceptionGroupItem::class;

    public function definition(): array
    {
        return [
            'unload_reception_group_id' => UnloadReceptionGroup::factory(),
            'transport_schedule_item_id' => TransportScheduleItem::factory(),
            'loaded_weight_kg' => '100.000',
        ];
    }
}
