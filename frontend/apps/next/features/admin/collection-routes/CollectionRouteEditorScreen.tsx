'use client'

import { useCallback, useEffect, useMemo, useRef, useState } from 'react'
import Link from 'next/link'
import { useRouter } from 'next/navigation'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Select, SelectContent, SelectGroup, SelectItem, SelectLabel, SelectTrigger, SelectValue } from '@/components/ui/select'
import { BranchGeolocationPanel } from '@/features/admin/branch-geolocation/BranchGeolocationPanel'
import { GEO_MESSAGES, geoErrorMessage, unavailableReasonLabel } from '@/features/admin/maps/geoMessages'
import {
  calculateCollectionRouteKm,
  cancelCollectionRoute,
  ConflictError,
  confirmCollectionRoute,
  fetchCollectionRoute,
  fetchCollectionRouteKm,
  GeoServiceError,
  suggestCollectionRouteOrder,
  suggestOrderRejectionOf,
  type CollectionRouteKmStatus,
  type CollectionRouteMissingLocation,
  type KmCalculation,
  type KmSource,
  type SuggestOrderProposal,
  arriveCollectionRouteStop,
  departCollectionRouteStop,
  rejectionOf,
  startCollectionRoute,
  issueCollectionRouteStopManifest,
  collectionRouteView,
  isChainReadOnlyView,
  updateCollectionRoute,
  type MissingManifest,
  type CollectionRouteResourceVehicle,
  type CollectionRouteAny,
  type CollectionRouteCheckpoint,
  type CollectionRouteDetail,
  type CollectionRouteRejection,
  type CollectionRouteWarning,
} from 'app/features/admin/api'
import { formatDate } from 'app/features/admin/formatDate'
import { useAuth, useRequireAuth } from 'app/provider/auth'
import { CollectionRouteReadOnlyView } from './CollectionRouteReadOnlyView'
import { UnloadReceptionPanel } from './UnloadReceptionPanel'
import { CollectionRouteStopList, StartPointRow } from './CollectionRouteStopList'
import { CrewAccountBlock, MISSING_CREW_NOTICE_ID, MissingCrewNotice } from './CrewAccountBlock'
import { AdditionalWasteDialog, WithdrawAdditionalWasteDialog } from './AdditionalWasteDialog'
import { CheckpointVoidDialog } from './CheckpointVoidDialog'
import { ReassignResourcesDialog } from './ReassignResourcesDialog'
import { RouteSegmentsCard } from './RouteSegmentsCard'
import { TransferStopsDialog } from './TransferStopsDialog'
import { LoadedCorrectionDialog } from './LoadedCorrectionDialog'
import { CorrectQuantitiesDialog } from './CorrectQuantitiesDialog'
import { ManifestSigningDialog } from '../manifest-loads/ManifestSigningDialog'
import { manifestStatusLabel } from '../manifest-loads/manifestFormat'
import { PendingCollectionsPanel } from './PendingCollectionsPanel'
import { RouteMapPanel } from './RouteMapPanel'
import { SuggestOrderDialog } from './SuggestOrderDialog'
import { NONE, RouteHeaderFields, useRouteResources, validateHeader, type RouteHeaderValues } from './RouteHeaderFields'
import { REASON_MAX, REASON_MIN, StopExecutionDialog, TEXTAREA_CLASS } from './StopExecutionDialog'
import { bogotaLocalToIso, formatDateTime, formatKm, formatTime, isoToBogotaLocal, ROUTE_STATUS_BADGE, routeStatusLabel } from './collectionRouteFormat'
import { CONFLICT_MESSAGE, splitRouteErrors, type RouteErrors } from './routeErrors'
import {
  stopsFromDetail,
  toStopPayloads,
  useCollectionRouteEditor,
  type Capacity,
  type EditorItem,
  type EditorPickupStop,
  type EditorStop,
} from './useCollectionRouteEditor'
import { usePlantGroups, useUnloadBranches, type PlantOption } from './useUnloadBranches'

