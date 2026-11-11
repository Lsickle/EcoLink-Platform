<?php

namespace Database\Factories;

use App\Models\ManifestLoadDelivery;
use App\Models\ManifestLoadDeliveryRecipient;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ManifestLoadDeliveryRecipient>
 */
class ManifestLoadDeliveryRecipientFactory extends Factory
{
    public function definition(): array
    {
        return [
            'delivery_id' => ManifestLoadDelivery::factory(),
            'email' => fake()->unique()->safeEmail(),
            'display_name' => fake()->name(),
            'source' => ManifestLoadDeliveryRecipient::SOURCE_GENERATOR_LOGISTICA,
            'status' => ManifestLoadDeliveryRecipient::STATUS_QUEUED,
        ];
    }
}
