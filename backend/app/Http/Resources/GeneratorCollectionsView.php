<?php

namespace App\Http\Resources;

use App\Models\PlantReceptionSchedule;
use App\Models\TransportRouteStop;
use App\Models\TransportSchedule;
use App\Models\TransportScheduleItem;
use App\Models\UnloadRequest;
use App\Models\UnloadRequestItem;
use App\Models\WasteServiceRequest;

/**
 * Spec 012 (FR-018, FR-018a, D9, research R3, T057): las recolecciones de una
 * Solicitud de Cargue tal como las ve su GENERADOR dueño. Se arma desde cero
 * (aislamiento entre organizaciones):
 *   - por recolección: fecha, franja, estado, placa, nombre del conductor y
 *     sus residuos con cantidad programada y real;
 *   - la recepción en planta (cita Programada vigente: fecha, horario y
 *     estado; nunca un Borrador);
 *   - la planta (nombre y dirección) SOLO en el flujo directo; en la cadena
 *     no (D9, máscara de la spec 011);
 *   - sin código de recorrido, otras paradas, otras solicitudes ni `flow_type`.
 * Cubre también las programaciones viejas (Calendario). Un Borrador (o una
 * programación vieja aún sin confirmar) no se muestra, ni una Cancelada que
 * nunca llegó a Confirmada.
 */
class GeneratorCollectionsView
{
    private const VISIBLE_STATUSES = ['CONF', 'EJEC', 'FIN', 'CANC'];

    /**
     * @return list<array<string, mixed>>
     */
    public static function present(WasteServiceRequest $serviceRequest): array
    {
        $isDirect = $serviceRequest->effectiveFlowType() === WasteServiceRequest::FLOW_DIRECT;

        $schedules = TransportSchedule::query()
            ->where('waste_service_request_id', $serviceRequest->id)
            ->whereHas('transportStatus', fn ($query) => $query->whereIn('code', self::VISIBLE_STATUSES))
            // /code-review 2026-11-09 (MEDIO 2): una Cancelada solo se muestra
            // si antes llegó a Confirmada (rastro `TRANSPORT_SCHEDULE_CONF` en
            // `workflow_logs`); la de un Borrador cancelado nunca se le avisó.
            ->where(fn ($query) => $query
                ->whereHas('transportStatus', fn ($status) => $status->where('code', '!=', 'CANC'))
                ->orWhereExists(fn ($logs) => $logs->selectRaw('1')
                    ->from('workflow_logs')
                    ->where('workflow_logs.process_type', 'TRANSPORT_SCHEDULE')
                    ->whereColumn('workflow_logs.process_id', 'transport_schedules.id')
                    ->where('workflow_logs.new_status', 'CONF')))
            ->with([
                'transportStatus:id,code',
                'vehicle:id,plate_number',
                'transportPersonnel:id,person_id',
                'transportPersonnel.person:id,full_name',
                'destinationBranch:id,name,address',
                'routeStop:id,transport_route_id,transport_schedule_id,execution_status,not_collected_reason,unload_stop_id',
                'routeStop.transportRoute:id,route_kind',
                'items' => fn ($query) => $query->withTrashed()->select(['id', 'transport_schedule_id', 'waste_service_request_item_id', 'scheduled_quantity', 'actual_quantity', 'is_active', 'deleted_at']),
            ])
            ->orderBy('scheduled_pickup_at')
            ->get();

        return $schedules->map(function (TransportSchedule $schedule) use ($isDirect) {
            $stop = $schedule->routeStop?->transportRoute?->isTrip() ? $schedule->routeStop : null;

            $presented = [
                'transport_schedule_id' => $schedule->id,
                'date' => $schedule->scheduled_pickup_at?->setTimezone('America/Bogota')->toDateString(),
                'pickup_window_start' => $schedule->pickup_window_start?->toJSON(),
                'pickup_window_end' => $schedule->pickup_window_end?->toJSON(),
                'status' => self::status($schedule, $stop),
                'vehicle' => $schedule->vehicle === null ? null : ['plate_number' => $schedule->vehicle->plate_number],
                'driver' => $schedule->transportPersonnel?->person === null ? null : ['full_name' => $schedule->transportPersonnel->person->full_name],
                'items' => $schedule->items
                    ->filter(fn (TransportScheduleItem $item) => $item->deleted_at === null)
                    ->map(fn (TransportScheduleItem $item) => [
                        'waste_service_request_item_id' => $item->waste_service_request_item_id,
                        'scheduled_quantity' => CollectionRouteResource::number($item->scheduled_quantity),
                        'actual_quantity' => CollectionRouteResource::number($item->actual_quantity),
                    ])->values()->all(),
                'not_collected_reason' => $stop?->execution_status === TransportRouteStop::STATUS_NOT_COLLECTED ? $stop->not_collected_reason : null,
                'reception' => self::reception($schedule),
            ];

            // D9: en la cadena (y la delegada) la planta no se revela.
            if ($isDirect) {
                $presented['plant'] = $schedule->destinationBranch === null ? null : [
                    'name' => $schedule->destinationBranch->name,
                    'address' => $schedule->destinationBranch->address,
                ];
            }

            return $presented;
        })->values()->all();
    }

    private static function status(TransportSchedule $schedule, ?TransportRouteStop $stop): string
    {
        return match ($schedule->transportStatus?->code) {
            'EJEC' => 'IN_ROUTE',
            'FIN' => 'COLLECTED',
            'CANC' => $stop?->execution_status === TransportRouteStop::STATUS_NOT_COLLECTED ? 'NOT_COLLECTED' : 'CANCELLED',
            default => 'CONFIRMED',
        };
    }

    /**
     * La cita vigente de la Solicitud de Descargue de su planta: la del
     * recorrido (por sus líneas) o, en el flujo viejo, la de la programación.
     * Solo una cita Programada (el lado que pide nunca ve un Borrador).
     *
     * @return array{status: string, date: string|null, start_at: string|null, end_at: string|null}|null
     */
    private static function reception(TransportSchedule $schedule): ?array
    {
        $unloadRequestId = UnloadRequestItem::query()
            ->whereIn('transport_schedule_item_id', $schedule->items->pluck('id'))
            ->where('is_active', true)
            ->value('unload_request_id')
            ?? UnloadRequest::query()->where('transport_schedule_id', $schedule->id)->value('id');

        if ($unloadRequestId === null) {
            return null;
        }

        $reception = PlantReceptionSchedule::query()
            ->where('unload_request_id', $unloadRequestId)
            ->where('is_active', true)
            ->where('status', PlantReceptionSchedule::STATUS_SCHEDULED)
            ->first(['id', 'status', 'scheduled_date', 'scheduled_start_at', 'scheduled_end_at']);

        return $reception === null ? null : [
            'status' => $reception->status,
            'date' => $reception->scheduled_date?->toDateString(),
            'start_at' => $reception->scheduled_start_at?->toJSON(),
            'end_at' => $reception->scheduled_end_at?->toJSON(),
        ];
    }
}
