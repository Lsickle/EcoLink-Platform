<?php

namespace App\Http\Resources;

use App\Models\TransportRoute;
use App\Models\TransportRouteStop;
use App\Models\TransportScheduleItem;
use App\Models\WasteServiceRequest;

/**
 * Spec 012 (FR-016, SC-004, research R3, T044): lo que ve el Gestor de una
 * solicitud de CADENA del recorrido del Subgestor. Se arma DESDE CERO -- nunca
 * filtrando la vista completa con `makeHidden` -- para que un campo nuevo no
 * se filtre por accidente (aislamiento entre organizaciones).
 *
 *   - cabecera: fecha, salida, estado, vehículo (id, placa, tipo), conductor
 *     y auxiliar (columnas de la spec 009);
 *   - solo SUS recolecciones (cadena y su `gestor_organization_id`) y SUS
 *     descargues (sedes suyas), renumeradas 1..n;
 *   - sin versión, km, carga a bordo, advertencias, conteos, base ni nada de
 *     otras solicitudes: revelarían lo de otros.
 *
 * Spec 012b (FR-014, FR-024, research R7, T084): sus recolecciones y sus
 * plantas suman `location` (lat/lng solo CONFIRMED). Nunca la base, la
 * geometría de los tramos (pasa por sedes de otros Generadores) ni km.
 */
class CollectionRouteReadOnlyView
{
    /**
     * @return array<string, mixed>
     */
    public static function present(TransportRoute $route, int $gestorOrganizationId): array
    {
        $route->loadMissing([
            'transportStatus:id,code,name',
            'vehicle:id,plate_number,vehicle_type_id',
            'driver:id,person_id',
            'driver.person:'.CollectionRouteResource::PERSON_COLUMNS,
            'assistant:id,person_id',
            'assistant.person:'.CollectionRouteResource::PERSON_COLUMNS,
        ]);

        $stops = $route->stops()->with([
            'transportSchedule:id,waste_service_request_id,source_branch_id,pickup_window_start,pickup_window_end',
            'transportSchedule.wasteServiceRequest:id,request_code,flow_type,gestor_organization_id',
            'transportSchedule.sourceBranch:id,name,address,location_status,latitude,longitude',
            'transportSchedule.items:id,transport_schedule_id,waste_id,scheduled_quantity,measurement_unit_id,actual_quantity',
            'transportSchedule.items.waste:id,name,code',
            'transportSchedule.items.measurementUnit:id,code',
            'unloadBranch:id,name,address,organization_id,location_status,latitude,longitude',
            'unloadRequest:id,request_number',
        ])->get();

        $visible = $stops->filter(fn (TransportRouteStop $stop) => $stop->isPickup()
            ? self::isOwnChainPickup($stop, $gestorOrganizationId)
            : (int) $stop->unloadBranch?->organization_id === $gestorOrganizationId)
            ->values();

        return [
            'id' => $route->id,
            'route_code' => $route->route_code,
            'read_only' => true,
            'view' => CollectionRouteResource::VIEW_CHAIN,
            'status' => $route->transportStatus === null ? null : ['code' => $route->transportStatus->code, 'name' => $route->transportStatus->name],
            'route_date' => $route->route_date?->toDateString(),
            'departure_at' => $route->departure_at?->toJSON(),
            'vehicle' => $route->vehicle === null ? null : [
                'id' => $route->vehicle->id,
                'plate_number' => $route->vehicle->plate_number,
                'vehicle_type_id' => $route->vehicle->vehicle_type_id,
            ],
            'driver' => CollectionRouteResource::personnel($route->driver),
            'assistant' => CollectionRouteResource::personnel($route->assistant),
            'stops' => $visible->map(fn (TransportRouteStop $stop, int $index) => self::stop($stop, $index + 1))->all(),
        ];
    }

    private static function isOwnChainPickup(TransportRouteStop $stop, int $gestorOrganizationId): bool
    {
        $serviceRequest = $stop->transportSchedule?->wasteServiceRequest;

        return $serviceRequest !== null
            && $serviceRequest->flow_type === WasteServiceRequest::FLOW_CHAIN
            && (int) $serviceRequest->gestor_organization_id === $gestorOrganizationId;
    }

    /**
     * @return array<string, mixed>
     */
    private static function stop(TransportRouteStop $stop, int $sequence): array
    {
        if (! $stop->isPickup()) {
            return [
                'stop_sequence' => $sequence,
                'stop_type' => $stop->stop_type,
                'execution_status' => $stop->execution_status,
                'unload_branch' => ['id' => $stop->unloadBranch->id, 'name' => $stop->unloadBranch->name, 'address' => $stop->unloadBranch->address, 'location' => $stop->unloadBranch->locationPayload()],
                'planned_arrival_at' => $stop->planned_arrival_at?->toJSON(),
                'unload_request' => $stop->unloadRequest === null ? null : ['id' => $stop->unloadRequest->id, 'request_number' => $stop->unloadRequest->request_number],
            ];
        }

        $schedule = $stop->transportSchedule;

        return [
            'stop_sequence' => $sequence,
            'stop_type' => $stop->stop_type,
            'execution_status' => $stop->execution_status,
            'service_request' => ['id' => $schedule->wasteServiceRequest->id, 'request_code' => $schedule->wasteServiceRequest->request_code],
            'branch' => $schedule->sourceBranch === null ? null : ['id' => $schedule->sourceBranch->id, 'name' => $schedule->sourceBranch->name, 'address' => $schedule->sourceBranch->address, 'location' => $schedule->sourceBranch->locationPayload()],
            'pickup_window_start' => $schedule->pickup_window_start?->toJSON(),
            'pickup_window_end' => $schedule->pickup_window_end?->toJSON(),
            'items' => $schedule->items->map(fn (TransportScheduleItem $item) => [
                'waste' => $item->waste === null ? null : ['name' => $item->waste->name, 'code' => $item->waste->code],
                'scheduled_quantity' => CollectionRouteResource::number($item->scheduled_quantity),
                'measurement_unit' => $item->measurementUnit === null ? null : ['code' => $item->measurementUnit->code],
                'actual_quantity' => CollectionRouteResource::number($item->actual_quantity),
            ])->values()->all(),
        ];
    }
}
