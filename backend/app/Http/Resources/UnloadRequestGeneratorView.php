<?php

namespace App\Http\Resources;

use App\Models\PlantReceptionSchedule;
use App\Models\TransportPersonnel;
use App\Models\UnloadRequest;
use App\Models\UnloadRequestItem;

/**
 * Spec 012 (FR-018a, D4, D9, research R16, T060): la Solicitud de Descargue
 * agrupada de un recorrido tal como la ve UNO de sus Generadores. Se arma
 * DESDE CERO -- nunca filtrando la respuesta completa con `makeHidden` -- para
 * que un campo nuevo no se filtre por accidente (aislamiento entre
 * organizaciones, SC-004).
 *
 *   - `items`: solo sus líneas, cada una con su propia `origin_branch`
 *     ({id, name}); `origin_branch`/`origin_organization`: los suyos;
 *   - sin totales ni conteos, recorrido, notas, `metadata`, auditoría ni
 *     decisores;
 *   - transportador, vehículo (placa) y conductor/auxiliar (columnas de la
 *     spec 009), ETA y la cita vigente Programada (fecha, horario, estado);
 *   - sede receptora (nombre, dirección y organización) solo si su solicitud
 *     es del flujo directo; en la cadena NO (D9, máscara de la spec 011).
 */
class UnloadRequestGeneratorView
{
    /**
     * @return array<string, mixed>
     */
    public static function present(UnloadRequest $unloadRequest, int $generatorOrganizationId): array
    {
        $unloadRequest->loadMissing([
            'unloadRequestStatus:id,code,name',
            'carrierOrganization:id,legal_name',
            'vehicle:id,plate_number,vehicle_type_id',
            'vehicle.vehicleType:id,name',
            'transportPersonnel:id,person_id',
            'transportPersonnel.person:'.CollectionRouteResource::PERSON_COLUMNS,
            'assistantPersonnel:id,person_id',
            'assistantPersonnel.person:'.CollectionRouteResource::PERSON_COLUMNS,
            'receivingBranch:id,name,address,organization_id',
            'receivingBranch.organization:id,legal_name',
        ]);

        $lines = UnloadRequestItem::query()
            ->where('unload_request_id', $unloadRequest->id)
            ->where('generator_organization_id', $generatorOrganizationId)
            ->where('is_active', true)
            ->with(['waste:id,name,code', 'originBranch:id,name,organization_id', 'originBranch.organization:id,legal_name', 'generatorOrganization:id,legal_name'])
            ->orderBy('line_number')
            ->get();

        // Spec 014 (US5, contracts §3): residuo agregado en el punto.
        $addedOnSite = UnloadRequestItem::addedOnSiteLineIds($lines);
        $ownBranch = $lines->first()?->originBranch;
        $ownOrganization = $lines->first()?->generatorOrganization;
        $isChain = $unloadRequest->isChainForGenerator($generatorOrganizationId);

        $presented = [
            'id' => $unloadRequest->id,
            'request_number' => $unloadRequest->request_number,
            'is_generator_view' => true,
            'unload_request_status' => $unloadRequest->unloadRequestStatus?->only(['code', 'name']),
            'service_modality' => $unloadRequest->service_modality,
            'estimated_arrival_at' => $unloadRequest->estimated_arrival_at?->toJSON(),
            'submitted_at' => $unloadRequest->submitted_at?->toJSON(),
            'carrier_organization' => $unloadRequest->carrierOrganization?->only(['id', 'legal_name']),
            'vehicle' => $unloadRequest->vehicle === null ? null : [
                'plate_number' => $unloadRequest->vehicle->plate_number,
                'vehicle_type' => $unloadRequest->vehicle->vehicleType?->only(['id', 'name']),
            ],
            'transport_personnel' => self::personnel($unloadRequest->transportPersonnel),
            'assistant_personnel' => self::personnel($unloadRequest->assistantPersonnel),
            'origin_branch' => $ownBranch === null ? null : ['id' => $ownBranch->id, 'name' => $ownBranch->name],
            'origin_organization' => $ownOrganization?->only(['id', 'legal_name']),
            'items' => $lines->map(fn (UnloadRequestItem $line) => [
                'id' => $line->id,
                'added_on_site' => in_array($line->id, $addedOnSite, true),
                'line_number' => $line->line_number,
                'waste' => $line->waste?->only(['id', 'name', 'code']),
                'requested_quantity' => CollectionRouteResource::number($line->requested_quantity),
                'unit_of_measure' => $line->unit_of_measure,
                'packaging_type' => $line->packaging_type,
                // Hallazgo de navegador 2026-11-09: la sede de origen de la
                // línea, solo si es del propio Generador (defensa extra: las
                // líneas ya vienen filtradas por `generator_organization_id`).
                'origin_branch' => $line->originBranch !== null && (int) $line->originBranch->organization_id === $generatorOrganizationId
                    ? ['id' => $line->originBranch->id, 'name' => $line->originBranch->name]
                    : null,
            ])->values()->all(),
            'active_reception_schedule' => self::reception($unloadRequest),
        ];

        if (! $isChain && $unloadRequest->receivingBranch !== null) {
            $presented['receiving_branch'] = [
                'id' => $unloadRequest->receivingBranch->id,
                'name' => $unloadRequest->receivingBranch->name,
                'address' => $unloadRequest->receivingBranch->address,
                'organization' => $unloadRequest->receivingBranch->organization?->only(['id', 'legal_name']),
            ];
        }

        return $presented;
    }

    /**
     * @return array{id: int, person: array<string, mixed>|null}|null
     */
    private static function personnel(?TransportPersonnel $personnel): ?array
    {
        return CollectionRouteResource::personnel($personnel);
    }

    /**
     * Solo la cita Programada vigente (el Generador nunca ve un Borrador).
     *
     * @return array{status: string, scheduled_date: string|null, scheduled_start_at: string|null, scheduled_end_at: string|null}|null
     */
    private static function reception(UnloadRequest $unloadRequest): ?array
    {
        $schedule = PlantReceptionSchedule::query()
            ->where('unload_request_id', $unloadRequest->id)
            ->where('is_active', true)
            ->where('status', PlantReceptionSchedule::STATUS_SCHEDULED)
            ->first(['id', 'status', 'scheduled_date', 'scheduled_start_at', 'scheduled_end_at']);

        return $schedule === null ? null : [
            'status' => $schedule->status,
            'scheduled_date' => $schedule->scheduled_date?->toDateString(),
            'scheduled_start_at' => $schedule->scheduled_start_at?->toJSON(),
            'scheduled_end_at' => $schedule->scheduled_end_at?->toJSON(),
        ];
    }
}
