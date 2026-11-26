<?php

namespace Database\Factories;

use App\Models\NotificationEvent;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<NotificationEvent>
 */
class NotificationEventFactory extends Factory
{
    protected $model = NotificationEvent::class;

    public function definition(): array
    {
        return [
            'code' => 'test.'.fake()->unique()->lexify('event_????'),
            'name' => fake()->words(3, true),
            'category' => 'certificates',
            'criticality' => 'NORMAL',
            'permission_code' => null,
            'entity_type' => 'CERTIFICATE',
            'default_title' => 'Aviso de prueba',
            'default_body' => 'Elemento {certificate_code}',
            'is_active' => true,
        ];
    }
}
