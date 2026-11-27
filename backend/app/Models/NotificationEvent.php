<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Database\Factories\NotificationEventFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Spec 022 (data-model §1, research R1): tipo de aviso con la forma canónica
 * de `notification_events` (esquema-bd, módulo Notificaciones).
 *
 * Spec 023 (data-model §1, research R1, R2, R4, R5): `NotificationEventSeeder`
 * escribe lo del sistema (nombre, categoría, permiso, textos por defecto,
 * `exposed_variables`, `recipient_mode`); `is_active` y `criticality` los
 * administra el staff (`NotificationTemplateService`) y el seeder solo los
 * fija al crear el aviso. Un aviso CRITICAL no puede estar inactivo (CHECK).
 * `is_active` solo gobierna la BANDEJA: el correo no lo consulta
 * (Clarification 15).
 */
#[Fillable([
    'code', 'name', 'category', 'criticality', 'permission_code', 'entity_type',
    'default_title', 'default_body', 'is_active', 'exposed_variables', 'recipient_mode',
])]
class NotificationEvent extends Model
{
    /** @use HasFactory<NotificationEventFactory> */
    use HasFactory, HasUuid;

    public const CRITICALITIES = ['LOW', 'NORMAL', 'HIGH', 'CRITICAL'];

    public const CRITICAL = 'CRITICAL';

    public const NORMAL = 'NORMAL';

    public const RECIPIENTS_ORGANIZATION_PERMISSION = 'ORGANIZATION_PERMISSION';

    public const RECIPIENTS_FIXED = 'FIXED';

    public const NOT_FOUND_MESSAGE = 'No se encontró el aviso.';

    /**
     * Revisión de seguridad I2: avisos que salen con más de un permiso según
     * el punto de envío (el principal es `permission_code`).
     *
     * @var array<string, list<string>>
     */
    public const ADDITIONAL_PERMISSION_CODES = [
        // Vínculo con un Subgestor (GeneratorSubgestorRelationshipController).
        'relationship.created' => ['generator_subgestor_relationships.read'],
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'exposed_variables' => 'array',
        ];
    }

    public function inboxNotifications(): HasMany
    {
        return $this->hasMany(InboxNotification::class);
    }

    /** Spec 023 (FR-004): el texto vigente de la bandeja. */
    public function template(): HasOne
    {
        return $this->hasOne(NotificationTemplate::class)->where('channel', NotificationTemplate::CHANNEL_IN_APP);
    }

    /** @return list<string> */
    public function variableNames(): array
    {
        return array_values(array_column($this->exposed_variables ?? [], 'name'));
    }

    /** @return list<string> todos los permisos con que puede salir el aviso, el principal primero */
    public function permissionCodes(): array
    {
        return array_values(array_unique(array_filter([$this->permission_code, ...(self::ADDITIONAL_PERMISSION_CODES[$this->code] ?? [])])));
    }

    public function acceptsRoles(): bool
    {
        return $this->recipient_mode === self::RECIPIENTS_ORGANIZATION_PERMISSION;
    }
}
