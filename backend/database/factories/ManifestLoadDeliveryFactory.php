<?php

namespace Database\Factories;

use App\Models\ManifestLoad;
use App\Models\ManifestLoadDelivery;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ManifestLoadDelivery>
 */
class ManifestLoadDeliveryFactory extends Factory
{
    public function definition(): array
    {
        return [
            'manifest_load_id' => ManifestLoad::factory(),
            'tenant_organization_id' => fn (array $attributes) => ManifestLoad::query()->find($attributes['manifest_load_id'])->tenant_organization_id,
            'kind' => ManifestLoadDelivery::KIND_INITIAL,
            'requested_by' => null,
            'requested_at' => now(),
        ];
    }
}
