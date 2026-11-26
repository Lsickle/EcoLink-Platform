<?php

namespace Database\Factories;

use App\Models\InboxNotification;
use App\Models\NotificationEvent;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<InboxNotification>
 */
class InboxNotificationFactory extends Factory
{
    protected $model = InboxNotification::class;

    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'tenant_organization_id' => fn (array $attributes) => User::query()->whereKey($attributes['user_id'])->value('tenant_organization_id')
                ?? Organization::factory(),
            'notification_event_id' => fn () => NotificationEvent::query()->where('code', 'certificate.available')->value('id')
                ?? NotificationEvent::factory(),
            'permission_code' => null,
            'event_key' => 'test:'.Str::uuid(),
            'title' => 'Certificado disponible',
            'body' => 'Ya puede consultar el certificado CER-2026-000001.',
            'entity_type' => 'CERTIFICATE',
            'entity_uuid' => (string) Str::uuid(),
            'href' => '/admin/certificates/'.Str::uuid(),
            'created_at' => now(),
            'read_at' => null,
            'archived_at' => null,
        ];
    }

    public function unread(): static
    {
        return $this->state(['read_at' => null, 'archived_at' => null]);
    }

    public function read(): static
    {
        return $this->state(['read_at' => now(), 'archived_at' => null]);
    }

    public function archived(): static
    {
        return $this->state(['read_at' => now(), 'archived_at' => now()]);
    }
}
