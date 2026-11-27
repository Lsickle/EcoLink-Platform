<?php

namespace Database\Factories;

use App\Models\NotificationTemplate;
use App\Models\NotificationTemplateVersion;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<NotificationTemplateVersion>
 */
class NotificationTemplateVersionFactory extends Factory
{
    protected $model = NotificationTemplateVersion::class;

    public function definition(): array
    {
        return [
            'notification_template_id' => NotificationTemplate::factory(),
            'version' => 1,
            'title' => 'Aviso de prueba',
            'body' => 'Elemento {certificate_code}',
            'is_active' => true,
            'criticality' => 'NORMAL',
            'role_ids' => [],
            'reason' => NotificationTemplateVersion::REASON_MIGRATION,
            'restored_from_version' => null,
            'created_by' => null,
        ];
    }
}
