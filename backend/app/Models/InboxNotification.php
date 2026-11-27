<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Database\Factories\InboxNotificationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Spec 022 (data-model §2, FR-001): una notificación de la bandeja de UN
 * usuario, en la organización en que la recibió. La crea solo
 * `WriteInboxNotifications` (INSERT en lote); el usuario solo cambia
 * `read_at` y `archived_at` (FR-011). Toda lectura pasa por `InboxQuery`
 * (usuario + organización actual + permiso vigente, R4).
 *
 * Sin `updated_at` de negocio.
 *
 * Spec 023 (R7, FR-007): `is_test` marca la notificación de prueba que el
 * administrador se envía a sí mismo (sin enlace ni permiso).
 */
class InboxNotification extends Model
{
    /** @use HasFactory<InboxNotificationFactory> */
    use HasFactory, HasUuid;

    public const UPDATED_AT = null;

    /** @var list<string> */
    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
            'read_at' => 'datetime',
            'archived_at' => 'datetime',
            'is_test' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(NotificationEvent::class, 'notification_event_id');
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }
}
