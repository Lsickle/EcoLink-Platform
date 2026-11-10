import Link from 'next/link'
import { GeoMap } from '@/features/admin/maps/GeoMap'
import type { GeoMapMarker } from '@/features/admin/maps/types'
import { Badge } from '@/components/ui/badge'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import type { CollectionRouteReadOnly } from 'app/features/admin/api'
import { formatDate } from 'app/features/admin/formatDate'
import {
  executionStatusLabel,
  formatQuantity,
  formatTime,
  formatWindow,
  ROUTE_STATUS_BADGE,
  routeStatusLabel,
} from './collectionRouteFormat'
import { confirmedPoint } from './stopGeo'

/**
 * Spec 012b (FR-014, FR-024, R7, T086): solo las sedes que el backend manda
 * (sus recolecciones y sus plantas, confirmadas), numeradas como la lista
 * renumerada. SIN línea ni base: la línea pasaría por sedes de otros
 * Generadores. No se reconstruye nada que no venga en la respuesta.
 */
function readOnlyMarkers(route: CollectionRouteReadOnly): GeoMapMarker[] {
  return route.stops.flatMap((stop): GeoMapMarker[] => {
    const point = confirmedPoint(stop.stop_type === 'PICKUP' ? stop.branch?.location : stop.unload_branch.location)
    if (!point) return []
    return [
      {
        id: `stop:${stop.stop_sequence}`,
        kind: stop.stop_type === 'PICKUP' ? 'PICKUP' : 'UNLOAD',
        label: String(stop.stop_sequence),
        title: stop.stop_type === 'PICKUP' ? stop.service_request.request_code : stop.unload_branch.name,
        ...point,
      },
    ]
  })
}

/**
 * Spec 012 (US4, FR-016, SC-004): lo que ve el Gestor de una solicitud de
 * cadena del recorrido del Subgestor. El backend ya arma la respuesta desde
 * cero (`CollectionRouteReadOnlyView.php`: solo sus recolecciones y sus
 * descargues, renumerados, sin km, carga, advertencias, conteos ni base);
 * aquí solo se pinta, sin ninguna acción.
 */
export function CollectionRouteReadOnlyView({ route }: { route: CollectionRouteReadOnly }) {
  const markers = readOnlyMarkers(route)
  return (
    <div className="flex flex-col gap-4">
      <Card>
        <CardHeader className="flex flex-row flex-wrap items-center gap-2">
          <CardTitle className="text-base">{route.route_code}</CardTitle>
          <Badge variant={ROUTE_STATUS_BADGE[route.status?.code ?? ''] ?? 'outline'}>{routeStatusLabel(route.status)}</Badge>
          <Badge variant="secondary">Solo lectura</Badge>
        </CardHeader>
        <CardContent>
          <dl className="grid gap-3 text-sm sm:grid-cols-2 lg:grid-cols-4">
            <div>
              <dt className="text-muted-foreground">Fecha</dt>
              <dd>{route.route_date ? formatDate(route.route_date) : '—'}</dd>
            </div>
            <div>
              <dt className="text-muted-foreground">Salida</dt>
              <dd>{formatTime(route.departure_at)}</dd>
            </div>
            <div>
              <dt className="text-muted-foreground">Vehículo</dt>
              <dd>{route.vehicle?.plate_number ?? '—'}</dd>
            </div>
            <div>
              <dt className="text-muted-foreground">Conductor</dt>
              <dd>{route.driver?.person?.full_name ?? '—'}</dd>
            </div>
            <div>
              <dt className="text-muted-foreground">Auxiliar</dt>
              <dd>{route.assistant?.person?.full_name ?? 'Sin auxiliar'}</dd>
            </div>
          </dl>
          <p className="mt-3 text-xs text-muted-foreground">
            Este recorrido lo programa otra organización. Solo se muestran las recolecciones de sus solicitudes y los
            descargues en sus plantas.
          </p>
        </CardContent>
      </Card>

      {markers.length > 0 && (
        <Card>
          <CardHeader>
            <CardTitle className="text-base">Mapa de sus paradas</CardTitle>
          </CardHeader>
          <CardContent>
            <GeoMap ariaLabel="Mapa de sus paradas" markers={markers} />
          </CardContent>
        </Card>
      )}

      <Card>
        <CardHeader>
          <CardTitle className="text-base">Paradas</CardTitle>
        </CardHeader>
        <CardContent>
          <ol className="flex flex-col gap-2">
            {route.stops.map((stop) => {
              const execution = executionStatusLabel(stop.execution_status)
              return (
                <li
                  key={stop.stop_sequence}
                  data-stop-sequence={stop.stop_sequence}
                  className="flex flex-col gap-1 rounded-lg border border-border p-3 text-sm"
                >
                  <div className="flex flex-wrap items-center gap-2">
                    <span className="flex size-6 items-center justify-center rounded-full bg-muted text-xs font-medium">
                      {stop.stop_sequence}
                    </span>
                    <span className="font-medium">{stop.stop_type === 'PICKUP' ? 'Recolección' : 'Descargue'}</span>
                    {execution && <Badge variant="outline">{execution}</Badge>}
                  </div>
                  {stop.stop_type === 'PICKUP' ? (
                    <>
                      <span>{stop.service_request.request_code}</span>
                      <span className="text-muted-foreground">
                        {stop.branch ? `${stop.branch.name}${stop.branch.address ? ` · ${stop.branch.address}` : ''}` : '—'}
                      </span>
                      <span>Franja: {formatWindow(stop.pickup_window_start, stop.pickup_window_end)}</span>
                      <ul className="ml-4 list-disc">
                        {stop.items.map((item, index) => (
                          <li key={index}>
                            {item.waste?.name ?? 'Residuo'} · {formatQuantity(item.scheduled_quantity)} {item.measurement_unit?.code ?? ''}
                            {item.actual_quantity !== null && ` · real: ${formatQuantity(item.actual_quantity)}`}
                          </li>
                        ))}
                      </ul>
                    </>
                  ) : (
                    <>
                      <span>{stop.unload_branch.name}</span>
                      {stop.unload_branch.address && <span className="text-muted-foreground">{stop.unload_branch.address}</span>}
                      <span>Llegada estimada: {formatTime(stop.planned_arrival_at)}</span>
                      {stop.unload_request && (
                        <span>
                          Solicitud de Descargue:{' '}
                          <Link
                            className="text-primary underline-offset-4 hover:underline"
                            href={`/admin/unload-requests/${stop.unload_request.id}`}
                          >
                            {stop.unload_request.request_number}
                          </Link>
                        </span>
                      )}
                    </>
                  )}
                </li>
              )
            })}
          </ol>
        </CardContent>
      </Card>
    </div>
  )
}
