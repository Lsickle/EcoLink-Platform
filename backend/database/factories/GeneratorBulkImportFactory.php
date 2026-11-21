<?php

namespace Database\Factories;

use App\Models\GeneratorBulkImport;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Spec 001 (T004): carga masiva en cola, subida por un usuario de la
 * organización actora.
 *
 * @extends Factory<GeneratorBulkImport>
 */
class GeneratorBulkImportFactory extends Factory
{
    protected $model = GeneratorBulkImport::class;

    public function definition(): array
    {
        return [
            'acting_organization_id' => Organization::factory(),
            'tenant_organization_id' => fn (array $attributes) => $attributes['acting_organization_id'],
            'created_by' => fn (array $attributes) => User::factory()->create(['tenant_organization_id' => $attributes['acting_organization_id']])->id,
            'link_as' => null,
            'status' => GeneratorBulkImport::STATUS_QUEUED,
            'original_filename' => 'generadores.xlsx',
            'file_sha256' => hash('sha256', Str::random(16)),
            'file_size_bytes' => 10240,
            'storage_disk' => 'bulk_imports',
            'stored_path' => fn () => Str::uuid().'.xlsx',
            'request_ip' => '127.0.0.1',
            'request_user_agent' => 'Pest',
        ];
    }

    public function queued(): static
    {
        return $this->state(['status' => GeneratorBulkImport::STATUS_QUEUED]);
    }

    public function processing(): static
    {
        return $this->state(fn () => [
            'status' => GeneratorBulkImport::STATUS_PROCESSING,
            'started_at' => now(),
            'total_rows' => 10,
            'total_groups' => 10,
        ]);
    }

    public function completed(): static
    {
        return $this->state(fn () => [
            'status' => GeneratorBulkImport::STATUS_COMPLETED,
            'started_at' => now()->subMinute(),
            'finished_at' => now(),
            'total_rows' => 10,
            'total_groups' => 10,
            'next_group_index' => 10,
            'processed_rows' => 10,
        ]);
    }

    public function failed(): static
    {
        return $this->state(fn () => [
            'status' => GeneratorBulkImport::STATUS_FAILED,
            'started_at' => now()->subMinute(),
            'finished_at' => now(),
            'total_rows' => 10,
            'total_groups' => 10,
            'failure_reason' => 'No fue posible terminar la carga.',
            'failed_at_row' => 2,
        ]);
    }
}
