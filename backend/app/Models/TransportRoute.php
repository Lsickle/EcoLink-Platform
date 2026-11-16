<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Database\Factories\TransportRouteFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

// Módulo Programación Logística (CU-059/CU-060): ver docblock de la
// migración create_transport_routes_table para el detalle completo.
//
// Spec 012 (research R1): `route_kind = TRIP` es un recorrido de recolección
// del planificador (vehículo, conductor, base, estado, versión); `GROUP` es
// la agrupación del Tablero de Despacho, sin cambios. Las columnas del
// recorrido (estado, recursos, totales, versión, auditoría) NO van en
// $fillable: las fija `CollectionRouteEditor`/`CollectionRouteLifecycle`
// con forceFill(), nunca por asignación masiva de un input.
#[Fillable([
    'organization_id', 'route_code', 'name', 'route_date', 'observations',
    'is_active', 'metadata', 'created_by', 'updated_by',
])]
class TransportRoute extends Model
{
    /** @use HasFactory<TransportRouteFactory> */
    use HasFactory, HasUuid, SoftDeletes;

    public const KIND_GROUP = 'GROUP';

    public const KIND_TRIP = 'TRIP';

    /** Spec 012b (data-model "Estados del cálculo de km"). */
    public const KM_IDLE = 'IDLE';

    public const KM_PENDING = 'PENDING';

    public const KM_DONE = 'DONE';

    public const KM_PARTIAL = 'PARTIAL';

    public const KM_UNAVAILABLE = 'UNAVAILABLE';

    public const KM_QUOTA_EXCEEDED = 'QUOTA_EXCEEDED';

    public const KM_NOT_CONFIGURED = 'NOT_CONFIGURED';

    protected function casts(): array
    {
        return [
            'route_date' => 'date',
            'is_active' => 'boolean',
            'metadata' => 'array',
            'departure_at' => 'datetime',
            'planned_end_at' => 'datetime',
            'return_leg_km' => 'decimal:2',
            'total_km' => 'decimal:2',
            'km_is_partial' => 'boolean',
            'pickup_count' => 'integer',
            'unload_count' => 'integer',
            'planned_max_load_kg' => 'decimal:3',
            'planned_max_load_m3' => 'decimal:3',
            'has_missing_weight' => 'boolean',
            'has_missing_volume' => 'boolean',
            'version' => 'integer',
            'confirmed_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'return_leg_duration_seconds' => 'integer',
            'return_leg_calculated_at' => 'datetime',
            'total_duration_seconds' => 'integer',
            'km_calc_version' => 'integer',
            'km_calc_requested_at' => 'datetime',
            'km_calc_finished_at' => 'datetime',
            'branch_location_changed_at' => 'datetime',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function stops(): HasMany
    {
        return $this->hasMany(TransportRouteStop::class)->orderBy('stop_sequence');
    }

    /** Spec 014 (FR-003): marcas de paso del recorrido, vigentes y anuladas. */
    public function checkpoints(): HasMany
    {
        return $this->hasMany(TransportRouteCheckpoint::class);
    }

    /** Spec 016 (R1, FR-011): tramos del recorrido, en orden; el vigente es el último. */
    public function segments(): HasMany
    {
        return $this->hasMany(TransportRouteSegment::class)->orderBy('sequence');
    }

    public function transportStatus(): BelongsTo
    {
        return $this->belongsTo(TransportStatus::class);
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    /** Conductor (D-PRG-03). */
    public function driver(): BelongsTo
    {
        return $this->belongsTo(TransportPersonnel::class, 'transport_personnel_id');
    }

    public function assistant(): BelongsTo
    {
        return $this->belongsTo(TransportPersonnel::class, 'assistant_personnel_id');
    }

    /** Punto de partida (FR-002). */
    public function startBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'start_branch_id');
    }

    /** Spec 012 (R5): una Solicitud de Descargue por planta visitada. */
    public function unloadRequests(): HasMany
    {
        return $this->hasMany(UnloadRequest::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function scopeTrips(Builder $query): Builder
    {
        return $query->where('route_kind', self::KIND_TRIP);
    }

    public function scopeGroups(Builder $query): Builder
    {
        return $query->where('route_kind', self::KIND_GROUP);
    }

    public function isTrip(): bool
    {
        return $this->route_kind === self::KIND_TRIP;
    }

    public function statusCode(): ?string
    {
        $this->loadMissing('transportStatus');

        return $this->transportStatus?->code;
    }

    /**
     * Eje de aislamiento tenant-vs-platform-staff -- mismo criterio y misma
     * firma que `TransportSchedule::isAccessibleBy()`.
     */
    public function isAccessibleBy(User $actor): bool
    {
        return $actor->isPlatformStaff() || $this->organization_id === $actor->tenant_organization_id;
    }
}
