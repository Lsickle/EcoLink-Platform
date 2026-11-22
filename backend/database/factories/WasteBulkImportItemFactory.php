<?php

namespace Database\Factories;

use App\Models\Waste;
use App\Models\WasteBulkImport;
use App\Models\WasteBulkImportItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Spec 018 (T003): resultado de una fila de la carga. Por defecto, un error
 * de fila; estado `created()` con su residuo.
 *
 * @extends Factory<WasteBulkImportItem>
 */
class WasteBulkImportItemFactory extends Factory
{
    protected $model = WasteBulkImportItem::class;

    public function definition(): array
    {
        return [
            'waste_bulk_import_id' => WasteBulkImport::factory(),
            'row_index' => fn (array $attributes) => (int) WasteBulkImportItem::query()
                ->where('waste_bulk_import_id', $attributes['waste_bulk_import_id'])->max('row_index') + 1,
            'excel_row' => fn (array $attributes) => $attributes['row_index'] + 2,
            'outcome' => WasteBulkImportItem::OUTCOME_ERROR,
            'error_message' => "'Valor Raro' no es un valor activo de categoria_residuo. Elígelo de la lista de la plantilla.",
        ];
    }

    public function error(): static
    {
        return $this->state(['outcome' => WasteBulkImportItem::OUTCOME_ERROR]);
    }

    public function created(): static
    {
        return $this->state(fn () => [
            'outcome' => WasteBulkImportItem::OUTCOME_CREATED,
            'waste_id' => Waste::factory(),
            'waste_name' => fake()->words(2, true),
            'waste_code' => 'RES-'.fake()->unique()->numerify('####'),
            'branch_name' => null,
            'waste_danger_name' => null,
            'error_message' => null,
        ]);
    }
}
