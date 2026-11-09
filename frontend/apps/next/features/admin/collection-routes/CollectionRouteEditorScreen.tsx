'use client'

import { useCallback, useEffect, useMemo, useState } from 'react'
import Link from 'next/link'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Select, SelectContent, SelectGroup, SelectItem, SelectLabel, SelectTrigger, SelectValue } from '@/components/ui/select'
import {
  cancelCollectionRoute,
  confirmCollectionRoute,
  fetchCollectionRoute,
  finishCollectionRoute,
  startCollectionRoute,
  unloadCollectionRouteStop,
  updateCollectionRoute,
  type CollectionRouteResourceVehicle,
  type CollectionRouteAny,
  type CollectionRouteDetail,
} from 'app/features/admin/api'
import { dateTimeLocalToIso, isoToDateTimeLocal } from 'app/features/admin/dateTimeLocal'
import { formatDate } from 'app/features/admin/formatDate'
import { useAuth, useRequireAuth } from 'app/provider/auth'
import { CollectionRouteReadOnlyView } from './CollectionRouteReadOnlyView'
import { CollectionRouteStopList } from './CollectionRouteStopList'
import { PendingCollectionsPanel } from './PendingCollectionsPanel'
import { NONE, RouteHeaderFields, useRouteResources, validateHeader, type RouteHeaderValues } from './RouteHeaderFields'
import { REASON_MAX, REASON_MIN, StopExecutionDialog, TEXTAREA_CLASS } from './StopExecutionDialog'
import { formatKm, ROUTE_STATUS_BADGE, routeStatusLabel } from './collectionRouteFormat'
import { CONFLICT_MESSAGE, splitRouteErrors, type RouteErrors } from './routeErrors'
import {
  stopsFromDetail,
  toStopPayloads,
  useCollectionRouteEditor,
  type Capacity,
  type EditorPickupStop,
} from './useCollectionRouteEditor'
import { usePlantGroups, useUnloadBranches, type PlantOption } from './useUnloadBranches'

function headerFromDetail(route: CollectionRouteDetail): RouteHeaderValues {
  return {
    vehicleId: route.vehicle ? String(route.vehicle.id) : null,
    driverId: route.driver ? String(route.driver.id) : null,
    assistantId: route.assistant ? String(route.assistant.id) : NONE,
    startBranchId: route.start_branch ? String(route.start_branch.id) : NONE,
    departureLocal: isoToDateTimeLocal(route.departure_at),
    plannedEndLocal: isoToDateTimeLocal(route.planned_end_at),
  }
}

// Supuesto S2 (research R4): solo KG/TON cuentan como capacidad en kg.
// `capacity_kg`/`capacity_m3` ya vienen convertidos por
// `/collection-routes/resources` (igual que el tablero); null = sin capacidad.
function capacityOfVehicle(vehicle: CollectionRouteResourceVehicle | undefined): Capacity {
  if (!vehicle) return { kg: null, m3: null }
  return { kg: vehicle.capacity_kg, m3: vehicle.capacity_m3 }
}

function plural(count: number, singular: string, pluralWord: string) {
  return `${count} ${count === 1 ? singular : pluralWord}`
}

type ExecutionTarget = { mode: 'collect' | 'not_collected'; stop: EditorPickupStop } | null

/**
 * Spec 012 (US1, US3, US5, US6, US7, US8, D7, research R10): editor de un
 * recorrido. Cabecera, paradas en orden (arrastrar, subir/bajar o número de
 * posición), carga a bordo por parada, km, advertencias y acciones según el
 * estado: Borrador (Guardar, Confirmar, Cancelar), Confirmado (Guardar
 * cambios = reprogramar, Poner en ruta, Cancelar), En ruta (Recogido, No
 * recogido, Descargado, Finalizar). Finalizado y Cancelado son solo lectura.
 *
 * Toda escritura manda `expected_version`; un 409 (FR-026) muestra el aviso
 * de recarga. Si el backend devuelve la vista del Gestor de la cadena
 * (`read_only: true`), se muestra `CollectionRouteReadOnlyView` sin acciones.
 */
