<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Organization;
use App\Models\PlantReceptionSchedule;
use App\Models\UnloadRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PlantReceptionSchedule>
 */
class PlantReceptionScheduleFactory extends Factory
{
    protected $model = PlantReceptionSchedule::class;

    public function definition(): array
    {
        return [
            'tenant_organization_id' => Organization::factory(),
            'unload_request_id' => UnloadRequest::factory(),
            'receiving_branch_id' => Branch::factory(),
            'dock_location_id' => null,
            'scheduled_date' => now()->addDay()->toDateString(),
            'scheduled_start_at' => now()->addDay()->setTime(8, 0),
            'scheduled_end_at' => now()->addDay()->setTime(10, 0),
            'proposed_by_role' => PlantReceptionSchedule::ROLE_RECEPTION_COORDINATOR,
            'proposed_by_user_id' => User::factory(),
            'proposed_at' => now(),
            // Spec 010 (FR-001): la cita nace en Borrador.
            'status' => PlantReceptionSchedule::STATUS_DRAFT,
            'version_number' => 1,
            'parent_schedule_id' => null,
            'is_active' => true,
        ];
    }

    /**
     * Spec 010 (decisión 7): ya notificada; el horario notificado es el
     * actual y no hay cambios pendientes.
     */
    public function scheduled(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => PlantReceptionSchedule::STATUS_SCHEDULED,
            'has_unnotified_changes' => false,
            'last_notified_at' => now(),
            'last_notified_start_at' => $attributes['scheduled_start_at'],
            'last_notified_end_at' => $attributes['scheduled_end_at'],
        ]);
    }
}
