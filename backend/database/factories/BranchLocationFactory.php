<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\BranchLocation;
use App\Models\StorageArea;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<BranchLocation>
 */
class BranchLocationFactory extends Factory
{
    protected $model = BranchLocation::class;

    public function definition(): array
    {
        return [
            'branch_id' => Branch::factory(),
            'code' => strtoupper(fake()->unique()->lexify('DOCK-???')),
            'name' => 'Muelle '.fake()->numberBetween(1, 20),
            'is_active' => true,
        ];
    }

    /**
     * Spec 026: espacio STORAGE de una RECT de 20 × 12 m (toda el área), con
     * los umbrales por defecto. La sede se toma del piso del área.
     *
     * @param  StorageArea|Factory<StorageArea>|null  $area
     */
    public function storageSpace(StorageArea|Factory|null $area = null): static
    {
        return $this->state(fn () => [
            'branch_id' => null,
            'code' => 'ESP-'.Str::upper(Str::random(8)),
            'name' => 'Espacio '.fake()->numberBetween(1, 99),
        ])->afterMaking(function (BranchLocation $location) use ($area) {
            $area = $area instanceof Factory ? $area->create() : ($area ?? StorageArea::factory()->create());
            $branch = $area->floor->branch;

            $location->forceFill([
                'location_type' => BranchLocation::TYPE_STORAGE,
                'storage_area_id' => $area->id,
                'branch_id' => $branch->id,
                'tenant_organization_id' => $branch->organization_id,
                'height_m' => 5,
                'max_capacity' => '20000.000',
                'capacity_unit' => BranchLocation::UNIT_KG,
                'warn_pct' => 70,
                'crit_pct' => 90,
                'coordinate_x' => $area->shape === StorageArea::SHAPE_RECT ? 0 : null,
                'coordinate_y' => $area->shape === StorageArea::SHAPE_RECT ? 0 : null,
                'canvas_width' => $area->shape === StorageArea::SHAPE_RECT ? $area->length : null,
                'canvas_height' => $area->shape === StorageArea::SHAPE_RECT ? $area->width : null,
            ]);
        })->afterCreating(function (BranchLocation $location) {
            $area = $location->storageArea;

            if ($area->shape === StorageArea::SHAPE_RECT && ($area->layout['space_id'] ?? null) === null && ! isset($area->layout['dir'])) {
                $area->forceFill(['layout' => ['space_id' => $location->id]])->save();
            }
        });
    }
}
