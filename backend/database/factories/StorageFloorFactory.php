<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\StorageFloor;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<StorageFloor>
 */
class StorageFloorFactory extends Factory
{
    protected $model = StorageFloor::class;

    public function definition(): array
    {
        return [
            'branch_id' => Branch::factory(),
            'name' => 'Piso '.fake()->unique()->numberBetween(1, 999999),
            'sort_order' => 1,
        ];
    }
}
