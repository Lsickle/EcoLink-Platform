'use client'

import { useCallback, useEffect, useMemo, useRef, useState } from 'react'
import Link from 'next/link'
import { useRouter } from 'next/navigation'
import { PlusIcon } from 'lucide-react'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'
import {
  collectionRouteView,
  isChainReadOnlyView,
  fetchCollectionRoute,
  fetchCollectionRouteBoard,
  fetchCollectionRoutes,
  updateCollectionRoute,
  type CollectionRouteBoard,
  type CollectionRouteBoardVehicle,
  type CollectionRouteListRow,
  type CollectionRoutePendingRequest,
  type CollectionRouteReadOnly,
  type CollectionRouteSummary,
} from 'app/features/admin/api'
import { useAuth, useRequireAuth } from 'app/provider/auth'
import { OrganizationSearchSelect } from '../OrganizationSearchSelect'
import { ScheduleDateNavigator, toLocalDateString } from '../transport-schedules/ScheduleDateNavigator'
import { LoadBar } from './LoadBar'
import { NewCollectionRouteDialog } from './NewCollectionRouteDialog'
import { PendingCollectionsPanel } from './PendingCollectionsPanel'
import { formatKm, formatQuantity, formatTime, ROUTE_STATUS_BADGE, routeStatusLabel } from './collectionRouteFormat'
import { splitRouteErrors } from './routeErrors'
import { addPickupsFromPending, headerPayloadFromDetail, stopsFromDetail, toStopPayloads, type EditorStop } from './useCollectionRouteEditor'

const EDITABLE_STATUSES = new Set(['BOR', 'CONF'])

function parseDate(value: string | undefined): Date {
  if (value && /^\d{4}-\d{2}-\d{2}$/.test(value)) {
    const [year, month, day] = value.split('-').map(Number)
    return new Date(year!, month! - 1, day!)
  }
  const today = new Date()
  today.setHours(0, 0, 0, 0)
  return today
}

function plural(count: number, singular: string, pluralWord: string) {
  return `${count} ${count === 1 ? singular : pluralWord}`
}

/**
 * Spec 012 (US2, FR-012, research R10): tablero del día del planificador de
 * recorridos. Un carril por vehículo de la organización que programa, con
 * sus recorridos en orden de salida (estado, paradas, km, máximo de carga
 * frente a la capacidad) y el panel de pendientes para armar recorridos en
 * lote. Grilla propia con Tailwind (FullCalendar resource-timeline es de
 * pago). El backend ya oculta los recorridos cancelados.
 *
 * Al Gestor de una solicitud de cadena se le listan aparte, en solo lectura,
 * los recorridos del Subgestor que la incluyen (FR-016); el Gestor de la
 * cadena no ve los Borradores (decisión del backend).
 */
