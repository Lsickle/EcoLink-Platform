<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Database\Factories\NotificationTemplateFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Spec 023 (data-model §2, research R1 y R6; FR-004): texto VIGENTE de la
 * bandeja de un aviso (nombre canónico `notification_templates`). Una fila
 * por aviso y canal; el canal es solo IN_APP (Clarification 14). `version`
 * es la llave de concurrencia (FR-015). Solo la escribe
 * `NotificationTemplateService` (y el seeder al crear un aviso nuevo).
 */
class NotificationTemplate extends Model
{
    /** @use HasFactory<NotificationTemplateFactory> */
    use HasFactory, HasUuid;

    public const CHANNEL_IN_APP = 'IN_APP';

    /** @var list<string> */
    protected $guarded = ['*'];

    protected $attributes = [
        'channel' => self::CHANNEL_IN_APP,
        'version' => 1,
    ];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(NotificationEvent::class, 'notification_event_id');
    }

    /**
     * Roles que ven el aviso en la bandeja (FR-010); vacío = todos los del
     * permiso. Incluye los roles borrados (soft delete) para que sigan
     * visibles y se puedan quitar; la entrega descarta los inactivos o
     * borrados.
     */
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'notification_template_recipients', 'notification_template_id', 'role_id')->withTrashed();
    }

    public function versions(): HasMany
    {
        return $this->hasMany(NotificationTemplateVersion::class);
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