function headerFromDetail(route: CollectionRouteDetail): RouteHeaderValues {
  return {
    vehicleId: route.vehicle ? String(route.vehicle.id) : null,
    driverId: route.driver ? String(route.driver.id) : null,
    assistantId: route.assistant ? String(route.assistant.id) : NONE,
    startBranchId: route.start_branch ? String(route.start_branch.id) : NONE,
    // Spec 014 (T061b, M4, FR-027): en hora de Bogotá, no la del navegador.
    departureLocal: isoToBogotaLocal(route.departure_at),
    plannedEndLocal: isoToBogotaLocal(route.planned_end_at),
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

type CheckpointWord = 'llegada' | 'salida'

/**
 * Spec 014 (contracts §1, T061b I1): `ALREADY_RECORDED` trae `recorded_at`
 * de la marca vigente: "La salida ya se registró a las 10:42." en hora de
 * Bogotá. Sin `recorded_at`, el mensaje del servidor.
 */
function rejectionMessage(rejection: CollectionRouteRejection, checkpoint?: CheckpointWord): string {
  if (rejection.code === 'ALREADY_RECORDED' && checkpoint && rejection.recorded_at) {
    const word = checkpoint === 'llegada' ? 'La llegada' : 'La salida'
    return `${word} ya se registró a las ${formatTime(rejection.recorded_at)}.`
  }
  return rejection.message
}

type ExecutionTarget = { mode: 'collect' | 'not_collected'; stop: EditorPickupStop } | null

/** Spec 014 (US4): marca a anular y cómo se describe en el diálogo. */
type VoidTarget = { checkpoint: CollectionRouteCheckpoint; description: string } | null

/** Spec 014 (US1): "Parada 2 · Clínica Norte" / "Parada 3 · Planta Mosquera". */
function stopDescription(stop: EditorStop, position: number): string {
  const place = stop.stop_type === 'PICKUP' ? stop.generator?.legal_name : stop.unload_branch?.name
  return place ? `la parada ${position} · ${place}` : `la parada ${position}`
}

// Spec 012b (research R4, T077): polling del cálculo de km cada 2 s hasta 30 s.
export const KM_POLL_INTERVAL_MS = 2000
export const KM_POLL_MAX_ATTEMPTS = 15

const MISSING_ROLE_LABEL: Record<CollectionRouteMissingLocation['role'], string> = {
  START: 'base',
  PICKUP: 'recolección',
  UNLOAD: 'planta',
}

/** Spec 012b (FR-022, R8): estado del cálculo de km en palabras. */
function kmStatusMessage(calculation: KmCalculation | undefined): string | null {
  if (!calculation) return null
  const base = (() => {
    switch (calculation.status) {
      case 'PENDING':
        return 'Calculando km…'
      case 'UNAVAILABLE':
        return 'El servicio de rutas no respondió; los km existentes no cambiaron. Puede escribirlos a mano o intentar "Calcular km" más tarde.'
      case 'QUOTA_EXCEEDED':
        return 'Se alcanzó el límite diario del servicio de rutas; los km existentes no cambiaron. Intente mañana o escriba los km a mano.'
      case 'NOT_CONFIGURED':
        return 'El cálculo de km no está disponible (servicio de rutas sin configurar). Puede escribir los km a mano.'
      case 'PARTIAL':
        return 'Algunos tramos no se calcularon: faltan ubicaciones confirmadas.'
      default:
        return null
    }
  })()
  if (calculation.status === 'PENDING') return base
  return [base, calculation.message].filter(Boolean).join(' ') || null
}

/**
 * Hallazgo web 2026-11-10: con `routing: true`, `routing_reason` dice que la
 * última corrida de ESTE recorrido no se completó; "Calcular km" se puede
 * reintentar. Solo si el estado del cálculo no lo está diciendo ya.
 */
function routingRetryMessage(reason: string | null | undefined, kmStatus: string | null | undefined): string | null {
  if (!reason || reason === kmStatus) return null
  if (reason === 'UNAVAILABLE') return 'El último cálculo de km no se completó: el servicio de rutas no respondió. Puede reintentar "Calcular km".'
  if (reason === 'QUOTA_EXCEEDED') return 'El último cálculo de km no se completó: se alcanzó el límite diario del servicio de rutas. Intente mañana.'
  return null
}

/**
 * Spec 012b, M3 (revisión de seguridad 2026-11-10): texto del aviso
 * `BRANCH_LOCATION_CHANGED`, con la fecha en la zona del negocio.
 */
function warningMessage(warning: { code: string; message: string; at?: string }): string {
  if (warning.code === 'BRANCH_LOCATION_CHANGED' && warning.at) {
    return `La ubicación de una sede cambió y los km se recalcularon (${formatDateTime(warning.at)}).`
  }
  return warning.message
}

/** Motivo de "Sugerir orden" deshabilitado (capabilities.suggest_order_reason). */
function suggestOrderReasonLabel(reason: string | null | undefined): string | null {
  if (!reason || reason === 'STATUS') return null
  if (reason === 'EXCLUSIVE_SERVICE') return 'No aplica: un servicio exclusivo tiene un orden fijo.'
  return unavailableReasonLabel(reason)
}

/**
 * Spec 012 (US1, US3, US5, US6, US7, US8, D7, research R10): editor de un
 * recorrido. Cabecera, paradas en orden (arrastrar, subir/bajar o número de
 * posición), carga a bordo por parada, km, advertencias y acciones según el
 * estado: Borrador (Guardar, Confirmar, Cancelar), Confirmado (Guardar
 * cambios = reprogramar, Registrar salida del inicio, Cancelar), En ruta
 * (por punto: Registrar llegada -> Recogido / No recogido / Descargado ->
 * Registrar salida; la salida del último punto lo finaliza, spec 014).
 * Finalizado y Cancelado son solo lectura.
 *
 * Spec 014 (T056, US3): el Conductor/Auxiliar (`transport_routes.execute` +
 * `read_assigned`) ve sus recorridos y los ejecuta, sin planificar.
 *
 * Toda escritura manda `expected_version`; un 409 (FR-026) muestra el aviso
 * de recarga. Si el backend devuelve la vista del Gestor de la cadena
 * (`read_only: true`), se muestra `CollectionRouteReadOnlyView` sin acciones.
 */
export function CollectionRouteEditorScreen({ routeId }: { routeId: string }) {
  const { user } = useAuth()
  const router = useRouter()
  // Spec 014 (T056, US3, FR-021): Logística (`transport_schedules.read`) o el
  // Conductor/Auxiliar asignado (`transport_routes.read_assigned`).
  const { isAuthorized } = useRequireAuth(['transport_schedules.read', 'transport_routes.read_assigned'])
  const permissions = user?.permissions ?? []
  // Planificar (editar, confirmar, km, recursos, Corregir, residuo adicional) es solo de Logística.
  const canPlan = permissions.includes('transport_schedules.read')
  const canUpdate = permissions.includes('transport_schedules.update')
  const canCancel = permissions.includes('transport_schedules.cancel')
  // Spec 014 (research R7, FR-022): ejecutar en el punto -- Logística o el Conductor/Auxiliar.
  const canExecuteAnyRoute = canUpdate || permissions.includes('transport_routes.execute')
  const isPlatformStaff = Boolean(user?.is_platform_staff)
  // Spec 013 (FR-020, cuarta ronda M1): firma el transportador con
  // `manifest_loads.sign`; el personal de EcoLink no firma.
  const canSignAnyManifest = !isPlatformStaff && permissions.includes('manifest_loads.sign')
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
  // Spec 013: firma del manifiesto, corrección de cantidades y bloqueo RN-193.
  const [signingManifestId, setSigningManifestId] = useState<number | null>(null)
  const [correction, setCorrection] = useState<EditorPickupStop | null>(null)
  const [loadedCorrection, setLoadedCorrection] = useState<EditorPickupStop | null>(null)
  const [loadedNotice, setLoadedNotice] = useState<string | null>(null)
  const [missingManifests, setMissingManifests] = useState<{ message: string; list: MissingManifest[] } | null>(null)
  const [issuedManifest, setIssuedManifest] = useState<{ id: number; manifest_number: string } | null>(null)
  // Spec 014: salida bloqueada por el manifiesto sin firmar (FR-008), anulación
  // de marcas (US4) y residuo adicional (US5).
  const [departBlock, setDepartBlock] = useState<CollectionRouteRejection | null>(null)
  // Spec 014 (US6, T066, aclaración 30): 422 `CREW_ACCOUNT_REQUIRED` al confirmar o al salir del inicio.
  const [crewBlock, setCrewBlock] = useState<CollectionRouteRejection | null>(null)
  const [voidTarget, setVoidTarget] = useState<VoidTarget>(null)
  const [additionalTarget, setAdditionalTarget] = useState<EditorPickupStop | null>(null)
  const [withdrawTarget, setWithdrawTarget] = useState<{ stop: EditorPickupStop; item: EditorItem } | null>(null)
  // Spec 016 (T022, T023): reasignación rápida y traspaso, con su resultado.
  const [reassignOpen, setReassignOpen] = useState(false)
  const [transferOpen, setTransferOpen] = useState(false)
  const [quickResult, setQuickResult] = useState<{
    message: string
    target?: { id: number; route_code: string }
    warnings: CollectionRouteWarning[]
  } | null>(null)

  // Spec 012b: origen del km de regreso, parada resaltada (mapa <-> lista),
  // polling de km, sede a confirmar y propuesta de "Sugerir orden".
  const [returnLegKmSource, setReturnLegKmSource] = useState<KmSource | null>(null)
  const [selectedStopKey, setSelectedStopKey] = useState<string | null>(null)
  const [kmPollRun, setKmPollRun] = useState(0)
  const [kmPollTimedOut, setKmPollTimedOut] = useState(false)
  const [kmNotice, setKmNotice] = useState<string | null>(null)
  const [geolocationTarget, setGeolocationTarget] = useState<{ branchId: number; name: string } | null>(null)
  const [proposal, setProposal] = useState<SuggestOrderProposal | null>(null)
  const [suggestError, setSuggestError] = useState<string | null>(null)
  const [isSuggesting, setIsSuggesting] = useState(false)

  // Spec 016 (aclaración 7, R7, contracts/api.md): `view` decide. `chain`
  // (Gestor de la cadena) va aparte; `past_crew` es la vista completa de quien
  // salió del recorrido, solo lectura y sin acciones; `full`, la normal.
  const detail = route && !isChainReadOnlyView(route) ? route : null
  const statusCode = detail?.status?.code ?? null
  // Spec 016 (T025, aclaraciones 7 y 20): quien salió solo consulta lo suyo.
  const crewReadOnly = detail !== null && collectionRouteView(detail) === 'past_crew'
  const canExecuteRoutes = canExecuteAnyRoute && !crewReadOnly
  const canSignManifests = canSignAnyManifest && !crewReadOnly
  // Spec 016 (T022, T023, contracts): Logística, Administrador o staff (`transport_schedules.update`), en CONF y EJEC.
  const canReassign = canUpdate && !crewReadOnly && (statusCode === 'CONF' || statusCode === 'EJEC')
  // Spec 014 (T072, aclaraciones 30 y 36): aviso previo de tripulación sin cuenta activa.
  const missingCrew = detail?.missing_crew ?? []
  const crewMissing = missingCrew.length > 0 && (statusCode === 'BOR' || statusCode === 'CONF')
  const editable = canUpdate && (statusCode === 'BOR' || statusCode === 'CONF')
  const executing = canExecuteRoutes && statusCode === 'EJEC'

  // `organization_id` en las peticiones: SOLO para el personal de EcoLink
  // (con el del recorrido). Los endpoints del planificador (`pending-items`,
  // `unload-branches`, `board`) lo prohíben al tenant y responden 422.
  const staffRouteOrganizationId = isPlatformStaff ? (detail?.organization_id ?? undefined) : undefined
  const organizationId = isPlatformStaff ? (detail?.organization_id ?? null) : tenantOrganizationId
  // Spec 014 (US3): `/resources` exige `transport_schedules.read` (403 al Conductor/Auxiliar).
  const resources = useRouteResources(staffRouteOrganizationId, Boolean(detail) && canPlan)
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
    // FR-011: con la base confirmada, el regreso cuenta para "parcial".
    returnLegRequired: detail?.start_branch?.location?.status === 'CONFIRMED',
  })
  const { reset } = editor
  const editorRef = useRef(editor)
  editorRef.current = editor
  const returnSourceRef = useRef(returnLegKmSource)
  returnSourceRef.current = returnLegKmSource
  // Spec 012b (R4): el km de regreso tiene cambios sin guardar (escrito o
  // "Recalcular regreso"); el polling no lo pisa, sea cual sea su `source`.
  const returnLegDirtyRef = useRef(false)

  const applyRoute = useCallback(
    (next: CollectionRouteAny) => {
      setRoute(next)
      if (!isChainReadOnlyView(next)) {
        setHeader(headerFromDetail(next))
        setReturnLegKm(next.return_leg_km === null ? '' : String(next.return_leg_km))
        setReturnLegKmSource(next.return_leg_km_source ?? null)
        returnLegDirtyRef.current = false
        reset(stopsFromDetail(next))
        setIsHeaderDirty(false)
      }
      setKmPollTimedOut(false)
      setKmNotice(null)
      setHasConflict(false)
      setServerErrors(null)
      setClientErrors({})
    },
    [reset]
  )

  // Spec 013 (prueba en navegador): solo se aplica la respuesta de la última
  // recarga; una vieja que llega tarde no pisa la tarjeta ya firmada.
  const loadSeqRef = useRef(0)
  const load = useCallback(async () => {
    const seq = ++loadSeqRef.current
    setIsLoading(true)
    try {
      const { collection_route: loaded } = await fetchCollectionRoute(routeId)
      if (seq !== loadSeqRef.current) return
      applyRoute(loaded)
      setLoadError(null)
    } catch (error) {
      if (seq !== loadSeqRef.current) return
      setLoadError(error instanceof Error ? error.message : 'Error inesperado.')
    } finally {
      if (seq === loadSeqRef.current) setIsLoading(false)
    }
  }, [routeId, applyRoute])

  useEffect(() => {
    if (isAuthorized) void load()
  }, [isAuthorized, load])

  // Spec 012b (US2, research R4): llegan los km del job. Solo se aplican si la
  // versión y el orden local coinciden; no cuentan como cambio del usuario.
  const applyKmStatus = useCallback((data: CollectionRouteKmStatus, version: number) => {
    const status = editorRef.current.applyKm(data, version)
    setRoute((current) => {
      if (!current || isChainReadOnlyView(current)) return current
      const calculation = { ...(current.km_calculation ?? { requested_at: null }), ...data.km_calculation }
      if (status !== 'applied') return { ...current, km_calculation: calculation }
      return {
        ...current,
        km_calculation: calculation,
        total_km: data.total_km,
        km_is_partial: data.km_is_partial,
        total_duration_seconds: data.total_duration_seconds,
        missing_locations: data.missing_locations,
        return_leg_km: data.return_leg.km,
        return_leg_km_source: data.return_leg.source,
        return_leg_duration_seconds: data.return_leg.duration_seconds,
        return_leg_geometry: data.return_leg.geometry,
      }
    })
    if (status === 'version_mismatch') {
      setKmNotice('El recorrido cambió; recargue para ver los km calculados.')
      return
    }
    if (status === 'order_changed') {
      setKmNotice('Los km se calcularon para el orden guardado; se recalcularán al guardar el orden nuevo.')
      return
    }
    if (!returnLegDirtyRef.current && (returnSourceRef.current !== 'MANUAL' || data.return_leg.source === 'MANUAL')) {
      setReturnLegKm(data.return_leg.km === null ? '' : String(data.return_leg.km))
      setReturnLegKmSource(data.return_leg.source)
    }
  }, [])

  const kmStatusCode = detail?.km_calculation?.status ?? null
  const detailId = detail?.id ?? null
  const detailVersion = detail?.version ?? null
  useEffect(() => {
    if (detailId === null || detailVersion === null || kmStatusCode !== 'PENDING') return
    let cancelled = false
    let attempts = 0
    let timer: ReturnType<typeof setTimeout> | undefined
    setKmPollTimedOut(false)
    const tick = async () => {
      attempts += 1
      try {
        const { data } = await fetchCollectionRouteKm(detailId)
        if (cancelled) return
        if (data.km_calculation.status !== 'PENDING') {
          applyKmStatus(data, detailVersion)
          return
        }
      } catch {
        if (cancelled) return
      }
      if (attempts >= KM_POLL_MAX_ATTEMPTS) {
        setKmPollTimedOut(true)
        return
      }
      timer = setTimeout(() => void tick(), KM_POLL_INTERVAL_MS)
    }
    timer = setTimeout(() => void tick(), KM_POLL_INTERVAL_MS)
    return () => {
      cancelled = true
      if (timer) clearTimeout(timer)
    }
  }, [detailId, detailVersion, kmStatusCode, kmPollRun, applyKmStatus])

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
      departure_at: bogotaLocalToIso(header.departureLocal) ?? header.departureLocal,
      planned_end_at: bogotaLocalToIso(header.plannedEndLocal),
      return_leg_km: Number.isFinite(returnKm) ? returnKm : null,
      ...(returnLegKmSource ? { return_leg_km_source: returnLegKmSource } : {}),
      observations: detail?.observations ?? null,
      stops: toStopPayloads(editor.stops),
    }
  }

  // Spec 012b (US2, FR-009): "Calcular km" sobre lo guardado.
  async function calculateKm() {
    if (!detail) return
    setKmNotice(null)
    setActionError(null)
    setIsWorking(true)
    try {
      const result = await calculateCollectionRouteKm(detail.id, { expectedVersion: detail.version })
      applyRoute(result.collection_route)
    } catch (error) {
      if (error instanceof ConflictError) setHasConflict(true)
      else setKmNotice(geoErrorMessage(error))
    } finally {
      setIsWorking(false)
    }
  }

  // Spec 012b (US4, FR-016 a FR-019): la propuesta no guarda nada.
  async function suggestOrder() {
    if (!detail) return
    setSuggestError(null)
    setIsSuggesting(true)
    try {
      const result = await suggestCollectionRouteOrder(detail.id, { expectedVersion: detail.version })
      setProposal(result.proposal)
    } catch (error) {
      const rejection = suggestOrderRejectionOf(error)
      if (rejection) setSuggestError(rejection.message)
      else if (error instanceof ConflictError) setHasConflict(true)
      else if (error instanceof GeoServiceError && error.code === 'ROUTING_UNAVAILABLE')
        setSuggestError('El servicio de rutas no responde: no se pudo sugerir un orden. Puede seguir ordenando a mano.')
      else setSuggestError(error instanceof GeoServiceError ? (GEO_MESSAGES[error.code] ?? error.message) : geoErrorMessage(error))
    } finally {
      setIsSuggesting(false)
    }
  }

  function acceptProposal() {
    if (!proposal) return
    editor.applyProposal(proposal, (id) => {
      const plant = plantOptions.find((option) => option.id === id)
      return plant ? { id: plant.id, name: plant.name, organization_id: plant.organization_id } : null
    })
    setProposal(null)
    setNotices(['Propuesta aplicada. Revise el orden y guarde los cambios.'])
  }

  function describeProposalStop(stopId: number | null | undefined, scheduleId?: number | null): string | null {
    const stop = editor.stops.find(
      (candidate) =>
        (stopId !== null && stopId !== undefined && candidate.stop_id === stopId) ||
        (candidate.stop_type === 'PICKUP' && scheduleId !== null && scheduleId !== undefined && candidate.transport_schedule_id === scheduleId)
    )
    if (!stop) return null
    return stop.stop_type === 'PICKUP' ? stop.service_request.request_code : `Descargue en ${stop.unload_branch?.name ?? 'planta'}`
  }

  function plantNameOf(id: number): string | null {
    const local = editor.stops.find((stop) => stop.stop_type === 'UNLOAD' && stop.unload_branch?.id === id)
    if (local && local.stop_type === 'UNLOAD') return local.unload_branch?.name ?? null
    return plantOptions.find((option) => option.id === id)?.name ?? null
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

  async function runAction(
    action: () => Promise<{ collection_route: CollectionRouteDetail }>,
    success?: (route: CollectionRouteDetail) => string[],
    /** I1: qué marca se intentaba ("llegada"/"salida"), para el aviso de `ALREADY_RECORDED`. */
    checkpointLabel?: CheckpointWord
  ) {
    setActionError(null)
    setNotices([])
    setDepartBlock(null)
    setCrewBlock(null)
    setIsWorking(true)
    try {
      const result = await action()
      applyRoute(result.collection_route)
      if (success) setNotices(success(result.collection_route))
      return true
    } catch (error) {
      // Spec 014 (contracts §1): 422 con `code` del orden estricto.
      const rejected = rejectionOf(error)
      if (rejected?.code === 'MANIFEST_NOT_SIGNED') {
        setDepartBlock(rejected)
        return false
      }
      if (rejected?.code === 'CREW_ACCOUNT_REQUIRED') {
        setCrewBlock(rejected)
        return false
      }
      if (rejected) {
        setActionError(rejectionMessage(rejected, checkpointLabel))
        // Otra pestaña u otra persona ya la registró: se muestra la vigente.
        if (rejected.code === 'ALREADY_RECORDED') void load()
        return false
      }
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

  // Quinta ronda (contracts "issue-manifest"): recolección Recogida sin
  // manifiesto. 409 con `manifest_load` = ya existía, se va a él; 409 sin
  // él = versión vieja (aviso de recarga); 422 en `stop` = el mensaje.
  async function issueManifest(stopId: number | null) {
    if (!route || isChainReadOnlyView(route) || stopId === null) return
    setActionError(null)
    setNotices([])
    setIssuedManifest(null)
    setIsWorking(true)
    try {
      const result = await issueCollectionRouteStopManifest(route.id, stopId, { expectedVersion: route.version })
      applyRoute(result.collection_route)
      setMissingManifests(null)
      setIssuedManifest(result.manifest_load)
    } catch (error) {
      const existing = error instanceof ConflictError ? (error.body?.manifest_load as { id?: number } | undefined) : undefined
      if (existing?.id) {
        router.push(`/admin/manifest-loads/${existing.id}`)
      } else if (error instanceof ConflictError) {
        setHasConflict(true)
      } else {
        const errors = splitRouteErrors(error)
        setActionError([...errors.general, ...Object.values(errors.fields)].join(' ') || null)
      }
    } finally {
      setIsWorking(false)
    }
  }

  // Spec 014 (FR-001, decisión 3): la salida del punto de inicio pone el recorrido En ruta.
  function departStart() {
    if (!detail) return
    void runAction(
      () => startCollectionRoute(detail.id, { expectedVersion: detail.version }),
      (updated) => [
        updated.start_departure
          ? `Salida del punto de inicio registrada a las ${formatTime(updated.start_departure.recorded_at)}. El recorrido está en ruta.`
          : 'El recorrido está en ruta.',
      ],
      'salida'
    )
  }

  // Spec 014 (US1, FR-002, FR-009, CU-037.3): "Registrar llegada".
  function arriveAt(stop: EditorStop) {
    if (!detail || stop.stop_id === null) return
    const stopId = stop.stop_id
    void runAction(
      () => arriveCollectionRouteStop(detail.id, stopId, { expectedVersion: detail.version }),
      (updated) => {
        const at = updated.stops.find((candidate) => candidate.id === stopId)?.checkpoints?.arrival?.recorded_at
        return [at ? `Llegada registrada a las ${formatTime(at)}.` : 'Llegada registrada.']
      },
      'llegada'
    )
  }

  // Spec 014 (US1, FR-007, FR-008, FR-010, CU-035.5): "Registrar salida"; la del
  // último punto pendiente finaliza el recorrido.
  function departFrom(stop: EditorStop) {
    if (!detail || stop.stop_id === null) return
    const stopId = stop.stop_id
    void runAction(
      () => departCollectionRouteStop(detail.id, stopId, { expectedVersion: detail.version }),
      (updated) => {
        if (updated.status?.code === 'FIN') return ['Salida registrada. El recorrido quedó Finalizado.']
        const at = updated.stops.find((candidate) => candidate.id === stopId)?.checkpoints?.departure?.recorded_at
        return [at ? `Salida registrada a las ${formatTime(at)}.` : 'Salida registrada.']
      },
      'salida'
    )
  }

  async function confirm() {
    if (!detail) return
    setConfirmOpen(false)
    setActionError(null)
    setCrewBlock(null)
    setIsWorking(true)
    try {
      const result = await confirmCollectionRoute(detail.id, { expectedVersion: detail.version })
      applyRoute(result.collection_route)
      setNotices([
        'Recorrido confirmado. Se avisó por correo a los Generadores.',
        `Solicitudes de Descargue creadas: ${result.unload_requests.map((ur) => ur.request_number).join(', ') || 'ninguna'}.`,
      ])
    } catch (error) {
      const rejected = rejectionOf(error)
      if (rejected?.code === 'CREW_ACCOUNT_REQUIRED') {
        setCrewBlock(rejected)
        return
      }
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

  if (isChainReadOnlyView(route)) return <CollectionRouteReadOnlyView route={route} />
  const current = route

  const errors = { ...clientErrors, ...(serverErrors?.fields ?? {}) }

  // Spec 012b: km, capacidades, sedes por confirmar y mapa.
  const capabilities = current.capabilities
  const routingAvailable = capabilities?.routing ?? false
  // Hallazgo web 2026-11-10: el motivo lo da el backend (`routing_reason`), no se deduce.
  const routingReason = capabilities?.routing_reason ?? null
  const routingRetry = routingAvailable ? routingRetryMessage(routingReason, current.km_calculation?.status) : null
  const kmPending = current.km_calculation?.status === 'PENDING'
  const kmMessage = kmStatusMessage(current.km_calculation)
  const canCalculateKm = canUpdate && (statusCode === 'BOR' || statusCode === 'CONF' || statusCode === 'EJEC')
  const canSuggestOrder = canUpdate && (statusCode === 'BOR' || statusCode === 'CONF') && capabilities !== undefined
  const suggestReason = isDirty ? 'Guarde los cambios para sugerir un orden.' : capabilities?.suggest_order ? null : suggestOrderReasonLabel(capabilities?.suggest_order_reason)
  const missingLocations = current.missing_locations ?? []
  const hasCalculatedLeg = editor.stops.some((stop) => stop.leg_km_source === 'CALCULATED') || returnLegKmSource === 'CALCULATED'
  const savedLastKey = current.stops.length > 0 ? stopsFromDetail(current).at(-1)?.key ?? null : null

  return (
    <div className="flex flex-col gap-4">
      <div className="flex flex-wrap items-center gap-2">
        {canPlan ? (
          <Link href={`/admin/collection-routes${current.route_date ? `?date=${current.route_date}` : ''}`} className="text-sm text-primary underline-offset-4 hover:underline">
            ← Volver al tablero
          </Link>
        ) : (
          <Link href="/admin/my-routes" className="text-sm text-primary underline-offset-4 hover:underline">
            ← Volver a mis recorridos
          </Link>
        )}
      </div>

      {crewReadOnly && (
        <div role="status" aria-label="Solo lectura" className="flex flex-wrap items-center gap-2 rounded-lg border border-border bg-muted/50 p-3 text-sm">
          <Badge variant="outline">Solo lectura</Badge>
          <span>Solo lectura: ya no estás asignado a este recorrido. Ves los puntos que ejecutaste; no puedes registrar marcas ni firmar.</span>
        </div>
      )}
      {quickResult && (
        <div role="status" aria-label="Resultado de la reasignación" className="flex flex-col gap-1 rounded-lg border border-primary/40 bg-primary/5 p-3 text-sm">
          <span>
            {quickResult.message}
            {quickResult.target && (
              <>
                {' '}
                <Link href={`/admin/collection-routes/${quickResult.target.id}`} className="font-medium text-blue-700 underline-offset-4 hover:underline dark:text-blue-400">
                  {quickResult.target.route_code}
                </Link>
                .
              </>
            )}
          </span>
          {quickResult.warnings.map((warning, index) => (
            <span key={`${warning.code}-${index}`} className="text-amber-800 dark:text-amber-300">
              {warning.message}
            </span>
          ))}
        </div>
      )}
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
      {crewBlock && <CrewAccountBlock rejection={crewBlock} />}
      {crewMissing && !crewBlock && <MissingCrewNotice missing={missingCrew} />}
      {/* Spec 028 (Clarification 21): resultado de "Corregir cargada". */}
      {loadedNotice && (
        <div role="status" aria-label="Cargada corregida" className="flex flex-wrap items-center gap-3 rounded-lg border border-primary/40 bg-primary/5 p-3 text-sm">
          <span>{loadedNotice}</span>
          <Button type="button" size="sm" variant="ghost" onClick={() => setLoadedNotice(null)}>
            Cerrar
          </Button>
        </div>
      )}
      {issuedManifest && (
        <div role="status" aria-label="Manifiesto generado" className="flex flex-wrap items-center gap-3 rounded-lg border border-primary/40 bg-primary/5 p-3 text-sm">
          <span>{`Se generó el manifiesto ${issuedManifest.manifest_number}. Falta firmarlo.`}</span>
          {canSignManifests ? (
            <Button type="button" size="sm" onClick={() => setSigningManifestId(issuedManifest.id)}>
              Ir a firmar
            </Button>
          ) : (
            <Link href={`/admin/manifest-loads/${issuedManifest.id}`} className="font-medium text-primary underline-offset-4 hover:underline">
              Ver manifiesto
            </Link>
          )}
        </div>
      )}
      {missingManifests && (
        <div role="alert" aria-label="Manifiestos sin firmar" className="flex flex-col gap-2 rounded-lg border border-destructive bg-destructive/5 p-3 text-sm">
          <span className="font-medium">{missingManifests.message}</span>
          <ul className="flex flex-col gap-1">
            {missingManifests.list.map((item) => (
              <li key={item.stop_id} className="flex flex-wrap items-center gap-2">
                <span>
                  {[`Parada ${item.stop_sequence ?? '—'}`, item.generator, item.branch].filter(Boolean).join(' · ')}
                  {item.manifest_load_id === null ? ' · sin manifiesto' : ' · '}
                </span>
                {item.manifest_load_id !== null && (
                  <Link href={`/admin/manifest-loads/${item.manifest_load_id}`} className="font-medium text-primary underline-offset-4 hover:underline">
                    {`${item.manifest_number ?? 'Manifiesto'} (${manifestStatusLabel(item.status)})`}
                  </Link>
                )}
                {item.manifest_load_id === null &&
                  canUpdate &&
                  editor.stops.some((candidate) => candidate.stop_type === 'PICKUP' && candidate.stop_id === item.stop_id && candidate.can_generate_manifest) && (
                    <Button
                      type="button"
                      size="sm"
                      aria-label={`Generar manifiesto de la parada ${item.stop_sequence ?? ''}`.trim()}
                      disabled={isWorking}
                      onClick={() => void issueManifest(item.stop_id)}
                    >
                      Generar manifiesto
                    </Button>
                  )}
                {item.manifest_load_id !== null && canSignManifests && (
                  <Button type="button" size="sm" variant="outline" onClick={() => setSigningManifestId(item.manifest_load_id)}>
                    {`Firmar ${item.manifest_number ?? 'manifiesto'}`}
                  </Button>
                )}
              </li>
            ))}
          </ul>
          <span className="text-xs text-muted-foreground">
            Firme cada manifiesto (encargado del Generador y conductor) y vuelva a marcar el descargue.
          </span>
        </div>
      )}
      {departBlock && (
        <div role="alert" aria-label="Manifiesto sin firmar" className="flex flex-wrap items-center gap-2 rounded-lg border border-destructive bg-destructive/5 p-3 text-sm">
          <span className="font-medium">{departBlock.message}</span>
          {departBlock.manifest_load && (
            <>
              <Link href={`/admin/manifest-loads/${departBlock.manifest_load.id}`} className="font-medium text-blue-700 underline-offset-4 hover:underline dark:text-blue-400">
                {`${departBlock.manifest_load.manifest_number} (${manifestStatusLabel(departBlock.manifest_load.status)})`}
              </Link>
              {canSignManifests && (
                <Button type="button" size="sm" onClick={() => departBlock.manifest_load && setSigningManifestId(departBlock.manifest_load.id)}>
                  {`Firmar ${departBlock.manifest_load.manifest_number}`}
                </Button>
              )}
            </>
          )}
        </div>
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
          {crewReadOnly && <Badge variant="outline">Solo lectura</Badge>}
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
            readOnly={!editable}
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

      {/* Spec 016 (T024, US3-5, FR-011): vehículo y tripulación por tramo. */}
      <RouteSegmentsCard segments={current.segments ?? []} />

      {current.warnings.length > 0 && (
        <section aria-label="Advertencias" className="rounded-lg border border-amber-500/60 bg-amber-50 p-3 text-sm dark:bg-amber-950/30">
          <p className="font-medium">Advertencias</p>
          <ul className="ml-4 list-disc">
            {current.warnings.map((warning, index) => {
              const position = warningStopPosition(warning)
              return (
                <li key={`${warning.code}-${index}`}>
                  {position !== null && <span className="font-medium">Parada {position}: </span>}
                  {warningMessage(warning)}
                </li>
              )
            })}
          </ul>
          {isDirty && <p className="mt-1 text-xs text-muted-foreground">Las advertencias se actualizan al guardar.</p>}
        </section>
      )}

      {/* Spec 012b (US3, FR-012): mapa sincronizado con la lista. */}
      <Card>
        <CardHeader>
          <CardTitle className="text-base">Mapa del recorrido</CardTitle>
        </CardHeader>
        <CardContent>
          <RouteMapPanel
            stops={editor.stops}
            startBranch={current.start_branch}
            returnLegGeometry={current.return_leg_geometry ?? null}
            returnLegFromKey={savedLastKey}
            selectedKey={selectedStopKey}
            onSelect={setSelectedStopKey}
          />
        </CardContent>
      </Card>

      <Card>
        <CardHeader className="flex flex-row flex-wrap items-center justify-between gap-2">
          <CardTitle className="flex items-center gap-2 text-base">
            Paradas
            <Badge variant="secondary">{editor.stops.length}</Badge>
          </CardTitle>
          <div className="flex flex-wrap items-center gap-2">
            <span className="text-sm">
              {/* Spec 016 (aclaración 7): a quien salió le llega `total_km: null` y solo sus paradas; sumarlas daría un total falso. */}
              {crewReadOnly
                ? 'Total: —'
                : editor.km.total === null
                  ? 'Total: sin km'
                  : `Total: ${formatKm(editor.km.total)}${editor.km.isPartial ? ' (parcial)' : ''}`}
            </span>
            {canCalculateKm && (
              <Button type="button" size="sm" variant="outline" disabled={!routingAvailable || isDirty || isWorking || kmPending} onClick={() => void calculateKm()}>
                Calcular km
              </Button>
            )}
            {canSuggestOrder && (
              <Button
                type="button"
                size="sm"
                variant="outline"
                disabled={isDirty || isWorking || isSuggesting || !capabilities?.suggest_order}
                onClick={() => void suggestOrder()}
              >
                {isSuggesting ? 'Sugiriendo…' : 'Sugerir orden'}
              </Button>
            )}
          </div>
        </CardHeader>
        <CardContent className="flex flex-col gap-3">
          {canCalculateKm && !routingAvailable && capabilities !== undefined && (
            <p className="text-xs text-muted-foreground">
              Calcular km: {unavailableReasonLabel(routingReason)}. Los km se pueden escribir a mano.
            </p>
          )}
          {canCalculateKm && routingAvailable && isDirty && <p className="text-xs text-muted-foreground">Guarde los cambios para calcular km.</p>}
          {canCalculateKm && routingRetry && <p className="text-xs text-muted-foreground">{routingRetry}</p>}
          {canSuggestOrder && suggestReason && <p className="text-xs text-muted-foreground">{suggestReason}</p>}
          {suggestError && (
            <p role="alert" className="text-sm text-destructive">
              {suggestError}
            </p>
          )}
          {(kmMessage || kmNotice) && (
            <div role="status" className="flex flex-wrap items-center gap-2 text-sm">
              {kmMessage && <span>{kmMessage}</span>}
              {kmNotice && <span>{kmNotice}</span>}
              {kmPending && kmPollTimedOut && (
                <>
                  <span className="text-muted-foreground">El cálculo sigue en curso.</span>
                  <Button type="button" size="sm" variant="outline" onClick={() => setKmPollRun((value) => value + 1)}>
                    Actualizar
                  </Button>
                </>
              )}
            </div>
          )}
          {missingLocations.length > 0 && (
            <section aria-label="Sedes por confirmar" className="rounded-lg border border-amber-500/60 bg-amber-50 p-3 text-sm dark:bg-amber-950/30">
              <p className="font-medium">Falta confirmar la ubicación (los tramos que las tocan quedan sin calcular):</p>
              <ul className="mt-1 flex flex-col gap-1">
                {missingLocations.map((missing) => (
                  <li key={`${missing.role}-${missing.branch_id}-${missing.stop_id ?? 'base'}`} className="flex flex-wrap items-center gap-2">
                    <span>
                      Falta confirmar: {missing.name} ({MISSING_ROLE_LABEL[missing.role]})
                    </span>
                    {missing.can_confirm && (
                      <Button
                        type="button"
                        size="sm"
                        variant="link"
                        className="h-auto p-0 text-blue-700 dark:text-blue-400"
                        aria-label={`Confirmar ubicación de ${missing.name}`}
                        onClick={() => setGeolocationTarget({ branchId: missing.branch_id, name: missing.name })}
                      >
                        Confirmar ubicación
                      </Button>
                    )}
                  </li>
                ))}
              </ul>
            </section>
          )}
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

          {/* Spec 014 (FR-001): el punto de inicio, con su única marca ("Registrar salida"). */}
          {(statusCode === 'CONF' || statusCode === 'EJEC' || statusCode === 'FIN' || current.start_departure) && (
            <StartPointRow
              branchName={current.start_branch?.name ?? null}
              plannedAt={current.departure_at}
              departure={current.start_departure ?? null}
              canDepart={canExecuteRoutes && statusCode === 'CONF' && !current.start_departure}
              onDepart={departStart}
              disabledReason={
                isDirty
                  ? 'Guarde los cambios antes de registrar la salida.'
                  : crewMissing
                    ? 'No se puede registrar la salida: la tripulación no tiene cuenta activa.'
                    : null
              }
              describedBy={crewMissing ? MISSING_CREW_NOTICE_ID : undefined}
              isBusy={isWorking}
              onVoid={
                current.start_departure?.can_void && !crewReadOnly
                  ? () => current.start_departure && setVoidTarget({ checkpoint: current.start_departure, description: 'Salida del punto de inicio' })
                  : undefined
              }
            />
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
            onLegKmChange={editor.setLegKm}
            onRecalculateLeg={editor.recalculateLeg}
            routingAvailable={routingAvailable}
            kmPending={kmPending}
            showKm={!crewReadOnly}
            selectedKey={selectedStopKey}
            onSelect={setSelectedStopKey}
            executing={executing}
            isBusy={isWorking}
            onCollect={(stop) => setExecution({ mode: 'collect', stop })}
            onNotCollected={(stop) => setExecution({ mode: 'not_collected', stop })}
            renderUnloadReception={
              canExecuteRoutes
                ? (stop, { readOnly }) =>
                    stop.stop_id === null ? null : (
                      <UnloadReceptionPanel
                        routeId={current.id}
                        stopId={stop.stop_id}
                        readOnly={readOnly}
                        canReadConciliations={permissions.includes('conciliations.read')}
                        onChanged={() => void load()}
                        onMissingManifests={(message, list) => setMissingManifests({ message, list })}
                      />
                    )
                : undefined
            }
            canSignManifests={canSignManifests}
            onSignManifest={(stop) => stop.manifest_load && setSigningManifestId(stop.manifest_load.id)}
            onCorrectQuantities={canUpdate ? (stop) => setCorrection(stop) : undefined}
            onGenerateManifest={canUpdate ? (stop) => void issueManifest(stop.stop_id) : undefined}
            // Spec 028 (Clarification 21): el botón sale solo con `can_correct_loaded` en algún ítem.
            onCorrectLoaded={
              !crewReadOnly
                ? (stop) => {
                    setLoadedNotice(null)
                    setLoadedCorrection(stop)
                  }
                : undefined
            }
            onArrive={executing ? arriveAt : undefined}
            onDepart={executing ? departFrom : undefined}
            onVoidCheckpoint={
              crewReadOnly
                ? undefined
                : (stop, type, checkpoint) => {
                    const position = editor.stops.findIndex((candidate) => candidate.key === stop.key) + 1
                    setVoidTarget({ checkpoint, description: `${type === 'ARRIVAL' ? 'Llegada a' : 'Salida de'} ${stopDescription(stop, position)}` })
                  }
            }
            onAddAdditionalWaste={canUpdate && executing ? setAdditionalTarget : undefined}
            onWithdrawAdditionalWaste={canUpdate && executing ? (stop, item) => setWithdrawTarget({ stop, item }) : undefined}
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
                  setReturnLegKmSource('MANUAL')
                  returnLegDirtyRef.current = true
                  setIsHeaderDirty(true)
                }}
              />
            </div>
            {(returnLegKmSource || (kmPending && returnLegKm === '')) && (
              <span data-testid="return-leg-source" className="pb-2 text-xs text-muted-foreground">
                {kmPending && returnLegKm === '' && returnLegKmSource !== 'MANUAL'
                  ? 'calculando…'
                  : returnLegKmSource === 'MANUAL'
                    ? 'manual'
                    : returnLegKm === ''
                      ? 'se calcula al guardar'
                      : 'calculado'}
              </span>
            )}
            {editable && routingAvailable && returnLegKmSource === 'MANUAL' && (
              <Button
                type="button"
                size="sm"
                variant="ghost"
                onClick={() => {
                  setReturnLegKm('')
                  setReturnLegKmSource('CALCULATED')
                  returnLegDirtyRef.current = true
                  setIsHeaderDirty(true)
                }}
              >
                Recalcular regreso
              </Button>
            )}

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

          {hasCalculatedLeg && current.km_calculation?.attribution && (
            <p className="text-[11px] text-muted-foreground">{current.km_calculation.attribution}</p>
          )}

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
          <Button
            type="button"
            variant="outline"
            disabled={isDirty || isWorking || crewMissing}
            aria-describedby={crewMissing ? MISSING_CREW_NOTICE_ID : undefined}
            onClick={requestConfirm}
          >
            Confirmar recorrido
          </Button>
        )}
        {/* Spec 014 (FR-001, FR-010): "Poner en ruta" pasó a "Registrar salida" del
            punto de inicio y "Finalizar recorrido" se retiró (la salida del
            último punto finaliza el recorrido). */}
        {/* Spec 016 (T022, T023): acciones rápidas sin abrir el editor completo. */}
        {canReassign && (
          <>
            <Button
              type="button"
              variant="outline"
              disabled={isWorking || isDirty}
              onClick={() => {
                setQuickResult(null)
                setReassignOpen(true)
              }}
            >
              Reasignar
            </Button>
            <Button
              type="button"
              variant="outline"
              disabled={isWorking || isDirty}
              onClick={() => {
                setQuickResult(null)
                setTransferOpen(true)
              }}
            >
              Traspasar recolecciones
            </Button>
          </>
        )}
        {canCancel && (statusCode === 'BOR' || statusCode === 'CONF') && (
          <Button type="button" variant="destructive" disabled={isWorking} onClick={() => setCancelOpen(true)}>
            Cancelar recorrido
          </Button>
        )}
        {isDirty && canUpdate && (statusCode === 'BOR' || statusCode === 'CONF') && (
          <span className="self-center text-xs text-muted-foreground">
            {statusCode === 'CONF'
              ? 'Guarde los cambios antes de registrar la salida, reasignar o traspasar.'
              : 'Guarde los cambios antes de confirmar o registrar la salida.'}
          </span>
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

      <SuggestOrderDialog
        open={proposal !== null}
        proposal={proposal}
        isConfirmed={statusCode === 'CONF'}
        describeStop={describeProposalStop}
        plantName={plantNameOf}
        onAccept={acceptProposal}
        onDiscard={() => setProposal(null)}
      />

      <Dialog open={geolocationTarget !== null} onOpenChange={(open) => !open && setGeolocationTarget(null)}>
        <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
          <DialogHeader>
            <DialogTitle>Ubicación de {geolocationTarget?.name}</DialogTitle>
            <DialogDescription>Confirme el punto de la sede. Al confirmarlo se recalculan los km de los recorridos que la usan.</DialogDescription>
          </DialogHeader>
          {geolocationTarget && (
            <BranchGeolocationPanel
              branchId={geolocationTarget.branchId}
              onConfirmed={() => {
                setGeolocationTarget(null)
                if (isDirty) setKmNotice('Ubicación confirmada. Guarde los cambios o recargue para ver el mapa y los km actualizados.')
                else void load()
              }}
            />
          )}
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
            const mode = execution.mode
            const stopId = execution.stop.stop_id
            setExecution(null)
            applyRoute(updated)
            setNotices([mode === 'collect' ? 'Recolección marcada como recogida. Firme el manifiesto de cargue.' : 'Recolección marcada como no recogida. Se avisó al Generador.'])
            // Spec 013 (FR-001, FR-004): al marcar Recogido se abre la firma.
            if (mode === 'collect' && canSignManifests) {
              const collected = updated.stops.find((candidate) => candidate.id === stopId)
              const manifest = collected && collected.stop_type === 'PICKUP' ? collected.manifest_load : null
              if (manifest) setSigningManifestId(manifest.id)
            }
          }}
        />
      )}

      {reassignOpen && (
        <ReassignResourcesDialog
          route={current}
          resources={resources}
          onClose={() => setReassignOpen(false)}
          onConflict={() => {
            setReassignOpen(false)
            setHasConflict(true)
          }}
          onDone={(result) => {
            setReassignOpen(false)
            const vehicleChanged = result.collection_route.vehicle?.id !== current.vehicle?.id
            applyRoute(result.collection_route)
            setNotices([])
            setQuickResult({
              message:
                statusCode === 'EJEC'
                  ? vehicleChanged
                    ? 'Transbordo registrado. Desde ahora ejecutan y firman el vehículo y la tripulación nuevos.'
                    : 'Cambio de tripulación registrado. Desde ahora ejecuta y firma la tripulación nueva.'
                  : 'Recursos reasignados. Se actualizaron las Solicitudes de Descargue y se avisó a los afectados.',
              warnings: result.warnings,
            })
          }}
        />
      )}

      {transferOpen && (
        <TransferStopsDialog
          route={current}
          organizationId={staffRouteOrganizationId}
          onClose={() => setTransferOpen(false)}
          onConflict={() => {
            setTransferOpen(false)
            setHasConflict(true)
          }}
          onDone={(result, stopIds) => {
            setTransferOpen(false)
            const moved = stopIds.length
            applyRoute(result.source_route)
            setNotices([])
            setQuickResult({
              message: `Se ${moved === 1 ? 'traspasó 1 recolección' : `traspasaron ${moved} recolecciones`} a`,
              target: { id: result.target_route.id, route_code: result.target_route.route_code },
              warnings: result.warnings,
            })
          }}
        />
      )}

      {voidTarget && (
        <CheckpointVoidDialog
          routeId={current.id}
          version={current.version}
          checkpoint={voidTarget.checkpoint}
          description={voidTarget.description}
          onClose={() => setVoidTarget(null)}
          onConflict={() => {
            setVoidTarget(null)
            setHasConflict(true)
          }}
          onDone={(updated) => {
            setVoidTarget(null)
            applyRoute(updated)
            setNotices(['Marca anulada. Puede volver a registrarla.'])
          }}
        />
      )}

      {additionalTarget && additionalTarget.stop_id !== null && (
        <AdditionalWasteDialog
          routeId={current.id}
          version={current.version}
          stopId={additionalTarget.stop_id}
          stopLabel={[additionalTarget.service_request.request_code, additionalTarget.generator?.legal_name].filter(Boolean).join(' · ')}
          onClose={() => setAdditionalTarget(null)}
          onConflict={() => {
            setAdditionalTarget(null)
            setHasConflict(true)
          }}
          onDone={(result) => {
            setAdditionalTarget(null)
            applyRoute(result.collection_route)
            setNotices([
              'Residuo adicional agregado al punto. Regístrelo con su peso real al marcar Recogido.',
              ...result.warnings.map((warning) => warning.message),
            ])
          }}
        />
      )}

      {withdrawTarget && withdrawTarget.stop.stop_id !== null && (
        <WithdrawAdditionalWasteDialog
          routeId={current.id}
          version={current.version}
          stopId={withdrawTarget.stop.stop_id}
          itemId={withdrawTarget.item.waste_service_request_item_id}
          wasteName={withdrawTarget.item.waste?.name ?? 'Residuo'}
          onClose={() => setWithdrawTarget(null)}
          onConflict={() => {
            setWithdrawTarget(null)
            setHasConflict(true)
          }}
          onDone={(updated) => {
            setWithdrawTarget(null)
            applyRoute(updated)
            setNotices(['Residuo adicional retirado del punto.'])
          }}
        />
      )}

      {loadedCorrection && (
        <LoadedCorrectionDialog
          routeId={current.id}
          stop={loadedCorrection}
          onClose={() => setLoadedCorrection(null)}
          onDone={(message) => {
            setLoadedCorrection(null)
            setLoadedNotice(message)
          }}
        />
      )}

      {correction && (
        <CorrectQuantitiesDialog
          routeId={current.id}
          version={current.version}
          stop={correction}
          onClose={() => setCorrection(null)}
          onConflict={() => {
            setCorrection(null)
            setHasConflict(true)
          }}
          onDone={(result) => {
            setCorrection(null)
            applyRoute(result.collection_route)
            setNotices([
              result.voided_manifest_load
                ? `Se anuló el manifiesto ${result.voided_manifest_load.manifest_number} y se generó ${result.manifest_load.manifest_number} para firmar.`
                : `Se generó el manifiesto ${result.manifest_load.manifest_number} para firmar.`,
            ])
            if (canSignManifests) setSigningManifestId(result.manifest_load.id)
          }}
        />
      )}

      {signingManifestId !== null && (
        <ManifestSigningDialog
          manifestLoadId={signingManifestId}
          onSigned={(signed) => {
            // La tarjeta se actualiza con la respuesta de la firma, sin esperar
            // la recarga; cualquier recarga en vuelo queda invalidada.
            loadSeqRef.current += 1
            setIsLoading(false)
            applyRoute({
              ...current,
              stops: current.stops.map((stop) =>
                stop.stop_type === 'PICKUP' && stop.manifest_load?.id === signed.id
                  ? { ...stop, manifest_load: { ...stop.manifest_load, status: signed.status, signatures_done: signed.signatures.length } }
                  : stop
              ),
            })
          }}
          onClose={() => {
            setSigningManifestId(null)
            void load()
          }}
        />
      )}
    </div>
  )
}

