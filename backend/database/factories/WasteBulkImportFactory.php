<?php

namespace Database\Factories;

use App\Models\Organization;
use App\Models\User;
use App\Models\WasteBulkImport;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Spec 018 (T003): carga masiva de Residuos en cola, subida por un usuario
 * de la organización dueña de los residuos (autoservicio).
 *
 * @extends Factory<WasteBulkImport>
 */
class WasteBulkImportFactory extends Factory
{
    protected $model = WasteBulkImport::class;

    public function definition(): array
    {
        return [
            'acting_organization_id' => Organization::factory(),
            'uploader_organization_id' => fn (array $attributes) => $attributes['acting_organization_id'],
            'created_by' => fn (array $attributes) => User::factory()->create(['tenant_organization_id' => $attributes['uploader_organization_id']])->id,
            'status' => WasteBulkImport::STATUS_QUEUED,
            'original_filename' => 'residuos.xlsx',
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
        return $this->state(['status' => WasteBulkImport::STATUS_QUEUED]);
    }

    public function processing(): static
    {
        return $this->state(fn () => [
            'status' => WasteBulkImport::STATUS_PROCESSING,
            'started_at' => now(),
            'total_rows' => 10,
            'total_valid_rows' => 10,
        ]);
    }

    public function completed(): static
    {
        return $this->state(fn () => [
            'status' => WasteBulkImport::STATUS_COMPLETED,
            'started_at' => now()->subMinute(),
            'finished_at' => now(),
            'total_rows' => 10,
            'total_valid_rows' => 10,
            'next_row_index' => 10,
            'processed_rows' => 10,
        ]);
    }

    public function failed(): static
    {
        return $this->state(fn () => [
            'status' => WasteBulkImport::STATUS_FAILED,
            'started_at' => now()->subMinute(),
            'finished_at' => now(),
            'total_rows' => 10,
            'total_valid_rows' => 10,
            'failure_reason' => 'No fue posible terminar la carga.',
            'failed_at_row' => 2,
        ]);
    }
}
