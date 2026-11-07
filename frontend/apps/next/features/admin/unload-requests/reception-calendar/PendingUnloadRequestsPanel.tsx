import type { Ref } from 'react'
import { GripVertical } from 'lucide-react'
import { Badge } from '@/components/ui/badge'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import type { AdminUnloadRequest } from 'app/features/admin/api'
import { cn } from '@/lib/utils'

// Hora LOCAL del navegador (FR-019), no `formatDate()` (que fuerza UTC).
const DESIRED_ARRIVAL_FORMATTER = new Intl.DateTimeFormat('es-CO', {
  weekday: 'short',
  day: '2-digit',
  month: 'short',
  hour: '2-digit',
  minute: '2-digit',
})

const QUANTITY_FORMATTER = new Intl.NumberFormat('es-CO', { maximumFractionDigits: 2 })

function formatDesiredArrival(value: string | null): string | null {
  if (!value) return null
  const date = new Date(value)
  return Number.isNaN(date.getTime()) ? null : DESIRED_ARRIVAL_FORMATTER.format(date)
}

function formatQuantity(request: AdminUnloadRequest): string {
  if (request.total_quantity == null || request.total_quantity === '') return '—'
  const value = Number(request.total_quantity)
  const amount = Number.isFinite(value) ? QUANTITY_FORMATTER.format(value) : String(request.total_quantity)
  return request.unit_of_measure ? `${amount} ${request.unit_of_measure}` : amount
}

export interface PendingUnloadRequestsPanelProps {
  requests: AdminUnloadRequest[]
  highlightedRequestId: number | null
  /** Resalta en el calendario la fecha deseada del Generador (US1, escenario 2); `null` la quita. */
  onHighlight: (requestId: number | null) => void
  /** Contenedor donde se ancla `Draggable` (`itemSelector: '.pending-unload-request-card'`). */
  panelRef?: Ref<HTMLUListElement>
}

/**
 * Panel lateral del Calendario de Recepciones (spec 010, FR-008): solicitudes
 * de AUTOTRANSPORTE Aprobadas de la sede que todavía no tienen cita vigente
 * (decisión 5). Cada tarjeta se arrastra al calendario; el `data-event` lleva
 * `duration: '01:00'` para que la cita nazca de 1 hora (decisión 3).
 */
export function PendingUnloadRequestsPanel({
  requests,
  highlightedRequestId,
  onHighlight,
  panelRef,
}: PendingUnloadRequestsPanelProps) {
  return (
    <Card className="w-full shrink-0 lg:w-80">
      <CardHeader className="flex flex-row items-center justify-between">
        <CardTitle className="text-base">Pendientes de programar</CardTitle>
        <Badge variant="secondary">{requests.length}</Badge>
      </CardHeader>
      <CardContent className="flex flex-col gap-2">
        {requests.length > 0 ? (
          <p className="text-xs text-muted-foreground">
            Arrastre una solicitud al calendario para crear una cita de 1 hora en Borrador.
          </p>
        ) : (
          <p className="text-sm text-muted-foreground">
            No hay solicitudes de autotransporte pendientes de programar en esta sede.
          </p>
        )}
        {/* La lista queda montada aunque esté vacía: `Draggable` se ancla a ella al montar el workspace. */}
        <ul ref={panelRef} className="flex flex-col gap-2" aria-label="Solicitudes pendientes de programar">
          {requests.map((request) => {
              const generator = request.origin_organization?.legal_name ?? '—'
              const desiredArrival = formatDesiredArrival(request.estimated_arrival_at)
              return (
                <li
                  key={request.id}
                  tabIndex={0}
                  className={cn(
                    'pending-unload-request-card flex cursor-grab items-start gap-2 rounded-lg border border-l-4 border-l-primary bg-background p-3 shadow-xs outline-none transition-colors hover:bg-muted/50 focus-visible:ring-2 focus-visible:ring-ring active:cursor-grabbing',
                    highlightedRequestId === request.id && 'bg-muted/50'
                  )}
                  data-request-id={request.id}
                  data-event={JSON.stringify({
                    requestId: request.id,
                    title: `${request.request_number} · ${generator}`,
                    duration: '01:00',
                  })}
                  onMouseEnter={() => onHighlight(request.id)}
                  onMouseLeave={() => onHighlight(null)}
                  onFocus={() => onHighlight(request.id)}
                  onBlur={() => onHighlight(null)}
                >
                  <GripVertical className="mt-0.5 size-4 shrink-0 text-muted-foreground" aria-hidden="true" />
                  <div className="flex min-w-0 flex-col gap-0.5">
                    <p className="text-sm font-medium">{request.request_number}</p>
                    <p className="truncate text-xs text-muted-foreground">{generator}</p>
                    <p className="text-xs text-muted-foreground">
                      {formatQuantity(request)} · Vehículo: {request.vehicle?.plate_number ?? '—'}
                    </p>
                    <p className={cn('text-xs', desiredArrival ? 'text-primary' : 'text-muted-foreground')}>
                      {desiredArrival ? `Llegada deseada: ${desiredArrival}` : 'Sin fecha deseada'}
                    </p>
                  </div>
                </li>
              )
            })}
        </ul>
      </CardContent>
    </Card>
  )
}
