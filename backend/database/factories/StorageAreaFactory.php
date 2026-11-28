<?php

namespace Database\Factories;

use App\Models\StorageArea;
use App\Models\StorageFloor;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Por defecto, una RECT de 20 × 12 m sin divisiones. El `layout` de la hoja
 * única apunta al espacio que crea `BranchLocationFactory::storageSpace()`;
 * los tests que arman un área completa usan `StorageLayoutService`.
 *
 * @extends Factory<StorageArea>
 */
class StorageAreaFactory extends Factory
{
    protected $model = StorageArea::class;

    public function definition(): array
    {
        return [
            'storage_floor_id' => StorageFloor::factory(),
            'name' => 'Bodega '.fake()->unique()->numberBetween(1, 999999),
            'shape' => StorageArea::SHAPE_RECT,
            'x' => 1,
            'y' => 1,
            'length' => 20,
            'width' => 12,
            'layout' => ['space_id' => null],
        ];
    }

    public function ellipse(int $radiusX = 6, int $radiusY = 4): static
    {
        return $this->state(fn () => [
            'shape' => StorageArea::SHAPE_ELLIPSE, 'x' => $radiusX + 1, 'y' => $radiusY + 1,
            'radius_x' => $radiusX, 'radius_y' => $radiusY, 'length' => null, 'width' => null, 'layout' => null,
        ]);
    }

    /** @param  list<array{0: int, 1: int}>  $points */
    public function polygon(array $points = [[0, 0], [10, 0], [10, 6], [0, 6]]): static
    {
        return $this->state(fn () => [
            'shape' => StorageArea::SHAPE_POLYGON, 'points' => $points, 'length' => null, 'width' => null, 'layout' => null,
        ]);
    }
}
