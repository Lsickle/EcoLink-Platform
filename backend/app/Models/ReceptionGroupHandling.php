<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Spec 028 (data-model `reception_group_handlings`; research R1; FR-001 a
 * FR-003): cómo maneja el gestor receptor un grupo (tratamiento + gestor) de
 * una recepción PLATFORM cerrada: Agrupado (un solo residuo, con nombre) o
 * Por residuo. Es el punto de serialización del grupo (`FOR UPDATE`) para
 * tratar, cerrar saldo, comprometer certificados y (spec 027) almacenar.
 *
 * Solo lo escribe `ReceptionGroupHandlingService` / `ReceivedLotProvisioner`
 * con forceFill (sin asignación masiva).
 */
class ReceptionGroupHandling extends Model
{
    public const MODE_GROUPED = 'GROUPED';

    public const MODE_PER_WASTE = 'PER_WASTE';

    public const MODES = [self::MODE_GROUPED, self::MODE_PER_WASTE];

    protected function casts(): array
    {
        return [
            'chosen_at' => 'datetime',
            'version' => 'integer',
        ];
    }

    public function isGrouped(): bool
    {
        return $this->mode === self::MODE_GROUPED;
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(UnloadReceptionGroup::class, 'unload_reception_group_id');
    }

    public function lots(): HasMany
    {
        return $this->hasMany(ReceivedLot::class);
    }

    public function chosenBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'chosen_by');
    }
}
