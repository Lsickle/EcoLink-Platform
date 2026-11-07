<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Database\Factories\PlantReceptionScheduleNotificationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Spec 010 (research R3, FR-017): un envío de "Notificar agendamiento" de una
 * cita de recepción en planta. Solo lo escribe `PlantReceptionScheduleService`.
 *
 * `kind` (data-model.md):
 *   - SCHEDULED: el primer envío, o un reenvío sin cambios;
 *   - CHANGED: el horario difiere del último notificado (`previous_*`);
 *   - CANCELLED: la cancelación (decisión 13).
 *
 * `is_migrated` (decisión 17, T033g): entrada SCHEDULED creada al migrar una
 * cita Confirmada del flujo anterior, sin destinatarios ni autor. No es
 * asignable en masa: solo la escribe la migración 2026_11_08_000007.
 */
#[Fillable([
    'tenant_organization_id', 'plant_reception_schedule_id', 'kind',
    'slot_start_at', 'slot_end_at', 'previous_start_at', 'previous_end_at',
    'notified_by', 'notified_at',
])]
class PlantReceptionScheduleNotification extends Model
{
    /** @use HasFactory<PlantReceptionScheduleNotificationFactory> */
    use HasFactory, HasUuid;

    public const KIND_SCHEDULED = 'SCHEDULED';

    public const KIND_CHANGED = 'CHANGED';

    public const KIND_CANCELLED = 'CANCELLED';

    protected function casts(): array
    {
        return [
            'slot_start_at' => 'datetime',
            'slot_end_at' => 'datetime',
            'previous_start_at' => 'datetime',
            'previous_end_at' => 'datetime',
            'notified_at' => 'datetime',
            'is_migrated' => 'boolean',
        ];
    }

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(PlantReceptionSchedule::class, 'plant_reception_schedule_id');
    }

    public function notifiedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'notified_by');
    }

    public function recipients(): HasMany
    {
        return $this->hasMany(PlantReceptionScheduleNotificationRecipient::class, 'notification_id')->orderBy('id');
    }
}
