<?php

namespace Database\Factories;

use App\Models\Organization;
use App\Models\PlantReceptionSchedule;
use App\Models\PlantReceptionScheduleNotification;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PlantReceptionScheduleNotification>
 */
class PlantReceptionScheduleNotificationFactory extends Factory
{
    protected $model = PlantReceptionScheduleNotification::class;

    public function definition(): array
    {
        return [
            'tenant_organization_id' => Organization::factory(),
            'plant_reception_schedule_id' => PlantReceptionSchedule::factory(),
            'kind' => PlantReceptionScheduleNotification::KIND_SCHEDULED,
            'slot_start_at' => now()->addDay()->setTime(8, 0),
            'slot_end_at' => now()->addDay()->setTime(9, 0),
            'previous_start_at' => null,
            'previous_end_at' => null,
            'notified_by' => User::factory(),
            'notified_at' => now(),
        ];
    }
}
