<?php

namespace Database\Factories;

use App\Models\PlantReceptionScheduleNotification;
use App\Models\PlantReceptionScheduleNotificationRecipient;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PlantReceptionScheduleNotificationRecipient>
 */
class PlantReceptionScheduleNotificationRecipientFactory extends Factory
{
    protected $model = PlantReceptionScheduleNotificationRecipient::class;

    public function definition(): array
    {
        return [
            'notification_id' => PlantReceptionScheduleNotification::factory(),
            'email' => fake()->unique()->safeEmail(),
            'user_id' => null,
            'source' => PlantReceptionScheduleNotificationRecipient::SOURCE_LOGISTICS,
            'status' => PlantReceptionScheduleNotificationRecipient::STATUS_QUEUED,
        ];
    }
}