export function CollectionRouteBoardScreen({
  initialDate,
  initialPanel,
}: {
  initialDate?: string
  /** Spec 017 (T015): `?panel=pending` (tarjeta "Por programar" de Inicio) lleva al panel de pendientes. */
  initialPanel?: 'pending'
}) {
  const router = useRouter()
  const { user } = useAuth()
  const { isAuthorized } = useRequireAuth('transport_schedules.read')
  const isPlatformStaff = Boolean(user?.is_platform_staff)
  const permissions = user?.permissions ?? []
  const canCreate = permissions.includes('transport_schedules.create')
  const canUpdate = permissions.includes('transport_schedules.update')

  const [date, setDate] = useState<Date>(() => parseDate(initialDate))
  const dateString = toLocalDateString(date)

  const [organizationId, setOrganizationId] = useState<number | null>(null)
  const [organizationLabel, setOrganizationLabel] = useState<string | null>(null)
  const needsOrganization = isPlatformStaff && organizationId === null

  const [board, setBoard] = useState<CollectionRouteBoard | null>(null)
  const [readOnlyRoutes, setReadOnlyRoutes] = useState<CollectionRouteReadOnly[]>([])
  const [isLoading, setIsLoading] = useState(true)
  const [loadError, setLoadError] = useState<string | null>(null)
  const [reloadKey, setReloadKey] = useState(0)

  const [newRouteFor, setNewRouteFor] = useState<{ vehicleId: number | null; stops: EditorStop[] } | null>(null)
  const [actionError, setActionError] = useState<string | null>(null)
  const [isWorking, setIsWorking] = useState(false)

  const load = useCallback(() => {
    if (!isAuthorized || needsOrganization) {
      setIsLoading(false)
      return () => {}
    }
    let cancelled = false
    setIsLoading(true)
    Promise.all([
      fetchCollectionRouteBoard({ date: dateString, organizationId: organizationId ?? undefined }),
      fetchCollectionRoutes({ dateFrom: dateString, dateTo: dateString, organizationId: organizationId ?? undefined, perPage: 50 }).catch(
        () => ({ data: [] as never[] })
      ),
    ])
      .then(([boardResult, routesResult]) => {
        if (cancelled) return
        setBoard(boardResult)
        // Spec 016 (contracts/api.md): las filas `view: "chain"` son las de la cadena.
        setReadOnlyRoutes((routesResult.data as CollectionRouteListRow[]).filter((row): row is CollectionRouteReadOnly => collectionRouteView(row) === 'chain'))
        setLoadError(null)
      })
      .catch((error) => {
        if (!cancelled) setLoadError(error instanceof Error ? error.message : 'Error inesperado.')
      })
      .finally(() => {
        if (!cancelled) setIsLoading(false)
      })
    return () => {
      cancelled = true
    }
  }, [isAuthorized, needsOrganization, dateString, organizationId])

  useEffect(() => load(), [load, reloadKey])

  // Spec 017 (T015, research R5): el panel ya está siempre abierto debajo del
  // tablero; con `?panel=pending` la vista baja hasta él una sola vez, cuando
  // aparece (no en cada recarga ni al cambiar de fecha).
  const pendingSectionRef = useRef<HTMLElement | null>(null)
  const hasScrolledToPendingRef = useRef(false)
  useEffect(() => {
    if (initialPanel !== 'pending' || hasScrolledToPendingRef.current || !pendingSectionRef.current) return
    hasScrolledToPendingRef.current = true
    pendingSectionRef.current.scrollIntoView({ behavior: 'smooth', block: 'start' })
    pendingSectionRef.current.focus({ preventScroll: true })
  }, [initialPanel, board])

  function changeDate(next: Date) {
    setDate(next)
    router.replace(`/admin/collection-routes?date=${toLocalDateString(next)}`)
  }

  const editableRoutes = useMemo(
    () =>
      (board?.vehicles ?? []).flatMap((vehicle) =>
        vehicle.routes
          .filter((route) => EDITABLE_STATUSES.has(route.status?.code ?? ''))
          .map((route) => ({
            id: route.id,
            label: `${vehicle.plate_number} · ${formatTime(route.departure_at)} · ${routeStatusLabel(route.status)}`,
          }))
      ),
    [board]
  )

  async function addToExisting(routeId: number, requests: CollectionRoutePendingRequest[], itemIds: number[]) {
    setActionError(null)
    setIsWorking(true)
    try {
      const { collection_route: route } = await fetchCollectionRoute(routeId)
      if (isChainReadOnlyView(route) || collectionRouteView(route) !== 'full') throw new Error('No puede modificar este recorrido.')
      const stops = addPickupsFromPending(stopsFromDetail(route), requests, itemIds)
      await updateCollectionRoute(routeId, {
        ...headerPayloadFromDetail(route),
        expected_version: route.version,
        stops: toStopPayloads(stops),
      })
      router.push(`/admin/collection-routes/${routeId}`)
    } catch (error) {
      const errors = splitRouteErrors(error)
      setActionError(
        [
          ...errors.general,
          ...Object.values(errors.fields),
          ...Object.entries(errors.stops).flatMap(([index, messages]) => messages.map((m) => `Parada ${Number(index) + 1}: ${m}`)),
        ].join(' ')
      )
    } finally {
      setIsWorking(false)
    }
  }

  if (!isAuthorized) return <EcoLinkSpinner />

  return (
    <div className="flex flex-col gap-4">
      {isPlatformStaff && (
        <Card>
          <CardContent className="pt-4">
            <OrganizationSearchSelect
              label="Organización que programa"
              htmlId="collectionRoutesOrganizationId"
              capability="can_transport_waste"
              selectedId={organizationId}
              selectedLabel={organizationLabel}
              onSelect={(result) => {
                setOrganizationId(result.id)
                setOrganizationLabel(result.legal_name)
              }}
              onClear={() => {
                setOrganizationId(null)
                setOrganizationLabel(null)
              }}
            />
          </CardContent>
        </Card>
      )}

      <div className="flex flex-wrap items-center justify-between gap-2">
        <ScheduleDateNavigator date={date} onDateChange={changeDate} />
        {board && <Badge variant="outline">{plural(board.pending_count, 'pendiente', 'pendientes')}</Badge>}
      </div>

      {loadError && (
        <p className="text-sm text-destructive" role="alert">
          {loadError}
        </p>
      )}
      {actionError && (
        <p className="text-sm text-destructive" role="alert">
          {actionError}
        </p>
      )}

      {needsOrganization ? (
        <p className="text-sm text-muted-foreground">Seleccione una organización para ver su tablero de recorridos.</p>
      ) : isLoading && !board ? (
        <EcoLinkSpinner />
      ) : (
        <>
          <section aria-label="Tablero de recorridos por vehículo" className="overflow-x-auto rounded-xl border border-border">
            {(board?.vehicles ?? []).length === 0 ? (
              <p className="p-4 text-sm text-muted-foreground">La organización no tiene vehículos registrados.</p>
            ) : (
              <div className="divide-y divide-border">
                {board!.vehicles.map((vehicle) => (
                  <VehicleLane
                    key={vehicle.id}
                    vehicle={vehicle}
                    canCreate={canCreate}
                    onNewRoute={() => setNewRouteFor({ vehicleId: vehicle.id, stops: [] })}
                  />
                ))}
              </div>
            )}
          </section>

          {readOnlyRoutes.length > 0 && (
            <section aria-label="Recorridos de otras organizaciones con sus solicitudes">
              <Card>
                <CardHeader>
                  <CardTitle className="flex items-center gap-2 text-base">
                    Recorridos de otras organizaciones con sus solicitudes
                    <Badge variant="secondary">Solo lectura</Badge>
                  </CardTitle>
                </CardHeader>
                <CardContent>
                  <ul className="flex flex-col gap-2">
                    {readOnlyRoutes.map((route) => (
                      <li key={route.id} className="flex flex-wrap items-center gap-2 text-sm">
                        <Link className="font-medium text-primary underline-offset-4 hover:underline" href={`/admin/collection-routes/${route.id}`}>
                          {route.route_code}
                        </Link>
                        <span>{route.vehicle?.plate_number ?? '—'}</span>
                        <span className="text-muted-foreground">Salida {formatTime(route.departure_at)}</span>
                        <Badge variant={ROUTE_STATUS_BADGE[route.status?.code ?? ''] ?? 'outline'}>{routeStatusLabel(route.status)}</Badge>
                      </li>
                    ))}
                  </ul>
                </CardContent>
              </Card>
            </section>
          )}

          {(canCreate || canUpdate) && (
            <section
              ref={pendingSectionRef}
              aria-label="Recolecciones pendientes"
              tabIndex={-1}
              className="scroll-mt-20 rounded-xl outline-none"
            >
              <PendingCollectionsPanel
                organizationId={organizationId}
                reloadKey={reloadKey}
                isBusy={isWorking}
                existingRoutes={canUpdate ? editableRoutes : []}
                onAddToNew={
                  canCreate
                    ? (requests, itemIds) => setNewRouteFor({ vehicleId: null, stops: addPickupsFromPending([], requests, itemIds) })
                    : undefined
                }
                onAddToExisting={canUpdate ? addToExisting : undefined}
              />
            </section>
          )}
        </>
      )}

      <NewCollectionRouteDialog
        open={newRouteFor !== null}
        onOpenChange={(open) => {
          if (!open) setNewRouteFor(null)
        }}
        date={dateString}
        vehicleId={newRouteFor?.vehicleId ?? null}
        initialStops={newRouteFor?.stops ?? []}
        organizationId={organizationId}
        isPlatformStaff={isPlatformStaff}
        onCreated={(route) => {
          setNewRouteFor(null)
          setReloadKey((key) => key + 1)
          router.push(`/admin/collection-routes/${route.id}`)
        }}
      />
    </div>
  )
}

