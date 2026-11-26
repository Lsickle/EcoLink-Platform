<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Database\Factories\NotificationEventFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Spec 022 (data-model §1, research R1): tipo de aviso con la forma canónica
 * de `notification_events` (esquema-bd, módulo Notificaciones). Catálogo de
 * sistema: en esta spec solo lo escribe `NotificationEventSeeder`; la
 * administración (y las plantillas) llegan con la spec 023.
 *
 * `criticality` la usará la spec 024 para saber qué correos no se pueden
 * apagar; por ahora todos los tipos son NORMAL.
 */
#[Fillable([
    'code', 'name', 'category', 'criticality', 'permission_code', 'entity_type',
    'default_title', 'default_body', 'is_active',
])]
class NotificationEvent extends Model
{
    /** @use HasFactory<NotificationEventFactory> */
    use HasFactory, HasUuid;

    public const CRITICALITIES = ['LOW', 'NORMAL', 'HIGH', 'CRITICAL'];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function inboxNotifications(): HasMany
    {
        return $this->hasMany(InboxNotification::class);
    }
}
