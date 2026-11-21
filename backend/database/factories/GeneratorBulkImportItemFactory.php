<?php

namespace Database\Factories;

use App\Models\GeneratorBulkImport;
use App\Models\GeneratorBulkImportItem;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Spec 001 (T004): resultado de un grupo de la carga. Por defecto, un error
 * de fila; estados `created()` y `linkedExisting()`.
 *
 * @extends Factory<GeneratorBulkImportItem>
 */
class GeneratorBulkImportItemFactory extends Factory
{
    protected $model = GeneratorBulkImportItem::class;

    public function definition(): array
    {
        return [
            'generator_bulk_import_id' => GeneratorBulkImport::factory(),
            'group_index' => fn (array $attributes) => (int) GeneratorBulkImportItem::query()
                ->where('generator_bulk_import_id', $attributes['generator_bulk_import_id'])->max('group_index') + 1,
            'first_row' => 2,
            'outcome' => GeneratorBulkImportItem::OUTCOME_ERROR,
            'tax_id' => (string) fake()->unique()->numberBetween(800000000, 999999999),
            'legal_name' => fake()->company(),
            'error_message' => 'No fue posible crear o vincular esta fila. Revisa el NIT y el correo de la organización.',
        ];
    }

    public function error(): static
    {
        return $this->state(['outcome' => GeneratorBulkImportItem::OUTCOME_ERROR]);
    }

    public function created(): static
    {
        return $this->state(fn () => [
            'outcome' => GeneratorBulkImportItem::OUTCOME_CREATED,
            'organization_id' => Organization::factory(),
            'branches_created' => 1,
            'invited_user_id' => User::factory(),
            'invited_username' => fake()->unique()->userName(),
            'invited_email' => fake()->unique()->safeEmail(),
            'error_message' => null,
        ]);
    }

    public function linkedExisting(): static
    {
        return $this->state([
            'outcome' => GeneratorBulkImportItem::OUTCOME_LINKED_EXISTING,
            'organization_id' => null,
            'error_message' => null,
        ]);
    }
}