function VehicleLane({
  vehicle,
  canCreate,
  onNewRoute,
}: {
  vehicle: CollectionRouteBoardVehicle
  canCreate: boolean
  onNewRoute: () => void
}) {
  return (
    <section aria-label={`Vehículo ${vehicle.plate_number}`} className="flex min-w-max items-stretch">
      <div className="flex w-56 shrink-0 flex-col gap-1 border-r border-border bg-muted/40 p-3">
        <span className="font-semibold">{vehicle.plate_number}</span>
        {vehicle.vehicle_type && <span className="text-xs text-muted-foreground">{vehicle.vehicle_type.name}</span>}
        <span className="text-xs text-muted-foreground">
          kg: {vehicle.capacity_kg === null ? 'sin capacidad registrada' : formatQuantity(vehicle.capacity_kg)}
        </span>
        <span className="text-xs text-muted-foreground">
          m³: {vehicle.capacity_m3 === null ? 'sin capacidad registrada' : formatQuantity(vehicle.capacity_m3)}
        </span>
        {!vehicle.is_assignable && (
          <Badge variant="destructive" className="w-fit">
            No disponible para recorridos nuevos
          </Badge>
        )}
        {canCreate && vehicle.is_assignable && (
          <Button size="sm" variant="outline" className="mt-1 w-fit" onClick={onNewRoute} aria-label={`Nuevo recorrido en ${vehicle.plate_number}`}>
            <PlusIcon aria-hidden="true" />
            Nuevo recorrido
          </Button>
        )}
      </div>
      <div className="flex flex-1 items-stretch gap-2 p-2">
        {vehicle.routes.length === 0 ? (
          <span className="self-center px-2 text-sm text-muted-foreground">Sin recorridos este día.</span>
        ) : (
          vehicle.routes.map((route) => <RouteBlock key={route.id} route={route} vehicle={vehicle} />)
        )}
      </div>
    </section>
  )
}