export function CollectionRouteEditorScreen({ routeId }: { routeId: string }) {
  const { user } = useAuth()
  const { isAuthorized } = useRequireAuth('transport_schedules.read')
  const permissions = user?.permissions ?? []
  const canUpdate = permissions.includes('transport_schedules.update')
  const canCancel = permissions.includes('transport_schedules.cancel')
  const isPlatformStaff = Boolean(user?.is_platform_staff)
  // Organización dueña del recorrido: para la compatibilidad de plantas en el
  // editor (lógica local, nunca se manda al backend por sí sola).
  const tenantOrganizationId = isPlatformStaff ? null : (user?.tenant_organization_id ?? null)

  const [route, setRoute] = useState<CollectionRouteAny | null>(null)
  const [loadError, setLoadError] = useState<string | null>(null)
  const [isLoading, setIsLoading] = useState(true)

  const [header, setHeader] = useState<RouteHeaderValues>({
    vehicleId: null,
    driverId: null,
    assistantId: NONE,
    startBranchId: NONE,
    departureLocal: '',
    plannedEndLocal: '',
  })
  const [returnLegKm, setReturnLegKm] = useState('')
  const [isHeaderDirty, setIsHeaderDirty] = useState(false)
  const [clientErrors, setClientErrors] = useState<Record<string, string>>({})
  const [serverErrors, setServerErrors] = useState<RouteErrors | null>(null)
  const [hasConflict, setHasConflict] = useState(false)
  const [notices, setNotices] = useState<string[]>([])
  const [actionError, setActionError] = useState<string | null>(null)
  // "Estas recolecciones no tienen descargue": se guarda solo que se pidió
  // revisar; la lista se recalcula con las paradas actuales (guardadas o no),
  // así el aviso desaparece al agregar el descargue y guardar.
  const [checkMissingUnload, setCheckMissingUnload] = useState(false)
  const [isWorking, setIsWorking] = useState(false)

  const [showPending, setShowPending] = useState(false)
  const [plantToAdd, setPlantToAdd] = useState<string | null>(null)
  const [confirmOpen, setConfirmOpen] = useState(false)
  const [rescheduleOpen, setRescheduleOpen] = useState(false)
  const [cancelOpen, setCancelOpen] = useState(false)
  const [cancelReason, setCancelReason] = useState('')
  const [cancelError, setCancelError] = useState<string | null>(null)
  const [execution, setExecution] = useState<ExecutionTarget>(null)

  const detail = route && !route.read_only ? route : null
  const statusCode = detail?.status?.code ?? null
  const editable = canUpdate && (statusCode === 'BOR' || statusCode === 'CONF')
  const executing = canUpdate && statusCode === 'EJEC'

  // `organization_id` en las peticiones: SOLO para el personal de EcoLink
  // (con el del recorrido). Los endpoints del planificador (`pending-items`,
  // `unload-branches`, `board`) lo prohíben al tenant y responden 422.
  const staffRouteOrganizationId = isPlatformStaff ? (detail?.organization_id ?? undefined) : undefined
  const organizationId = isPlatformStaff ? (detail?.organization_id ?? null) : tenantOrganizationId
  const resources = useRouteResources(staffRouteOrganizationId, Boolean(detail))
  const capacity = useMemo<Capacity>(() => {
    if (detail?.vehicle && header.vehicleId === String(detail.vehicle.id)) {
      return { kg: detail.vehicle.capacity_kg, m3: detail.vehicle.capacity_m3 }
    }
    return capacityOfVehicle(resources.vehicles.find((vehicle) => String(vehicle.id) === header.vehicleId))
  }, [detail, header.vehicleId, resources.vehicles])

  const returnKm = returnLegKm.trim() === '' ? null : Number(returnLegKm)
  const editor = useCollectionRouteEditor({
    stops: [],
    organizationId,
    capacity,
    returnLegKm: Number.isFinite(returnKm) ? returnKm : null,
  })
  const { reset } = editor

  const applyRoute = useCallback(
    (next: CollectionRouteAny) => {
      setRoute(next)
      if (!next.read_only) {
        setHeader(headerFromDetail(next))
        setReturnLegKm(next.return_leg_km === null ? '' : String(next.return_leg_km))
        reset(stopsFromDetail(next))
        setIsHeaderDirty(false)
      }
      setHasConflict(false)
      setServerErrors(null)
      setClientErrors({})
    },
    [reset]
  )

  const load = useCallback(async () => {
    setIsLoading(true)
    try {
      const { collection_route: loaded } = await fetchCollectionRoute(routeId)
      applyRoute(loaded)
      setLoadError(null)
    } catch (error) {
      setLoadError(error instanceof Error ? error.message : 'Error inesperado.')
    } finally {
      setIsLoading(false)
    }
  }, [routeId, applyRoute])

  useEffect(() => {
    if (isAuthorized) void load()
  }, [isAuthorized, load])

  const isDirty = editor.isDirty || isHeaderDirty
  const isExclusive = editor.stops.some((stop) => stop.stop_type === 'PICKUP' && stop.service_request.is_exclusive_service)
  const unloadCount = editor.stops.filter((stop) => stop.stop_type === 'UNLOAD').length
  const routeDate = header.departureLocal.slice(0, 10)

  // Spec 012: sedes de descargue válidas para las recolecciones del recorrido
  // (propias + las del Gestor en cadena). El personal de EcoLink pide con el
  // `organization_id` del recorrido (solo viene para EcoLink); si el detalle
  // no lo trae, sigue con las sedes de `useRouteResources`.
  const unloadBranches = useUnloadBranches(
    editor.stops,
    Boolean(detail) && editable && (tenantOrganizationId !== null || staffRouteOrganizationId !== undefined),
    staffRouteOrganizationId
  )
  const fallbackPlants = useMemo<PlantOption[]>(
    () => resources.branches.map((branch) => ({ id: branch.id, name: branch.name, organization_id: branch.organization_id })),
    [resources.branches]
  )
  const plantGroups = usePlantGroups(unloadBranches.branches, fallbackPlants, editor.stops)
  const plantOptions = plantGroups.flatMap((group) => group.options)
  const plantItems = plantOptions.map((plant) => ({ value: String(plant.id), label: plant.name }))
  const plantsLoading = unloadBranches.branches === null ? resources.isLoading : unloadBranches.isLoading

  const pickupsWithoutUnload = editor.stops.filter(
    (stop): stop is EditorPickupStop => stop.stop_type === 'PICKUP' && !editor.assignment[stop.key]
  )
  const missingUnloadMessage =
    checkMissingUnload && pickupsWithoutUnload.length > 0
      ? `Estas recolecciones no tienen descargue: ${pickupsWithoutUnload.map((stop) => stop.service_request.request_code).join(', ')}`
      : null

  // Spec 012: posición (1..N) de la parada a la que apunta una advertencia.
  // `stop_id` se busca en las paradas del editor (la numeración que ve el
  // usuario); `stop_index` (0-based, como los errores `stops.N`) en las
  // guardadas. Sin ninguno de los dos, la advertencia va sin "Parada N".
  function warningStopPosition(warning: { stop_id?: number | null; stop_index?: number | null }): number | null {
    if (typeof warning.stop_id === 'number') {
      const index = editor.stops.findIndex((stop) => stop.stop_id === warning.stop_id)
      if (index >= 0) return index + 1
      const savedIndex = detail?.stops.findIndex((stop) => stop.id === warning.stop_id) ?? -1
      if (savedIndex >= 0) return savedIndex + 1
    }
    if (typeof warning.stop_index === 'number' && warning.stop_index >= 0) return warning.stop_index + 1
    return null
  }

  function handleError(error: unknown) {
    const errors = splitRouteErrors(error)
    if (errors.general.includes(CONFLICT_MESSAGE)) {
      setHasConflict(true)
      return
    }
    setServerErrors(errors)
  }

  function buildPayload(version: number) {
    return {
      expected_version: version,
      vehicle_id: Number(header.vehicleId),
      transport_personnel_id: Number(header.driverId),
      assistant_personnel_id: header.assistantId === NONE ? null : Number(header.assistantId),
      start_branch_id: header.startBranchId === NONE ? null : Number(header.startBranchId),
      departure_at: dateTimeLocalToIso(header.departureLocal) ?? header.departureLocal,
      planned_end_at: dateTimeLocalToIso(header.plannedEndLocal),
      return_leg_km: Number.isFinite(returnKm) ? returnKm : null,
      observations: detail?.observations ?? null,
      stops: toStopPayloads(editor.stops),
    }
  }

  function requestSave() {
    if (!detail) return
    const errors = validateHeader(header)
    setClientErrors(errors)
    setServerErrors(null)
    setNotices([])
    setActionError(null)
    if (Object.keys(errors).length > 0) return
    if (statusCode === 'CONF') setRescheduleOpen(true)
    else void save()
  }

  async function save() {
    if (!detail) return
    setRescheduleOpen(false)
    setIsWorking(true)
    try {
      const result = await updateCollectionRoute(detail.id, buildPayload(detail.version))
      applyRoute(result.collection_route)
      const messages = ['Cambios guardados.']
      if (result.notified_generators.length > 0) {
        messages.push(`Se avisó a ${plural(result.notified_generators.length, 'Generador', 'Generadores')} del cambio.`)
      }
      if (result.unload_requests_reset.length > 0) {
        messages.push(
          `Solicitudes de Descargue que vuelven a revisión de la planta: ${result.unload_requests_reset.map((ur) => ur.request_number).join(', ')}.`
        )
      }
      if (result.unload_requests_cancelled.length > 0) {
        messages.push(`Solicitudes de Descargue canceladas: ${result.unload_requests_cancelled.map((ur) => ur.request_number).join(', ')}.`)
      }
      setNotices(messages)
    } catch (error) {
      handleError(error)
    } finally {
      setIsWorking(false)
    }
  }

  function requestConfirm() {
    setActionError(null)
    setNotices([])
    const pickups = editor.stops.filter((stop): stop is EditorPickupStop => stop.stop_type === 'PICKUP')
    if (pickups.length === 0) {
      setActionError('Agregue al menos una recolección antes de confirmar.')
      return
    }
    if (pickupsWithoutUnload.length > 0) {
      setCheckMissingUnload(true)
      return
    }
    setCheckMissingUnload(false)
    setConfirmOpen(true)
  }

  async function runAction(action: () => Promise<{ collection_route: CollectionRouteDetail }>, success?: (route: CollectionRouteDetail) => string[]) {
    setActionError(null)
    setNotices([])
    setIsWorking(true)
    try {
      const result = await action()
      applyRoute(result.collection_route)
      if (success) setNotices(success(result.collection_route))
      return true
    } catch (error) {
      const errors = splitRouteErrors(error)
      if (errors.general.includes(CONFLICT_MESSAGE)) setHasConflict(true)
      else {
        setServerErrors(errors)
        setActionError([...errors.general, ...Object.values(errors.fields)].join(' ') || null)
      }
      return false
    } finally {
      setIsWorking(false)
    }
  }

  async function confirm() {
    if (!detail) return
    setConfirmOpen(false)
    setActionError(null)
    setIsWorking(true)
    try {
      const result = await confirmCollectionRoute(detail.id, { expectedVersion: detail.version })
      applyRoute(result.collection_route)
      setNotices([
        'Recorrido confirmado. Se avisó por correo a los Generadores.',
        `Solicitudes de Descargue creadas: ${result.unload_requests.map((ur) => ur.request_number).join(', ') || 'ninguna'}.`,
      ])
    } catch (error) {
      const errors = splitRouteErrors(error)
      if (errors.general.includes(CONFLICT_MESSAGE)) setHasConflict(true)
      else {
        setServerErrors(errors)
        setActionError([...errors.general, ...Object.values(errors.fields)].join(' ') || null)
      }
    } finally {
      setIsWorking(false)
    }
  }

  async function cancel() {
    if (!detail) return
    const reason = cancelReason.trim()
    if (reason.length < REASON_MIN) {
      setCancelError('Indique el motivo (mínimo 3 caracteres).')
      return
    }
    const ok = await runAction(() => cancelCollectionRoute(detail.id, { expectedVersion: detail.version, reason }), () => [
      'Recorrido cancelado. Los residuos volvieron a pendientes.',
    ])
    if (ok) {
      setCancelOpen(false)
      setCancelReason('')
      setCancelError(null)
    }
  }

  if (!isAuthorized || (isLoading && !route)) return <EcoLinkSpinner />
  if (loadError && !route) {
    return (
      <p className="text-sm text-destructive" role="alert">
        {loadError}
      </p>
    )
  }
  if (!route) return null

  if (route.read_only) return <CollectionRouteReadOnlyView route={route} />
  const current = route

  const errors = { ...clientErrors, ...(serverErrors?.fields ?? {}) }

  return (
    <div className="flex flex-col gap-4">
      <div className="flex flex-wrap items-center gap-2">
        <Link href={`/admin/collection-routes${current.route_date ? `?date=${current.route_date}` : ''}`} className="text-sm text-primary underline-offset-4 hover:underline">
          ← Volver al tablero
        </Link>
      </div>

      {hasConflict && (
        <div role="alert" className="flex flex-wrap items-center gap-3 rounded-lg border border-destructive bg-destructive/5 p-3 text-sm">
          <span>{CONFLICT_MESSAGE}</span>
          <Button size="sm" variant="outline" onClick={() => void load()}>
            Recargar
          </Button>
        </div>
      )}
      {notices.length > 0 && (
        <div role="status" className="flex flex-col gap-1 rounded-lg border border-primary/40 bg-primary/5 p-3 text-sm">
          {notices.map((notice) => (
            <span key={notice}>{notice}</span>
          ))}
        </div>
      )}
      {actionError && (
        <p className="text-sm text-destructive" role="alert">
          {actionError}
        </p>
      )}
      {missingUnloadMessage && (
        <p className="text-sm text-destructive" role="alert">
          {missingUnloadMessage}
        </p>
      )}

      <Card>
        <CardHeader className="flex flex-row flex-wrap items-center gap-2">
          <CardTitle className="text-base">{current.route_code}</CardTitle>
          <Badge variant={ROUTE_STATUS_BADGE[statusCode ?? ''] ?? 'outline'}>{routeStatusLabel(current.status)}</Badge>
          {current.route_date && <span className="text-sm text-muted-foreground">{formatDate(current.route_date)}</span>}
          {isExclusive && <Badge>Servicio exclusivo</Badge>}
        </CardHeader>
        <CardContent className="flex flex-col gap-4">
          {resources.error && (
            <p className="text-sm text-destructive" role="alert">
              {resources.error}
            </p>
          )}
          {unloadBranches.error && (
            <p className="text-sm text-destructive" role="alert">
              {unloadBranches.error}
            </p>
          )}
          <RouteHeaderFields
            idPrefix="routeEditor"
            values={header}
            onChange={(patch) => {
              setHeader((value) => ({ ...value, ...patch }))
              setIsHeaderDirty(true)
            }}
            resources={resources}
            errors={errors}
            disabled={!editable || isWorking}
            currentVehicle={current.vehicle}
            currentDriver={current.driver ? { id: current.driver.id, name: current.driver.person?.full_name ?? 'Conductor' } : null}
            currentAssistant={
              current.assistant ? { id: current.assistant.id, name: current.assistant.person?.full_name ?? 'Auxiliar' } : null
            }
            currentStartBranch={current.start_branch}
          />
          {statusCode === 'CANC' && current.cancellation_reason && (
            <p className="text-sm">Motivo de cancelación: {current.cancellation_reason}</p>
          )}
        </CardContent>
      </Card>

      {current.warnings.length > 0 && (
        <section aria-label="Advertencias" className="rounded-lg border border-amber-500/60 bg-amber-50 p-3 text-sm dark:bg-amber-950/30">
          <p className="font-medium">Advertencias</p>
          <ul className="ml-4 list-disc">
            {current.warnings.map((warning, index) => {
              const position = warningStopPosition(warning)
              return (
                <li key={`${warning.code}-${index}`}>
                  {position !== null && <span className="font-medium">Parada {position}: </span>}
                  {warning.message}
                </li>
              )
            })}
          </ul>
          {isDirty && <p className="mt-1 text-xs text-muted-foreground">Las advertencias se actualizan al guardar.</p>}
        </section>
      )}

      <Card>
        <CardHeader className="flex flex-row flex-wrap items-center justify-between gap-2">
          <CardTitle className="flex items-center gap-2 text-base">
            Paradas
            <Badge variant="secondary">{editor.stops.length}</Badge>
          </CardTitle>
          <span className="text-sm">
            {editor.km.total === null ? 'Total: sin km' : `Total: ${formatKm(editor.km.total)}${editor.km.isPartial ? ' (parcial)' : ''}`}
          </span>
        </CardHeader>
        <CardContent className="flex flex-col gap-3">
          {isExclusive && (
            <p className="text-sm text-muted-foreground">
              Servicio exclusivo: una sola recolección seguida de su descargue, sin otras paradas.
            </p>
          )}
          {serverErrors?.general && serverErrors.general.length > 0 && (
            <ul className="text-sm text-destructive" role="alert">
              {serverErrors.general.map((message, index) => (
                <li key={index}>{message}</li>
              ))}
            </ul>
          )}

          <CollectionRouteStopList
            stops={editor.stops}
            loads={editor.loads}
            assignment={editor.assignment}
            cumulativeKm={editor.km.cumulative}
            capacity={capacity}
            editable={editable && !isWorking}
            routeDate={routeDate}
            stopErrors={serverErrors?.stops ?? {}}
            onMove={(from, to) => {
              setServerErrors((value) => (value ? { ...value, stops: {} } : value))
              editor.moveStop(from, to)
            }}
            onRemove={editor.removeStop}
            onUpdate={editor.updateStop}
            executing={executing}
            isBusy={isWorking}
            onCollect={(stop) => setExecution({ mode: 'collect', stop })}
            onNotCollected={(stop) => setExecution({ mode: 'not_collected', stop })}
            onUnload={(stop) =>
              void runAction(() => unloadCollectionRouteStop(current.id, stop.stop_id ?? 0, { expectedVersion: current.version }), () => [
                'Descargue registrado. La Solicitud de Descargue de la planta tomó las cantidades reales.',
              ])
            }
          />

          <div className="flex flex-wrap items-end gap-3">
            <div className="flex flex-col gap-1">
              <Label htmlFor="returnLegKm">Km de regreso</Label>
              <Input
                id="returnLegKm"
                type="number"
                min={0}
                step="any"
                className="w-28"
                disabled={!editable}
                value={returnLegKm}
                onChange={(event) => {
                  setReturnLegKm(event.target.value)
                  setIsHeaderDirty(true)
                }}
              />
            </div>

            {editable && (
              <>
                <Button
                  type="button"
                  variant="outline"
                  disabled={isExclusive || isWorking}
                  onClick={() => setShowPending((value) => !value)}
                >
                  Agregar recolecciones
                </Button>
                <div className="flex items-end gap-2">
                  <Select items={plantItems} value={plantToAdd} onValueChange={(value) => setPlantToAdd((value as string) ?? null)}>
                    <SelectTrigger aria-label="Planta de descargue" className="min-w-48">
                      <SelectValue placeholder={plantsLoading ? 'Cargando…' : 'Elija una planta'} />
                    </SelectTrigger>
                    <SelectContent>
                      {plantGroups.map((group, index) =>
                        group.label === null ? (
                          group.options.map((plant) => (
                            <SelectItem key={plant.id} value={String(plant.id)}>
                              {plant.name}
                            </SelectItem>
                          ))
                        ) : (
                          <SelectGroup key={`${group.label}-${index}`}>
                            <SelectLabel>{group.label}</SelectLabel>
                            {group.options.map((plant) => (
                              <SelectItem key={plant.id} value={String(plant.id)}>
                                {plant.name}
                              </SelectItem>
                            ))}
                          </SelectGroup>
                        )
                      )}
                    </SelectContent>
                  </Select>
                  <Button
                    type="button"
                    variant="outline"
                    disabled={!plantToAdd || (isExclusive && unloadCount >= 1) || isWorking}
                    onClick={() => {
                      const plant = plantOptions.find((option) => String(option.id) === plantToAdd)
                      if (plant) editor.addUnload(plant)
                    }}
                  >
                    Agregar descargue
                  </Button>
                </div>
              </>
            )}
          </div>

          {editable && showPending && !isExclusive && (
            <PendingCollectionsPanel
              organizationId={staffRouteOrganizationId}
              excludeItemIds={editor.stops.flatMap((stop) =>
                stop.stop_type === 'PICKUP' ? stop.items.map((item) => item.waste_service_request_item_id) : []
              )}
              onAdd={(requests, itemIds) => editor.addPickups(requests, itemIds)}
            />
          )}
        </CardContent>
      </Card>

      {isDirty && editable && <p className="text-sm text-amber-700 dark:text-amber-400">Hay cambios sin guardar.</p>}

      <div className="flex flex-wrap gap-2">
        {editable && (
          <Button type="button" disabled={isWorking} onClick={requestSave}>
            {statusCode === 'CONF' ? 'Guardar cambios' : 'Guardar'}
          </Button>
        )}
        {canUpdate && statusCode === 'BOR' && (
          <Button type="button" variant="outline" disabled={isDirty || isWorking} onClick={requestConfirm}>
            Confirmar recorrido
          </Button>
        )}
        {canUpdate && statusCode === 'CONF' && (
          <Button
            type="button"
            variant="outline"
            disabled={isDirty || isWorking}
            onClick={() =>
              void runAction(() => startCollectionRoute(current.id, { expectedVersion: current.version }), () => [
                'El recorrido está en ruta.',
              ])
            }
          >
            Poner en ruta
          </Button>
        )}
        {executing && (
          <Button
            type="button"
            disabled={isWorking}
            onClick={() =>
              void runAction(() => finishCollectionRoute(current.id, { expectedVersion: current.version }), () => [
                'Recorrido finalizado.',
              ])
            }
          >
            Finalizar recorrido
          </Button>
        )}
        {canCancel && (statusCode === 'BOR' || statusCode === 'CONF') && (
          <Button type="button" variant="destructive" disabled={isWorking} onClick={() => setCancelOpen(true)}>
            Cancelar recorrido
          </Button>
        )}
        {isDirty && canUpdate && (statusCode === 'BOR' || statusCode === 'CONF') && (
          <span className="self-center text-xs text-muted-foreground">Guarde los cambios antes de confirmar o poner en ruta.</span>
        )}
      </div>

      <Dialog open={confirmOpen} onOpenChange={setConfirmOpen}>
        <DialogContent className="sm:max-w-md">
          <DialogHeader>
            <DialogTitle>Confirmar recorrido</DialogTitle>
            <DialogDescription>
              Se creará una Solicitud de Descargue por planta y se avisará por correo a cada Generador con la fecha, la
              franja y los residuos.
            </DialogDescription>
          </DialogHeader>
          <DialogFooter>
            <Button variant="outline" onClick={() => setConfirmOpen(false)}>
              Volver
            </Button>
            <Button onClick={() => void confirm()}>Sí, confirmar</Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      <Dialog open={rescheduleOpen} onOpenChange={setRescheduleOpen}>
        <DialogContent className="sm:max-w-md">
          <DialogHeader>
            <DialogTitle>Reprogramar recorrido confirmado</DialogTitle>
            <DialogDescription>
              Se avisará a los Generadores afectados por el cambio. Si una planta ya había aprobado o agendado su Solicitud
              de Descargue y el cambio la afecta, volverá a revisión y su cita se anulará.
            </DialogDescription>
          </DialogHeader>
          <DialogFooter>
            <Button variant="outline" onClick={() => setRescheduleOpen(false)}>
              Volver
            </Button>
            <Button onClick={() => void save()}>Sí, reprogramar</Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      <Dialog
        open={cancelOpen}
        onOpenChange={(open) => {
          setCancelOpen(open)
          if (!open) setCancelError(null)
        }}
      >
        <DialogContent className="sm:max-w-md">
          <DialogHeader>
            <DialogTitle>Cancelar recorrido</DialogTitle>
            <DialogDescription>
              Los residuos vuelven a pendientes, se cancelan sus Solicitudes de Descargue y, si estaba confirmado, se avisa a
              los Generadores.
            </DialogDescription>
          </DialogHeader>
          <div className="flex flex-col gap-1.5">
            <Label htmlFor="cancelRouteReason" required>
              Motivo
            </Label>
            <textarea
              id="cancelRouteReason"
              aria-required="true"
              maxLength={REASON_MAX}
              className={TEXTAREA_CLASS}
              value={cancelReason}
              onChange={(event) => setCancelReason(event.target.value)}
            />
            {cancelError && (
              <p className="text-sm text-destructive" role="alert">
                {cancelError}
              </p>
            )}
          </div>
          <DialogFooter>
            <Button variant="outline" onClick={() => setCancelOpen(false)}>
              Volver
            </Button>
            <Button variant="destructive" disabled={isWorking} onClick={() => void cancel()}>
              Cancelar el recorrido
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      {execution && (
        <StopExecutionDialog
          mode={execution.mode}
          routeId={current.id}
          version={current.version}
          stop={execution.stop}
          onClose={() => setExecution(null)}
          onConflict={() => {
            setExecution(null)
            setHasConflict(true)
          }}
          onDone={(updated) => {
            setExecution(null)
            applyRoute(updated)
            setNotices([execution.mode === 'collect' ? 'Recolección marcada como recogida.' : 'Recolección marcada como no recogida. Se avisó al Generador.'])
          }}
        />
      )}
    </div>
  )
}
