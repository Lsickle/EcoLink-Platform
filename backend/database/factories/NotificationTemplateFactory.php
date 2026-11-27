<?php

namespace Database\Factories;

use App\Models\NotificationEvent;
use App\Models\NotificationTemplate;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<NotificationTemplate>
 */
class NotificationTemplateFactory extends Factory
{
    protected $model = NotificationTemplate::class;

    public function definition(): array
    {
        return [
            'notification_event_id' => NotificationEvent::factory(),
            'channel' => NotificationTemplate::CHANNEL_IN_APP,
            'title' => 'Aviso de prueba',
            'body' => 'Elemento {certificate_code}',
            'version' => 1,
            'updated_by' => null,
        ];
    }
}
