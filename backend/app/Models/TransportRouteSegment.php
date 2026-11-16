<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Carbon\CarbonInterface;
use Database\Factories\TransportRouteSegmentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Spec 016 (data-model §1, research R1, FR-011): tramo de un recorrido -- el
 * período con un vehículo y una tripulación. `START` al salir del inicio
 * (`CollectionRouteExecution::start`), `TRANSFER` (transbordo, decisión 2) o
 * `CREW_CHANGE` (cambio de conductor o auxiliar, decisión 3) al reasignar En
 * ruta (`CollectionRouteReassignment`). El vigente es el de mayor `sequence`.
 *
 * Solo inserción: no hay `updated_at` y el trigger
 * `transport_route_segments_append_only` rechaza UPDATE y DELETE.
 */
#[Fillable([
    'tenant_organization_id', 'transport_route_id', 'sequence', 'kind', 'vehicle_id',
    'transport_personnel_id', 'assistant_personnel_id', 'started_at', 'recorded_by', 'reason', 'source',
])]
class TransportRouteSegment extends Model
{
    /** @use HasFactory<TransportRouteSegmentFactory> */
    use HasFactory, HasUuid;

    public const UPDATED_AT = null;

    public const KIND_START = 'START';

    /** Decisión 2: cambia el vehículo en plena ruta. */
    public const KIND_TRANSFER = 'TRANSFER';

    /** Decisión 3: cambia el conductor o el auxiliar, mismo vehículo. */
    public const KIND_CREW_CHANGE = 'CREW_CHANGE';

    public const SOURCE_USER = 'USER';

    /** Migración `2026_11_15_000002`: completado al desplegar, sin autor. */
    public const SOURCE_BACKFILL = 'BACKFILL';

    protected function casts(): array
    {
        return [
            'sequence' => 'integer',
            'started_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    /**
     * Abre el tramo siguiente del recorrido con sus recursos VIGENTES (las
     * columnas del recorrido ya actualizadas). El llamador tiene el recorrido
     * bloqueado (`lockForUpdate()`), así que la secuencia no colisiona.
     */
    public static function openFor(TransportRoute $route, string $kind, User $actor, CarbonInterface $startedAt, ?string $reason = null): self
    {
        $sequence = (int) self::query()->where('transport_route_id', $route->id)->max('sequence') + 1;

        return self::query()->create([
            'tenant_organization_id' => $route->organization_id,
            'transport_route_id' => $route->id,
            'sequence' => $sequence,
            'kind' => $kind,
            'vehicle_id' => $route->vehicle_id,
            'transport_personnel_id' => $route->transport_personnel_id,
            'assistant_personnel_id' => $route->assistant_personnel_id,
            'started_at' => $startedAt,
            'recorded_by' => $actor->id,
            'reason' => $reason,
            'source' => self::SOURCE_USER,
        ]);
    }

    /**
     * Spec 016 (decisión 2, R5): transbordos del recorrido, en orden, con la
     * placa del tramo anterior (`from_plate`), la nueva, la hora y el
     * conductor nuevo. `$after` limita a los de `started_at` posterior
     * (estricto) a esa hora (el detalle del manifiesto de cargue); sin él,
     * todos (el snapshot del MDE).
     *
     * Aclaración 10 (2026-11-15): sin el motivo. Lo consumen documentos que
     * ven terceros (Generador, planta); el motivo solo va en `segments` del
     * recorrido (transportador) y en la auditoría.
     *
     * @return list<array{from_plate: string|null, to_plate: string|null, at: CarbonInterface|null, new_driver_name: string|null}>
     */
    public static function transfersOf(int $routeId, ?CarbonInterface $after = null): array
    {
        $segments = self::query()
            ->where('transport_route_id', $routeId)
            ->orderBy('sequence')
            ->with(['vehicle:id,plate_number', 'driver:id,person_id', 'driver.person:id,full_name'])
            ->get();

        $transfers = [];
        $previous = null;

        foreach ($segments as $segment) {
            if ($segment->kind === self::KIND_TRANSFER && ($after === null || $segment->started_at->greaterThan($after))) {
                $transfers[] = [
                    'from_plate' => $previous?->vehicle?->plate_number,
                    'to_plate' => $segment->vehicle?->plate_number,
                    'at' => $segment->started_at,
                    'new_driver_name' => $segment->driver?->person?->full_name,
                ];
            }

            $previous = $segment;
        }

        return $transfers;
    }

    public function route(): BelongsTo
    {
        return $this->belongsTo(TransportRoute::class, 'transport_route_id');
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class)->withTrashed();
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(TransportPersonnel::class, 'transport_personnel_id')->withTrashed();
    }

    public function assistant(): BelongsTo
    {
        return $this->belongsTo(TransportPersonnel::class, 'assistant_personnel_id')->withTrashed();
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
