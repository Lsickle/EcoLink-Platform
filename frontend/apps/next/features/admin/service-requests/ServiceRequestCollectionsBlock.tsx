import { Badge } from '@/components/ui/badge'
import { Card, CardContent } from '@/components/ui/card'
import type { ServiceRequestCollection, ServiceRequestSchedulingStatus } from 'app/features/admin/api'
import { formatDate } from 'app/features/admin/formatDate'
import { formatQuantity, formatWindow } from '../collection-routes/collectionRouteFormat'

const COLLECTION_STATUS: Record<ServiceRequestCollection['status'], { label: string; variant: 'default' | 'secondary' | 'destructive' | 'outline' }> = {
  CONFIRMED: { label: 'Confirmada', variant: 'default' },
  IN_ROUTE: { label: 'En ruta', variant: 'default' },
  COLLECTED: { label: 'Recogida', variant: 'outline' },
  NOT_COLLECTED: { label: 'No recogida', variant: 'destructive' },
  CANCELLED: { label: 'Cancelada', variant: 'destructive' },
}

// Estados de la cita (spec 010); el Generador solo recibe citas Programadas.
const RECEPTION_STATUS: Record<string, string> = {
  SCHEDULED: 'Programada',
  CANCELLED: 'Cancelada',
}

export const SCHEDULING_STATUS_LABEL: Record<ServiceRequestSchedulingStatus, string> = {
  UNSCHEDULED: 'Sin programar',
  PARTIAL: 'Programada parcialmente',
  SCHEDULED: 'Programada',
}

/**
 * Spec 012 (FR-018, FR-018a, D9): recolecciones de la Solicitud de Cargue
 * tal como las ve su Generador dueño (`collections[]` de `show()`): fecha,
 * franja, estado, placa y conductor, sus residuos y la recepción en planta.
 * La planta (nombre y dirección) solo llega en el flujo directo: si el
 * backend no la manda (cadena), no se muestra nada que la delate.
 */
export function ServiceRequestCollectionsBlock({
  collections,
  wasteNames,
}: {
  collections: ServiceRequestCollection[]
  /** Nombre del residuo por `waste_service_request_item_id`. */
  wasteNames: Record<number, string>
}) {
  return (
    <section aria-label="Recolecciones">
      <Card>
        <CardContent className="flex flex-col gap-3">
          <h3 className="border-b border-border pb-3 text-sm font-semibold">Recolecciones</h3>
          {collections.length === 0 ? (
            <p className="text-sm text-muted-foreground">Todavía no hay recolecciones confirmadas para esta solicitud.</p>
          ) : (
            <ul className="flex flex-col gap-3">
              {collections.map((collection) => {
                const status = COLLECTION_STATUS[collection.status] ?? { label: '—', variant: 'outline' as const }
                return (
                  <li key={collection.transport_schedule_id} className="flex flex-col gap-1.5 rounded-lg border border-border p-3 text-sm">
                    <div className="flex flex-wrap items-center gap-2">
                      <span className="font-medium">{collection.date ? formatDate(collection.date) : '—'}</span>
                      <span>{formatWindow(collection.pickup_window_start, collection.pickup_window_end)}</span>
                      <Badge variant={status.variant}>{status.label}</Badge>
                    </div>
                    <dl className="grid gap-x-4 gap-y-1 sm:grid-cols-2">
                      <div className="flex gap-1">
                        <dt className="text-muted-foreground">Vehículo:</dt>
                        <dd>{collection.vehicle?.plate_number ?? '—'}</dd>
                      </div>
                      <div className="flex gap-1">
                        <dt className="text-muted-foreground">Conductor:</dt>
                        <dd>{collection.driver?.full_name ?? '—'}</dd>
                      </div>
                    </dl>
                    <ul className="ml-4 list-disc">
                      {collection.items.map((item) => (
                        <li key={item.waste_service_request_item_id}>
                          {wasteNames[item.waste_service_request_item_id] ?? 'Residuo'} · {formatQuantity(item.scheduled_quantity)}
                          {item.actual_quantity !== null && ` · recogido: ${formatQuantity(item.actual_quantity)}`}
                        </li>
                      ))}
                    </ul>
                    {collection.not_collected_reason && <span>Motivo: {collection.not_collected_reason}</span>}
                    {collection.reception && (
                      <span>
                        {`Recepción en planta: ${collection.reception.date ? formatDate(collection.reception.date) : '—'}, ${formatWindow(
                          collection.reception.start_at,
                          collection.reception.end_at
                        )} (${RECEPTION_STATUS[collection.reception.status] ?? 'Programada'})`}
                      </span>
                    )}
                    {collection.plant && (
                      <span className="text-muted-foreground">
                        {collection.plant.name}
                        {collection.plant.address ? ` · ${collection.plant.address}` : ''}
                      </span>
                    )}
                  </li>
                )
              })}
            </ul>
          )}
        </CardContent>
      </Card>
    </section>
  )
}