function RouteBlock({ route, vehicle }: { route: CollectionRouteSummary; vehicle: CollectionRouteBoardVehicle }) {
  return (
    <article className="flex w-64 shrink-0 flex-col gap-1.5 rounded-lg border border-border bg-background p-3 shadow-xs">
      <div className="flex items-center justify-between gap-2">
        <Link
          href={`/admin/collection-routes/${route.id}`}
          className="truncate text-sm font-medium text-primary underline-offset-4 hover:underline"
        >
          {route.route_code}
        </Link>
        <Badge variant={ROUTE_STATUS_BADGE[route.status?.code ?? ''] ?? 'outline'}>{routeStatusLabel(route.status)}</Badge>
      </div>
      <span className="text-sm">{`${formatTime(route.departure_at)} – ${formatTime(route.planned_end_at)}`}</span>
      <span className="text-xs text-muted-foreground">
        {/* Spec 016: los conteos solo vienen en `null` en la fila `past_crew` de "Mis recorridos"; aquí, por tipo. */}
        {`${plural(route.pickup_count ?? 0, 'recolección', 'recolecciones')} · ${plural(route.unload_count ?? 0, 'descargue', 'descargues')}`}
      </span>
      <span className="text-xs text-muted-foreground">
        {route.total_km === null ? 'Sin km' : `${formatKm(route.total_km)}${route.km_is_partial ? ' (parcial)' : ''}`}
      </span>
      {route.is_exclusive && <Badge className="w-fit">Servicio exclusivo</Badge>}
      <LoadBar dimension="kg" value={route.max_load_kg ?? 0} capacity={vehicle.capacity_kg} missing={route.has_missing_weight} />
      <LoadBar dimension="m3" value={route.max_load_m3 ?? 0} capacity={vehicle.capacity_m3} missing={route.has_missing_volume} />
    </article>
  )
}
