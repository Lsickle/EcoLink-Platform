<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Database\Factories\TransportRouteStopFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

// Módulo Programación Logística (CU-059/CU-060): ver docblock de la
// migración create_transport_route_stops_table para el detalle completo.
//
// Spec 012 (research R1/R6/R12): una parada de un recorrido es una
// recolección (`PICKUP`, con su `transport_schedule`) o un descargue
// (`UNLOAD`, con la planta). `unload_stop_id`, `unload_request_id` y la
// ejecución los fija el servidor (forceFill), no van en $fillable.
#[Fillable(['transport_route_id', 'transport_schedule_id', 'stop_sequence', 'observations'])]
class TransportRouteStop extends Model
{
    /** @use HasFactory<TransportRouteStopFactory> */
    use HasFactory, HasUuid;

    public const TYPE_PICKUP = 'PICKUP';

    public const TYPE_UNLOAD = 'UNLOAD';

    /** Spec 012b (FR-010): origen del km del tramo que llega a la parada. */
    public const KM_CALCULATED = 'CALCULATED';

    public const KM_MANUAL = 'MANUAL';

    public const STATUS_PENDING = 'PENDING';

    public const STATUS_COLLECTED = 'COLLECTED';

    public const STATUS_NOT_COLLECTED = 'NOT_COLLECTED';

    public const STATUS_CANCELLED = 'CANCELLED';

    public const STATUS_UNLOADED = 'UNLOADED';

    public const STATUS_SKIPPED = 'SKIPPED';

    /** Estados que cuentan como "resuelta" (FR-029, FR-030). */
    public const RESOLVED_STATUSES = [self::STATUS_COLLECTED, self::STATUS_NOT_COLLECTED, self::STATUS_CANCELLED, self::STATUS_UNLOADED, self::STATUS_SKIPPED];

    protected function casts(): array
    {
        return [
            'stop_sequence' => 'integer',
            'planned_arrival_at' => 'datetime',
            'leg_km' => 'decimal:2',
            'executed_at' => 'datetime',
            'leg_duration_seconds' => 'integer',
            'leg_calculated_at' => 'datetime',
        ];
    }

    public function transportRoute(): BelongsTo
    {
        return $this->belongsTo(TransportRoute::class);
    }

    public function transportSchedule(): BelongsTo
    {
        return $this->belongsTo(TransportSchedule::class);
    }

    /** En recolecciones: el descargue asignado (FR-004). */
    public function unloadStop(): BelongsTo
    {
        return $this->belongsTo(self::class, 'unload_stop_id');
    }

    /** En descargues: las recolecciones que bajan aquí. */
    public function assignedPickups(): HasMany
    {
        return $this->hasMany(self::class, 'unload_stop_id');
    }

    /** Spec 014 (FR-003): llegada y salida de la parada, vigentes y anuladas. */
    public function checkpoints(): HasMany
    {
        return $this->hasMany(TransportRouteCheckpoint::class);
    }

    /** Spec 015 (R1): recepción del punto de descargue (solo UNLOAD). */
    public function unloadReception(): HasOne
    {
        return $this->hasOne(UnloadReception::class);
    }

    public function unloadBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'unload_branch_id');
    }

    public function unloadRequest(): BelongsTo
    {
        return $this->belongsTo(UnloadRequest::class);
    }

    public function isPickup(): bool
    {
        return $this->stop_type === self::TYPE_PICKUP;
    }

    public function isResolved(): bool
    {
        return in_array($this->execution_status, self::RESOLVED_STATUSES, true);
    }
}
