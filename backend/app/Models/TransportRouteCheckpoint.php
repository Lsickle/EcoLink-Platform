<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Database\Factories\TransportRouteCheckpointFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Spec 014 (data-model §1, research R1/R2): marca de paso de un recorrido --
 * llegada (`ARRIVAL`) o salida (`DEPARTURE`) de una parada, o salida del
 * punto de inicio (`transport_route_stop_id` NULL, FR-001).
 *
 * Solo inserción (RN-187): no hay `updated_at` y el trigger
 * `transport_route_checkpoints_append_only` solo deja anular una vez
 * (`voided_*`, FR-014). La anulación la escribe el servicio con forceFill;
 * esas columnas no van en $fillable. Una marca es *vigente* si
 * `voided_at IS NULL` (scope `active()`).
 */
#[Fillable([
    'tenant_organization_id', 'transport_route_id', 'transport_route_stop_id',
    'checkpoint_type', 'recorded_at', 'recorded_by', 'source',
])]
class TransportRouteCheckpoint extends Model
{
    /** @use HasFactory<TransportRouteCheckpointFactory> */
    use HasFactory, HasUuid;

    public const UPDATED_AT = null;

    public const TYPE_ARRIVAL = 'ARRIVAL';

    public const TYPE_DEPARTURE = 'DEPARTURE';

    public const SOURCE_USER = 'USER';

    /** FR-026: completada al desplegar, sin autor. */
    public const SOURCE_BACKFILL = 'BACKFILL';

    protected function casts(): array
    {
        return [
            'recorded_at' => 'datetime',
            'device_captured_at' => 'datetime',
            'voided_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public function route(): BelongsTo
    {
        return $this->belongsTo(TransportRoute::class, 'transport_route_id');
    }

    public function stop(): BelongsTo
    {
        return $this->belongsTo(TransportRouteStop::class, 'transport_route_stop_id');
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function voidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by');
    }

    /** Marcas vigentes (sin anular). */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('voided_at');
    }

    public function isVoided(): bool
    {
        return $this->voided_at !== null;
    }
}
