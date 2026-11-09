'use client'

import { useEffect, useMemo, useRef, useState } from 'react'
import { useRouter } from 'next/navigation'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent } from '@/components/ui/card'
import { Checkbox } from '@/components/ui/checkbox'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Progress } from '@/components/ui/progress'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import {
  ApiValidationError,
  createServiceRequest,
  fetchEligibleWastesForCounterparty,
  fetchServiceRequestCounterparties,
  fetchBranches,
  fetchOrganization,
  fetchMeasurementUnits,
  fetchPackagingTypes,
  fetchPhysicalStates,
  submitServiceRequest,
  updateServiceRequest,
  type AdminBranch,
  type AdminMeasurementUnit,
  type AdminPackagingType,
  type EligibleWasteForCounterparty,
  type ServiceRequestCounterparty,
  type AdminPhysicalState,
} from 'app/features/admin/api'
import { useAuth, useRequireAuth } from 'app/provider/auth'
import { OrganizationQuickSelect } from '../OrganizationQuickSelect'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'

const TOTAL_STEPS = 6

const STEP_TITLES: Record<number, string> = {
  1: 'Información General',
  2: 'Selección de Residuos',
  3: 'Logística del Servicio',
  4: 'Requerimientos Especiales',
  5: 'Evidencias y Documentos',
  6: 'Confirmación y Envío',
}

// Prioridad -- ver AVISO en `ServiceRequestPriority`/`AdminServiceRequest`
// (types.ts): `priority` es VARCHAR(20) libre en el backend, SIN catálogo ni
// whitelist. Estas 4 opciones (código/etiqueta/subtítulo) se tomaron
// LITERALMENTE del Figma "Solicitud de Servicio" (fileKey
// pX6vqXxnJ66YSIYpE7v9pV, node 635:5846) -- no confirmadas contra un
// catálogo canónico, señalado como flag en el resumen del lote.
const PRIORITY_OPTIONS: { value: string; label: string; sublabel: string }[] = [
  { value: 'LOW', label: 'Baja', sublabel: 'No urgente' },
  { value: 'MEDIUM', label: 'Media', sublabel: 'Rutinaria' },
  { value: 'HIGH', label: 'Alta', sublabel: 'Prioritaria' },
  { value: 'CRITICAL', label: 'Crítica', sublabel: 'Urgente/RESPEL' },
]

// `request_source` -- mismo tipo de AVISO que `priority` (VARCHAR(30) libre,
// default real del backend 'PORTAL'). Opciones no confirmadas contra
// catálogo, solo la primera ("Portal Cliente") viene literal del Figma.
const REQUEST_SOURCE_OPTIONS = [
  { value: 'PORTAL', label: 'Portal Cliente' },
  { value: 'PHONE', label: 'Teléfono' },
  { value: 'EMAIL', label: 'Correo Electrónico' },
  { value: 'MANUAL', label: 'Registro Manual' },
]

// "Tipo de Acceso al Sitio" (Paso 3) -- NO existe columna dedicada en
// `waste_service_requests` (ver esquema-bd, punto 15) para este campo ni
// para "Ubicación de Carga"/"Instrucciones de Ingreso": se persisten en
// `metadata` (JSONB genérico ya pensado para extensiones no confirmadas
// como columna propia), nunca inventados como columnas reales. Mismo
// tratamiento para "Requiere Acta de Servicio"/"Requiere Certificado
// Prioritario" del Paso 4 -- ver `buildCreatePayload()` más abajo.
const SITE_ACCESS_OPTIONS = [
  { value: 'EASY', label: 'Fácil — Acceso directo' },
  { value: 'MODERATE', label: 'Moderado — Requiere coordinación previa' },
  { value: 'DIFFICULT', label: 'Difícil — Requiere permisos especiales' },
]

// El 422 por ítem (`items.{i}.waste_id`, spec 005 FR-012: "El residuo «X» está
// excluido de la sede «Y».") trae el mensaje útil; el `message` genérico no.
function itemWasteError(error: ApiValidationError): string | undefined {
  const key = Object.keys(error.errors).find((field) => /^items\.\d+\.waste_id$/.test(field))
  return key ? error.firstError(key) : undefined
}

function errorMessage(error: unknown, key: string): string {
  if (error instanceof ApiValidationError) {
    return error.firstError(key) ?? itemWasteError(error) ?? error.message
  }
  return error instanceof Error ? error.message : 'Error inesperado.'
}

// Spec 011 (FR-017): el 422 del envío trae TODOS los errores, por ítem
// (`items.N.campo`, ya con «residuo» en el mensaje) y de cabecera
// (`counterparty_organization_id` por cartera, `requested_collection_date`,
// `relationship`...). Se muestran todos, no solo el primero.
function validationErrorList(error: unknown): string[] {
  if (!(error instanceof ApiValidationError)) return []
  const messages = Object.values(error.errors).flat()
  return Array.from(new Set(messages))
}

// Spec 011 (FR-016, R5): el backend valida la fecha deseada con "hoy" en la
// zona de la organización Generadora (`organizations.timezone`). Respaldo
// America/Bogota (la zona por defecto del backend) cuando la zona viene nula o
// no es válida. Tenant: `organization_timezone` de /api/user; platform staff:
// detalle de la organización elegida.
const DEFAULT_TIMEZONE = 'America/Bogota'

function todayIn(timezone: string | null): string {
  const format = (timeZone: string) =>
    new Intl.DateTimeFormat('en-CA', { year: 'numeric', month: '2-digit', day: '2-digit', timeZone }).format(new Date())
  if (!timezone) return format(DEFAULT_TIMEZONE)
  try {
    return format(timezone)
  } catch {
    // Zona no reconocida por el navegador (RangeError): respaldo.
    return format(DEFAULT_TIMEZONE)
  }
}

// Spec 011 (FR-018): cantidad ingresada pero no mayor que cero.
function isNonPositiveQuantity(value: string): boolean {
  if (value.trim().length === 0) return false
  const quantity = Number(value)
  return !Number.isFinite(quantity) || quantity <= 0
}

function Textarea({
  id,
  value,
  onChange,
  placeholder,
  rows = 3,
  disabled,
}: {
  id: string
  value: string
  onChange: (value: string) => void
  placeholder?: string
  rows?: number
  disabled?: boolean
}) {
  return (
    <textarea
      id={id}
      value={value}
      rows={rows}
      placeholder={placeholder}
      disabled={disabled}
      onChange={(event) => onChange(event.target.value)}
      className="w-full min-w-0 rounded-lg border border-input bg-transparent px-2.5 py-1.5 text-sm outline-none placeholder:text-muted-foreground focus-visible:border-ring focus-visible:ring-3 focus-visible:ring-ring/50 disabled:opacity-60"
    />
  )
}

type ChecklistItem = { label: string; complete: boolean }

function ChecklistList({ items }: { items: ChecklistItem[] }) {
  return (
    <ul className="flex flex-col gap-1.5">
      {items.map((item) => (
        <li key={item.label} className="flex items-center gap-2 text-xs">
          <span className={item.complete ? 'text-emerald-600' : 'text-muted-foreground'}>{item.complete ? '✓' : '○'}</span>
          <span className={item.complete ? '' : 'text-muted-foreground'}>{item.label}</span>
        </li>
      ))}
    </ul>
  )
}

// Residuo elegible para Solicitud de Servicio -- Paso 2. El gate es el ESTADO
// (`APR`), el mismo que aplica `ServiceRequestController`: hasta 2026-08-14 se
// pedía `with_viable_treatment=1`, un eje invisible para el usuario -- un
// residuo podía verse "Clasificado" y aun así no aparecer aquí, sin que nada lo
// explicara.
//
// Desde 2026-08-18 la forma la fija el backend (`GET /service-requests/eligible-wastes`),
// que ya devuelve los residuos ACOTADOS a la contraparte elegida en el paso 1 y
// resuelve la atribución -- misma regla que valida `store()`.
type EligibleWaste = EligibleWasteForCounterparty
type EligibleApproval = EligibleWasteForCounterparty['approvals'][number]

async function loadEligibleWastes(
  counterpartyOrganizationId: number,
  organizationId?: number | string,
  branchId?: number
): Promise<EligibleWaste[]> {
  // Una sola petición: antes se pedían TODOS los residuos `APR` y luego sus
  // evaluaciones RESIDUO POR RESIDUO (N+1 de red). Ahora el backend devuelve
  // solo los atribuibles a la contraparte elegida en el paso 1.
  // Spec 005 (FR-011): con Sede Solicitante, el backend omite los residuos
  // excluidos de esa sede. Sin sede elegida todavía se piden sin filtro.
  const { wastes } = await fetchEligibleWastesForCounterparty(counterpartyOrganizationId, { organizationId, branchId })

  return wastes
}

type ItemState = {
  key: string
  wasteId: number
  wasteName: string
  wasteCode: string | null
  approvals: EligibleApproval[]
  wasteTreatmentApprovalId: number | null
  estimatedQuantity: string
  measurementUnitId: number | null
  packagingType: string
  physicalStateId: number | null
  requiresForklift: boolean
  requiresIsolation: boolean
}

function approvalLabel(approval: EligibleApproval): string {
  return `${approval.treatment_name ?? '—'} · ${approval.gestor_name ?? '—'}`
}

type WizardState = {
  organizationId: number | null
  organizationLabel: string | null
  // Destinatario de la solicitud (2026-08-18). Se elige ANTES que los residuos
  // a propósito: así la regla de "un solo destinatario" es estructural y no una
  // validación al final que obligue a rehacer el paso 2.
  counterpartyId: number | null
  branchId: number | null
  requestedCollectionDate: string
  estimatedReadyDate: string
  priority: string
  requestSource: string
  observations: string
  siteAccessType: string
  requiresLiftPlatform: boolean
  requiresContainerReturn: boolean
  estimatedHeight: string
  estimatedWidth: string
  estimatedLength: string
  loadingLocation: string
  entryInstructions: string
  requiresAudit: boolean
  requiresPhotoRecord: boolean
  requiresServiceReport: boolean
  requiresPriorityCertificate: boolean
  operationalNotes: string
  // Spec 011 (FR-029): servicio exclusivo, editable solo en Borrador.
  isExclusiveService: boolean
}

const initialState: WizardState = {
  organizationId: null,
  organizationLabel: null,
  counterpartyId: null,
  branchId: null,
  requestedCollectionDate: '',
  estimatedReadyDate: '',
  priority: 'MEDIUM',
  requestSource: 'PORTAL',
  observations: '',
  siteAccessType: '',
  requiresLiftPlatform: false,
  requiresContainerReturn: false,
  estimatedHeight: '',
  estimatedWidth: '',
  estimatedLength: '',
  loadingLocation: '',
  entryInstructions: '',
  requiresAudit: false,
  requiresPhotoRecord: false,
  requiresServiceReport: false,
  requiresPriorityCertificate: false,
  operationalNotes: '',
  isExclusiveService: false,
}

/**
 * Wizard de 6 pasos (Figma fileKey pX6vqXxnJ66YSIYpE7v9pV, node 635:5846 en
 * adelante -- Información General/Residuos/Logística/Requerimientos/
 * Evidencias/Confirmación), CU-014 (Solicitudes de Servicio, Fase 1b).
 *
 * DIFERENCIA DELIBERADA vs. el patrón de `WasteWizard.tsx` (persistencia
 * progresiva por paso): `ServiceRequestController::store()` exige `items`
 * desde la PRIMERA creación (`required|array|min:1`) y `update()` NO expone
 * sync de ítems (solo campos de cabecera, ver docblock del controller) --
 * por eso este wizard es 100% estado local hasta que el usuario llega al
 * Paso 6 y hace clic en "Guardar Borrador"/"Enviar Solicitud". Una vez
 * creada la solicitud (`serviceRequestId` fijado), el Paso 2 pasa a
 * SOLO LECTURA -- los ítems ya no se pueden modificar desde este asistente
 * (el backend no lo permite); ediciones posteriores de cabecera se hacen
 * desde `ServiceRequestDetailScreen.tsx` mientras el estado siga en DRAFT.
 * Por el mismo motivo, este wizard es SOLO DE CREACIÓN -- no soporta
 * retomar un borrador existente (a diferencia de `WasteWizard`).
 */
export function ServiceRequestWizard() {
  const router = useRouter()
  const { user } = useAuth()
  const { isAuthorized } = useRequireAuth('service_requests.create')
  const isPlatformStaff = Boolean(user?.is_platform_staff)

  const [serviceRequestId, setServiceRequestId] = useState<number | string | null>(null)
  const [step, setStep] = useState(1)
  const [state, setStateRaw] = useState<WizardState>(initialState)
  const [items, setItems] = useState<ItemState[]>([])

  const [branches, setBranches] = useState<AdminBranch[]>([])
  const [measurementUnits, setMeasurementUnits] = useState<AdminMeasurementUnit[]>([])
  const [physicalStates, setPhysicalStates] = useState<AdminPhysicalState[]>([])
  const [packagingTypes, setPackagingTypes] = useState<AdminPackagingType[]>([])

  const [counterparties, setCounterparties] = useState<ServiceRequestCounterparty[]>([])
  const [isLoadingCounterparties, setIsLoadingCounterparties] = useState(false)

  // Residuos elegibles y el estado de SU petición en un solo objeto: `key` es
  // para qué (organización, destinatario, sede) se pidió, así los ítems solo se
  // verifican contra la lista de la sede ACTUAL. Lista, carga y error cambian
  // juntos en un único setState (revisión de código, spec 005).
  const [eligible, setEligible] = useState<{
    key: string | null
    status: 'idle' | 'loading' | 'loaded' | 'error'
    wastes: EligibleWaste[]
    error: string | null
  }>({ key: null, status: 'idle', wastes: [], error: null })
  // Última clave cargada CON ÉXITO: evita repetir la petición al moverse entre
  // pasos. Es un ref, no estado, para que fijarla no vuelva a disparar el efecto.
  const eligibleLoadedKeyRef = useRef<string | null>(null)
  const [eligibleRetry, setEligibleRetry] = useState(0)
  const eligibleWastes = eligible.wastes
  const isLoadingWastes = eligible.status === 'loading'
  const [wastesSearch, setWastesSearch] = useState('')

  const [isSaving, setIsSaving] = useState(false)
  const [saveError, setSaveError] = useState<string | null>(null)
  const [saveMessage, setSaveMessage] = useState<string | null>(null)
  const [isSubmitting, setIsSubmitting] = useState(false)
  const [submitError, setSubmitError] = useState<string | null>(null)
  // Spec 011 (FR-017): lista completa de errores del 422 (por ítem y cabecera).
  const [validationErrors, setValidationErrors] = useState<string[]>([])
  // Zona de la organización Generadora, si el cliente la conoce (ver `todayIn`).
  // Se guarda con la organización a la que pertenece, para no usar la zona
  // de una organización anterior mientras llega la nueva.
  const [fetchedTimezone, setFetchedTimezone] = useState<{ organizationId: number; timezone: string | null } | null>(null)
  // 422 del servidor en `requested_collection_date`: se muestra en el campo
  // aunque la validación del cliente no vea problema (zonas distintas cerca
  // de medianoche, por ejemplo). Se limpia al cambiar la fecha.
  const [serverDateError, setServerDateError] = useState<string | null>(null)
  // Tenant: `organization_timezone` de /api/user. Staff: la de la organización
  // elegida (`fetchOrganization`). Nula o inválida -> America/Bogota (`todayIn`).
  const organizationTimezone = isPlatformStaff
    ? fetchedTimezone?.organizationId === state.organizationId
      ? fetchedTimezone.timezone
      : null
    : (user?.organization_timezone ?? null)
  const today = todayIn(organizationTimezone)

  const itemsLocked = serviceRequestId !== null

  function setState(patch: Partial<WizardState>) {
    setStateRaw((current) => ({ ...current, ...patch }))
  }

  // Catálogos de referencia -- todos de solo lectura.
  useEffect(() => {
    if (!isAuthorized) return
    Promise.all([
      fetchMeasurementUnits({ perPage: 100, status: 'active' }).then((result) => setMeasurementUnits(result.data)),
      fetchPhysicalStates({ perPage: 100, status: 'active' }).then((result) => setPhysicalStates(result.data)),
      fetchPackagingTypes({ perPage: 100, status: 'active' }).then((result) => setPackagingTypes(result.data)),
    ]).catch(() => {})
  }, [isAuthorized])

  // Sedes de la organización -- mismo criterio que WasteWizard.tsx: para
  // tenant users, fetchBranches() ya acota por su propia organización
  // server-side; para platform staff, se filtra por la organización elegida
  // en el Paso 1.
  useEffect(() => {
    if (!isAuthorized) return
    if (isPlatformStaff && !state.organizationId) {
      setBranches([])
      return
    }
    fetchBranches({ perPage: 100, organizationId: isPlatformStaff ? state.organizationId! : undefined })
      .then((result) => setBranches(result.data))
      .catch(() => setBranches([]))
  }, [isAuthorized, isPlatformStaff, state.organizationId])

  useEffect(() => {
    const organizationId = state.organizationId
    if (!isAuthorized || !isPlatformStaff || !organizationId) return
    let cancelled = false
    fetchOrganization(organizationId)
      .then((result) => {
        if (!cancelled) setFetchedTimezone({ organizationId, timezone: result.organization.timezone || null })
      })
      .catch(() => {
        if (!cancelled) setFetchedTimezone({ organizationId, timezone: null })
      })
    return () => {
      cancelled = true
    }
  }, [isAuthorized, isPlatformStaff, state.organizationId])

  // Contrapartes posibles -- se cargan al entrar (paso 1) y cuando cambia la
  // organización dueña (platform staff eligiendo por cuenta de otro).
  useEffect(() => {
    if (!isAuthorized || itemsLocked) return
    if (isPlatformStaff && !state.organizationId) return
    let cancelled = false
    setIsLoadingCounterparties(true)
    fetchServiceRequestCounterparties({ organizationId: isPlatformStaff ? state.organizationId! : undefined })
      .then((result) => {
        if (!cancelled) setCounterparties(result.counterparties)
      })
      .catch(() => {
        if (!cancelled) setCounterparties([])
      })
      .finally(() => {
        if (!cancelled) setIsLoadingCounterparties(false)
      })
    return () => {
      cancelled = true
    }
  }, [isAuthorized, itemsLocked, isPlatformStaff, state.organizationId])

  // Residuos elegibles (ver AVISO completo en `loadEligibleWastes()` arriba)
  // -- se cargan al entrar al Paso 2, mientras la solicitud no se haya
  // creado todavía. Spec 005 (FR-013): también se recargan al cambiar la Sede
  // Solicitante si ya hay ítems agregados, aunque el usuario esté en otro
  // paso, para marcar ANTES de guardar los que no aplican en la nueva sede.
  const hasItems = items.length > 0
  const eligibleOrganizationId = isPlatformStaff ? state.organizationId : null
  const eligibleKey =
    state.counterpartyId === null ? null : `${eligibleOrganizationId ?? ''}|${state.counterpartyId}|${state.branchId ?? ''}`
  useEffect(() => {
    if (!isAuthorized || itemsLocked) return
    if (step !== 2 && !hasItems) return
    if (isPlatformStaff && !state.organizationId) return
    // Sin destinatario no hay qué ofrecer: el paso 1 lo exige antes de avanzar.
    if (state.counterpartyId === null || eligibleKey === null) return
    if (eligibleKey === eligibleLoadedKeyRef.current) return
    // `cancelled` solo descarta respuestas de una petición ya reemplazada: la
    // nueva petición fija su propio estado `loading`, así que el indicador de
    // carga nunca queda colgado de una petición vieja.
    let cancelled = false
    setEligible((current) => ({ ...current, key: eligibleKey, status: 'loading', error: null }))
    loadEligibleWastes(
      state.counterpartyId,
      isPlatformStaff ? state.organizationId! : undefined,
      state.branchId ?? undefined
    ).then(
      (result) => {
        if (cancelled) return
        eligibleLoadedKeyRef.current = eligibleKey
        setEligible({ key: eligibleKey, status: 'loaded', wastes: result, error: null })
      },
      (error) => {
        if (cancelled) return
        setEligible({
          key: eligibleKey,
          status: 'error',
          wastes: [],
          error: error instanceof Error ? error.message : 'Error inesperado.',
        })
      }
    )
    return () => {
      cancelled = true
    }
  }, [
    isAuthorized,
    step,
    hasItems,
    itemsLocked,
    isPlatformStaff,
    state.organizationId,
    state.counterpartyId,
    state.branchId,
    eligibleKey,
    eligibleRetry,
  ])

  // Verificación "Residuos aplican en la sede" (spec 005, FR-013): ítems ya
  // agregados cuyo residuo está excluido de la Sede Solicitante actual. Solo
  // se da por cumplida con la lista de ESA sede cargada con éxito: cargando o
  // con error queda pendiente y bloquea guardar y enviar. El backend vuelve a
  // validar al guardar y al enviar (FR-012).
  const branchCheck = useMemo((): {
    status: 'ok' | 'loading' | 'error'
    notApplicable: ItemState[]
  } => {
    if (itemsLocked || items.length === 0 || state.branchId === null || eligibleKey === null) {
      return { status: 'ok', notApplicable: [] }
    }
    if (eligible.key !== eligibleKey || eligible.status === 'loading' || eligible.status === 'idle') {
      return { status: 'loading', notApplicable: [] }
    }
    if (eligible.status === 'error') return { status: 'error', notApplicable: [] }
    const eligibleIds = new Set(eligible.wastes.map((entry) => entry.waste.id))
    return { status: 'ok', notApplicable: items.filter((item) => !eligibleIds.has(item.wasteId)) }
  }, [itemsLocked, items, state.branchId, eligibleKey, eligible])
  const itemsNotApplicable = branchCheck.notApplicable
  const branchCheckComplete = branchCheck.status === 'ok' && itemsNotApplicable.length === 0
  const notApplicableIds = new Set(itemsNotApplicable.map((item) => item.wasteId))

  // Platform staff: la sede y el destinatario son de la organización elegida;
  // al cambiarla dejan de valer, y con ellos los residuos ya agregados (antes
  // se mandaba la sede vieja con la organización nueva y eligible-wastes
  // respondía 422 -- revisión de código, spec 005).
  function changeOrganization(organizationId: number | null, organizationLabel: string | null) {
    if (organizationId === state.organizationId) {
      setState({ organizationLabel })
      return
    }
    setItems([])
    setState({ organizationId, organizationLabel, branchId: null, counterpartyId: null })
  }

  function toggleWasteSelected(entry: EligibleWaste, checked: boolean) {
    if (itemsLocked) return
    setItems((current) => {
      if (!checked) {
        return current.filter((item) => item.wasteId !== entry.waste.id)
      }
      if (current.some((item) => item.wasteId === entry.waste.id)) return current
      const defaultApproval = entry.approvals.length === 1 ? entry.approvals[0].id : null
      return [
        ...current,
        {
          key: `waste-${entry.waste.id}`,
          wasteId: entry.waste.id,
          wasteName: entry.waste.name,
          wasteCode: entry.waste.code,
          approvals: entry.approvals,
          wasteTreatmentApprovalId: defaultApproval,
          estimatedQuantity: '',
          measurementUnitId: null,
          packagingType: '',
          physicalStateId: null,
          requiresForklift: false,
          requiresIsolation: false,
        },
      ]
    })
  }

  function updateItem(wasteId: number, patch: Partial<ItemState>) {
    if (itemsLocked) return
    setItems((current) => current.map((item) => (item.wasteId === wasteId ? { ...item, ...patch } : item)))
  }

  function removeItem(wasteId: number) {
    if (itemsLocked) return
    setItems((current) => current.filter((item) => item.wasteId !== wasteId))
  }

  const totalEstimatedQuantity = useMemo(
    () => items.reduce((sum, item) => sum + (Number(item.estimatedQuantity) || 0), 0),
    [items]
  )

  // Volumen de carga (m³) -- fórmula simple Alto × Ancho × Largo (cm) /
  // 1.000.000, sin validación adicional contra el Figma (que muestra un
  // valor de ejemplo no necesariamente derivado de la misma fórmula).
  const calculatedVolume = useMemo(() => {
    const h = Number(state.estimatedHeight)
    const w = Number(state.estimatedWidth)
    const l = Number(state.estimatedLength)
    if (!h || !w || !l) return null
    return Math.round(((h * w * l) / 1_000_000) * 100) / 100
  }, [state.estimatedHeight, state.estimatedWidth, state.estimatedLength])

  function buildHeaderPayload() {
    return {
      branch_id: state.branchId ?? undefined,
      requested_collection_date: state.requestedCollectionDate || undefined,
      estimated_ready_date: state.estimatedReadyDate || undefined,
      estimated_total_weight: totalEstimatedQuantity > 0 ? totalEstimatedQuantity : undefined,
      estimated_total_volume: calculatedVolume ?? undefined,
      requires_lift_platform: state.requiresLiftPlatform,
      requires_audit: state.requiresAudit,
      requires_photo_record: state.requiresPhotoRecord,
      requires_container_return: state.requiresContainerReturn,
      estimated_height: state.estimatedHeight ? Number(state.estimatedHeight) : undefined,
      estimated_width: state.estimatedWidth ? Number(state.estimatedWidth) : undefined,
      estimated_length: state.estimatedLength ? Number(state.estimatedLength) : undefined,
      observations: state.observations || undefined,
      request_source: state.requestSource,
      priority: state.priority,
      is_exclusive_service: state.isExclusiveService,
      metadata: {
        site_access_type: state.siteAccessType || undefined,
        loading_location: state.loadingLocation || undefined,
        entry_instructions: state.entryInstructions || undefined,
        requires_service_report: state.requiresServiceReport,
        requires_priority_certificate: state.requiresPriorityCertificate,
        operational_notes: state.operationalNotes || undefined,
      },
    }
  }

  function buildItemsPayload() {
    return items.map((item) => ({
      waste_id: item.wasteId,
      waste_treatment_approval_id: item.wasteTreatmentApprovalId ?? undefined,
      estimated_quantity: item.estimatedQuantity ? Number(item.estimatedQuantity) : undefined,
      measurement_unit_id: item.measurementUnitId ?? undefined,
      packaging_type: item.packagingType || undefined,
      physical_state_id: item.physicalStateId ?? undefined,
      requires_forklift: item.requiresForklift,
      requires_isolation: item.requiresIsolation,
    }))
  }

  async function persist(): Promise<number | string | null> {
    setSaveError(null)
    setValidationErrors([])
    // Spec 011 (FR-016, FR-018): mismas reglas que el backend, antes de llamarlo.
    if (isRequestedDatePast) {
      setSaveError('Corrija la Fecha Deseada de Recolección (Paso 1): no puede estar en el pasado.')
      return null
    }
    if (itemsWithInvalidQuantity.length > 0) {
      setSaveError('Corrija las cantidades (Paso 2): deben ser mayores que cero.')
      return null
    }
    setIsSaving(true)
    try {
      if (!serviceRequestId) {
        if (items.length === 0) {
          setSaveError('Debe seleccionar al menos un residuo (Paso 2) antes de guardar.')
          return null
        }
        if (!state.branchId) {
          setSaveError('Debe seleccionar la Sede Solicitante (Paso 1) antes de guardar.')
          return null
        }
        if (isPlatformStaff && !state.organizationId) {
          setSaveError('Selecciona la organización dueña de la solicitud.')
          return null
        }
        if (state.counterpartyId === null) {
          setSaveError('Debe seleccionar el destinatario de la solicitud (Paso 1) antes de guardar.')
          return null
        }
        if (branchCheck.status === 'loading') {
          setSaveError('Espere a que termine la verificación de la sede: se están cargando sus residuos.')
          return null
        }
        if (branchCheck.status === 'error') {
          setSaveError(
            'No se puede guardar sin verificar los residuos de la sede: use "Reintentar" en el aviso de arriba.'
          )
          return null
        }
        if (itemsNotApplicable.length > 0) {
          setSaveError('Quite los residuos que no aplican en la sede solicitante antes de guardar.')
          return null
        }
        const { service_request: created } = await createServiceRequest({
          ...buildHeaderPayload(),
          branch_id: state.branchId,
          // Solo al CREAR: `update()` lo rechaza, porque cambiarlo invalidaría
          // los ítems, atados a las evaluaciones de esa contraparte.
          counterparty_organization_id: state.counterpartyId,
          organization_id: isPlatformStaff ? state.organizationId! : undefined,
          items: buildItemsPayload(),
        })
        setServiceRequestId(created.id)
        return created.id
      }
      await updateServiceRequest(serviceRequestId, buildHeaderPayload())
      return serviceRequestId
    } catch (error) {
      if (error instanceof ApiValidationError) setServerDateError(error.firstError('requested_collection_date') ?? null)
      const messages = validationErrorList(error)
      if (messages.length > 1) {
        setValidationErrors(messages)
      } else {
        setSaveError(errorMessage(error, 'branch_id'))
      }
      return null
    } finally {
      setIsSaving(false)
    }
  }

  async function handleSaveDraft() {
    setSaveMessage(null)
    const id = await persist()
    if (id) setSaveMessage('Borrador guardado.')
  }

  async function handleNext() {
    setStep((current) => Math.min(TOTAL_STEPS, current + 1))
  }

  function handlePrevious() {
    setSaveError(null)
    setSaveMessage(null)
    setStep((current) => Math.max(1, current - 1))
  }

  async function handleSubmitRequest() {
    setSubmitError(null)
    setIsSubmitting(true)
    try {
      const id = await persist()
      if (!id) return
      await submitServiceRequest(id)
      router.push(`/admin/service-requests/${id}`)
    } catch (error) {
      if (error instanceof ApiValidationError) setServerDateError(error.firstError('requested_collection_date') ?? null)
      const messages = validationErrorList(error)
      if (messages.length > 0) {
        setValidationErrors(messages)
      } else {
        setSubmitError(errorMessage(error, 'items'))
      }
    } finally {
      setIsSubmitting(false)
    }
  }

  const itemsWithApproval = items.filter((item) => item.wasteTreatmentApprovalId != null)
  const itemsWithInvalidQuantity = items.filter((item) => isNonPositiveQuantity(item.estimatedQuantity))
  const itemsFullyReady = items.every(
    (item) =>
      item.wasteTreatmentApprovalId != null &&
      item.estimatedQuantity.trim().length > 0 &&
      !isNonPositiveQuantity(item.estimatedQuantity) &&
      item.measurementUnitId != null
  )
  // Spec 011 (FR-016): la fecha deseada, si se indicó, no puede estar en el pasado.
  const isRequestedDatePast = state.requestedCollectionDate !== '' && state.requestedCollectionDate < today

  const finalChecklist: ChecklistItem[] = useMemo(
    () => [
      { label: 'Destinatario seleccionado', complete: state.counterpartyId != null },
      { label: 'Sede solicitante seleccionada', complete: state.branchId != null },
      { label: 'Al menos un residuo seleccionado', complete: items.length > 0 },
      { label: 'Todos los ítems con tratamiento asignado', complete: items.length > 0 && itemsWithApproval.length === items.length },
      { label: 'Todos los ítems con cantidad (mayor que cero) y unidad', complete: items.length > 0 && itemsFullyReady },
      { label: 'Fecha deseada no está en el pasado', complete: !isRequestedDatePast },
      // Spec 005 (FR-013): no se envía con residuos excluidos de la sede.
      { label: 'Residuos aplican en la sede', complete: branchCheckComplete },
    ],
    [state.counterpartyId, state.branchId, items, itemsWithApproval.length, itemsFullyReady, branchCheckComplete, isRequestedDatePast]
  )

  const isReadyToSubmit = finalChecklist.every((item) => item.complete)

  const stepChecklist: ChecklistItem[] = useMemo(() => {
    if (step === 1) {
      return [
        { label: 'Destinatario', complete: state.counterpartyId != null },
        { label: 'Sede Solicitante', complete: state.branchId != null },
        {
          label: 'Fecha Deseada de Recolección',
          complete: state.requestedCollectionDate.trim().length > 0 && !isRequestedDatePast,
        },
        { label: 'Prioridad', complete: state.priority.trim().length > 0 },
      ]
    }
    if (step === 2) {
      return [
        { label: 'Residuos seleccionados', complete: items.length > 0 },
        { label: 'Tratamiento por ítem', complete: items.length > 0 && itemsWithApproval.length === items.length },
        { label: 'Cantidades mayores que cero', complete: items.length > 0 && itemsWithInvalidQuantity.length === 0 },
        { label: 'Residuos aplican en la sede', complete: branchCheckComplete },
      ]
    }
    if (step === 3) {
      return [{ label: 'Dimensiones de carga', complete: calculatedVolume != null }]
    }
    return finalChecklist
  }, [step, state, items, itemsWithApproval.length, itemsWithInvalidQuantity.length, isRequestedDatePast, branchCheckComplete, calculatedVolume, finalChecklist])

  if (!isAuthorized) {
    return (
      <EcoLinkSpinner />
    )
  }

  const filteredWastes = wastesSearch.trim()
    ? eligibleWastes.filter((entry) => {
        const haystack = `${entry.waste.name} ${entry.waste.code ?? ''}`.toLowerCase()
        return haystack.includes(wastesSearch.trim().toLowerCase())
      })
    : eligibleWastes

  return (
    <div className="grid grid-cols-1 gap-4 lg:grid-cols-[1fr_360px]">
      <Card>
        <CardContent className="flex flex-col gap-4">
          <div className="flex items-center justify-between border-b border-border pb-3">
            <h2 className="text-sm font-semibold">
              Paso {step} de {TOTAL_STEPS} — {STEP_TITLES[step]}
            </h2>
            <Badge variant="outline">{step}/6</Badge>
          </div>

          {step === 1 && (
            <div className="flex flex-col gap-4">
              {isPlatformStaff && (
                <OrganizationQuickSelect
                  label="Organización"
                  htmlId="serviceRequestOrganizationId"
                  required
                  capability="can_generate_waste"
                  selectedId={state.organizationId}
                  selectedLabel={state.organizationLabel}
                  onSelect={(result) => changeOrganization(result.id, result.legal_name)}
                  onClear={() => changeOrganization(null, null)}
                />
              )}

              {/* Destinatario ANTES que los residuos (2026-08-18): la regla
                  del destinatario único deja de ser una validación al final y
                  pasa a estructurar el asistente. Solo se ofrecen contrapartes
                  con relación comercial activa Y con residuos listos, para no
                  llevar a un paso 2 vacío. */}
              <div className="flex flex-col gap-1.5">
                <Label htmlFor="counterpartyId" required>Destinatario de la Solicitud</Label>
                {isLoadingCounterparties ? (
                  <EcoLinkSpinner label='Cargando destinatarios…' />
                ) : counterparties.length === 0 ? (
                  <p className="text-sm text-muted-foreground">
                    No hay Gestores ni Subgestores con residuos aprobados listos para solicitar. Primero necesitas un
                    residuo Aprobado con su tratamiento asignado.
                  </p>
                ) : (
                  <Select
                    items={counterparties.map((c) => ({ value: String(c.id), label: c.legal_name }))}
                    value={state.counterpartyId !== null ? String(state.counterpartyId) : null}
                    onValueChange={(value) => {
                      // Cambiar de destinatario invalida los residuos ya
                      // elegidos: pertenecen a la contraparte anterior.
                      setItems([])
                      setState({ counterpartyId: value !== null ? Number(value) : null })
                    }}
                  >
                    <SelectTrigger id="counterpartyId" aria-required="true" disabled={itemsLocked}>
                      <SelectValue placeholder="Selecciona a quién va dirigida" />
                    </SelectTrigger>
                    <SelectContent>
                      {/* Spec 011 (FR-015): con bloqueo de cartera se ve marcado y
                          no se puede escoger; el backend también lo rechaza. */}
                      {counterparties.map((counterparty) => (
                        <SelectItem
                          key={counterparty.id}
                          value={String(counterparty.id)}
                          disabled={counterparty.cartera_blocked}
                        >
                          {counterparty.legal_name} · {counterparty.role === 'SUBGESTOR' ? 'Subgestor' : 'Gestor'} ·{' '}
                          {counterparty.cartera_blocked
                            ? 'Bloqueo de cartera'
                            : `${counterparty.ready_wastes_count} residuo(s) listo(s)`}
                        </SelectItem>
                      ))}
                    </SelectContent>
                  </Select>
                )}
                {counterparties.some((counterparty) => counterparty.cartera_blocked) && (
                  <p className="text-xs text-muted-foreground">
                    Los destinatarios con bloqueo de cartera no se pueden escoger hasta que se levante el bloqueo.
                  </p>
                )}
              </div>

              <div className="flex flex-col gap-1.5">
                <Label htmlFor="branchId" required>Sede Solicitante</Label>
                <Select
                  items={branches.map((b) => ({ value: String(b.id), label: b.name }))}
                  value={state.branchId !== null ? String(state.branchId) : null}
                  onValueChange={(value) => setState({ branchId: value !== null ? Number(value) : null })}
                >
                  <SelectTrigger id="branchId" aria-required="true">
                    <SelectValue placeholder="Selecciona una sede" />
                  </SelectTrigger>
                  <SelectContent>
                    {branches.map((branch) => (
                      <SelectItem key={branch.id} value={String(branch.id)}>
                        {branch.name}
                      </SelectItem>
                    ))}
                  </SelectContent>
                </Select>
              </div>

              <div className="grid grid-cols-1 gap-4 border-t border-border pt-3 sm:grid-cols-2">
                <div className="flex flex-col gap-1.5">
                  <Label htmlFor="requestedCollectionDate">Fecha Deseada de Recolección</Label>
                  <Input
                    id="requestedCollectionDate"
                    type="date"
                    min={today}
                    aria-invalid={isRequestedDatePast || serverDateError != null || undefined}
                    aria-describedby={
                      [
                        isRequestedDatePast ? 'requestedCollectionDateError' : null,
                        serverDateError ? 'requestedCollectionDateServerError' : null,
                      ]
                        .filter(Boolean)
                        .join(' ') || undefined
                    }
                    value={state.requestedCollectionDate}
                    onChange={(event) => {
                      setServerDateError(null)
                      setState({ requestedCollectionDate: event.target.value })
                    }}
                  />
                  {isRequestedDatePast && (
                    <p id="requestedCollectionDateError" className="text-xs text-destructive">
                      La fecha deseada de recolección no puede estar en el pasado.
                    </p>
                  )}
                  {/* El mensaje del servidor manda: no lo tapa la validación del cliente. */}
                  {serverDateError && (
                    <p id="requestedCollectionDateServerError" className="text-xs text-destructive">
                      {serverDateError}
                    </p>
                  )}
                </div>
                <div className="flex flex-col gap-1.5">
                  <Label htmlFor="estimatedReadyDate">
                    Fecha Disponibilidad de Residuos
                  </Label>
                  <Input
                    id="estimatedReadyDate"
                    type="date"
                    value={state.estimatedReadyDate}
                    onChange={(event) => setState({ estimatedReadyDate: event.target.value })}
                  />
                </div>
              </div>

              {/* Spec 011 (FR-029, US6): el vehículo no lleva residuos de nadie
                  más y va directo a la planta. Solo editable en Borrador. */}
              <div className="flex items-center justify-between gap-3 rounded-lg border border-border p-3">
                <div>
                  <Label htmlFor="isExclusiveService" className="font-medium">
                    Servicio exclusivo
                  </Label>
                  <p className="text-xs text-muted-foreground">
                    El vehículo no lleva residuos de ningún otro generador y, tras el cargue, va directo a la planta.
                  </p>
                </div>
                <Checkbox
                  id="isExclusiveService"
                  aria-label="Servicio exclusivo"
                  checked={state.isExclusiveService}
                  onCheckedChange={(checked) => setState({ isExclusiveService: checked === true })}
                />
              </div>

              <div className="flex flex-col gap-2 border-t border-border pt-3">
                <span className="text-xs font-semibold text-muted-foreground">PRIORIDAD</span>
                <div className="grid grid-cols-1 gap-3 sm:grid-cols-4">
                  {PRIORITY_OPTIONS.map((option) => (
                    <label
                      key={option.value}
                      className={`flex cursor-pointer flex-col gap-1 rounded-lg border-2 p-3 ${
                        state.priority === option.value ? 'border-primary bg-primary/5' : 'border-border'
                      }`}
                    >
                      <span className="flex items-center gap-2 text-sm font-semibold">
                        <input
                          type="radio"
                          name="priority"
                          checked={state.priority === option.value}
                          onChange={() => setState({ priority: option.value })}
                          aria-label={option.label}
                        />
                        {option.label}
                      </span>
                      <span className="text-xs text-muted-foreground">{option.sublabel}</span>
                    </label>
                  ))}
                </div>
              </div>

              <div className="flex flex-col gap-1.5 border-t border-border pt-3">
                <Label htmlFor="requestSource">Origen de Solicitud</Label>
                <Select
                  items={REQUEST_SOURCE_OPTIONS}
                  value={state.requestSource}
                  onValueChange={(value) => value && setState({ requestSource: value as string })}
                >
                  <SelectTrigger id="requestSource">
                    <SelectValue />
                  </SelectTrigger>
                  <SelectContent>
                    {REQUEST_SOURCE_OPTIONS.map((option) => (
                      <SelectItem key={option.value} value={option.value}>
                        {option.label}
                      </SelectItem>
                    ))}
                  </SelectContent>
                </Select>
              </div>

              <div className="flex flex-col gap-1.5">
                <Label htmlFor="observations">
                  Observaciones Generales
                </Label>
                <Textarea
                  id="observations"
                  value={state.observations}
                  onChange={(value) => setState({ observations: value })}
                  placeholder="Contexto general de la solicitud…"
                />
              </div>
            </div>
          )}

          {step === 2 && (
            <div className="flex flex-col gap-4">
              {itemsLocked && (
                <div className="rounded-lg border border-amber-300 bg-amber-50 p-2 text-xs text-amber-800 dark:bg-amber-950/40 dark:text-amber-300">
                  Esta solicitud ya fue guardada -- los ítems no se pueden modificar desde este asistente (el backend
                  solo permite editar campos de cabecera tras la creación). Para evaluarlos, use el detalle de la
                  solicitud.
                </div>
              )}

              <div className="flex flex-col gap-2">
                <span className="text-xs font-semibold text-muted-foreground">RESIDUOS DISPONIBLES PARA SOLICITAR</span>
                <p className="text-xs text-muted-foreground">
                  Solo se listan residuos en estado Aprobado. Si no ves uno, todavía le falta la aprobación técnica
                  del Gestor o, si pasa por un Subgestor, la de este.
                </p>
                <Input
                  placeholder="Buscar por nombre o código…"
                  value={wastesSearch}
                  onChange={(event) => setWastesSearch(event.target.value)}
                  aria-label="Buscar residuos disponibles"
                  disabled={itemsLocked}
                />
              </div>

              {isLoadingWastes ? (
                <EcoLinkSpinner label='Cargando residuos disponibles…' />
              ) : (
                <div className="overflow-hidden rounded-xl ring-1 ring-foreground/10">
                  <Table>
                    <TableHeader>
                      <TableRow>
                        <TableHead />
                        <TableHead>Código</TableHead>
                        <TableHead>Nombre</TableHead>
                        <TableHead>Categoría</TableHead>
                        <TableHead>Tratamiento Aprobado</TableHead>
                      </TableRow>
                    </TableHeader>
                    <TableBody>
                      {filteredWastes.length === 0 && (
                        <TableRow>
                          <TableCell colSpan={5} className="text-center text-muted-foreground">
                            No hay residuos Aprobados disponibles.
                          </TableCell>
                        </TableRow>
                      )}
                      {filteredWastes.map((entry) => {
                        const checked = items.some((item) => item.wasteId === entry.waste.id)
                        return (
                          <TableRow key={entry.waste.id}>
                            <TableCell>
                              <Checkbox
                                aria-label={`Seleccionar ${entry.waste.name}`}
                                checked={checked}
                                disabled={itemsLocked}
                                onCheckedChange={(next) => toggleWasteSelected(entry, next === true)}
                              />
                            </TableCell>
                            <TableCell>{entry.waste.code ?? '—'}</TableCell>
                            <TableCell className="font-medium">{entry.waste.name}</TableCell>
                            <TableCell className="text-muted-foreground">{entry.waste.waste_category?.name ?? '—'}</TableCell>
                            <TableCell className="text-muted-foreground">
                              {entry.approvals.map((approval) => approvalLabel(approval)).join(' · ')}
                            </TableCell>
                          </TableRow>
                        )
                      })}
                    </TableBody>
                  </Table>
                </div>
              )}

              <div className="flex flex-col gap-3 border-t border-border pt-3">
                <span className="text-xs font-semibold text-muted-foreground">
                  RESIDUOS SELECCIONADOS · {items.length} seleccionado(s)
                </span>
                {items.length === 0 && <p className="text-sm text-muted-foreground">Sin residuos seleccionados todavía.</p>}
                {items.map((item) => (
                  <div
                    key={item.key}
                    className={`flex flex-col gap-2 rounded-lg border p-3 ${
                      notApplicableIds.has(item.wasteId) ? 'border-destructive' : 'border-border'
                    }`}
                  >
                    <div className="flex items-center justify-between">
                      <span className="flex flex-wrap items-center gap-2 font-medium">
                        {item.wasteName}
                        {notApplicableIds.has(item.wasteId) && (
                          <Badge variant="destructive">No aplica en la sede</Badge>
                        )}
                      </span>
                      {!itemsLocked && (
                        <button
                          type="button"
                          aria-label={`Quitar ${item.wasteName}`}
                          className="text-xs text-destructive hover:underline"
                          onClick={() => removeItem(item.wasteId)}
                        >
                          ✕ Quitar
                        </button>
                      )}
                    </div>
                    <div className="grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-4">
                      <div className="flex flex-col gap-1">
                        <Label htmlFor={`treatment-${item.wasteId}`} required>Tratamiento</Label>
                        {item.approvals.length > 1 ? (
                          <Select
                            items={item.approvals.map((a) => ({ value: String(a.id), label: approvalLabel(a) }))}
                            value={item.wasteTreatmentApprovalId !== null ? String(item.wasteTreatmentApprovalId) : null}
                            onValueChange={(value) =>
                              updateItem(item.wasteId, { wasteTreatmentApprovalId: value !== null ? Number(value) : null })
                            }
                          >
                            <SelectTrigger id={`treatment-${item.wasteId}`} aria-required="true" disabled={itemsLocked}>
                              <SelectValue placeholder="Selecciona un tratamiento" />
                            </SelectTrigger>
                            <SelectContent>
                              {item.approvals.map((approval) => (
                                <SelectItem key={approval.id} value={String(approval.id)}>
                                  {approvalLabel(approval)}
                                </SelectItem>
                              ))}
                            </SelectContent>
                          </Select>
                        ) : (
                          <Input id={`treatment-${item.wasteId}`} aria-required="true" value={approvalLabel(item.approvals[0])} disabled />
                        )}
                      </div>
                      <div className="flex flex-col gap-1">
                        <Label htmlFor={`quantity-${item.wasteId}`} required>Cantidad</Label>
                        <Input
                          id={`quantity-${item.wasteId}`}
                          aria-required="true"
                          type="number"
                          min={0}
                          step="any"
                          aria-invalid={isNonPositiveQuantity(item.estimatedQuantity) || undefined}
                          aria-describedby={
                            isNonPositiveQuantity(item.estimatedQuantity) ? `quantity-error-${item.wasteId}` : undefined
                          }
                          disabled={itemsLocked}
                          value={item.estimatedQuantity}
                          onChange={(event) => updateItem(item.wasteId, { estimatedQuantity: event.target.value })}
                        />
                        {/* Spec 011 (FR-018) */}
                        {isNonPositiveQuantity(item.estimatedQuantity) && (
                          <p id={`quantity-error-${item.wasteId}`} className="text-xs text-destructive">
                            La cantidad debe ser mayor que cero.
                          </p>
                        )}
                      </div>
                      <div className="flex flex-col gap-1">
                        <Label htmlFor={`unit-${item.wasteId}`} required>Unidad</Label>
                        <Select
                          items={measurementUnits.map((u) => ({ value: String(u.id), label: u.code }))}
                          value={item.measurementUnitId !== null ? String(item.measurementUnitId) : null}
                          onValueChange={(value) => updateItem(item.wasteId, { measurementUnitId: value !== null ? Number(value) : null })}
                        >
                          <SelectTrigger id={`unit-${item.wasteId}`} aria-required="true" disabled={itemsLocked}>
                            <SelectValue placeholder="Unidad" />
                          </SelectTrigger>
                          <SelectContent>
                            {measurementUnits.map((unit) => (
                              <SelectItem key={unit.id} value={String(unit.id)}>
                                {unit.code}
                              </SelectItem>
                            ))}
                          </SelectContent>
                        </Select>
                      </div>
                      <div className="flex flex-col gap-1">
                        <Label htmlFor={`packaging-${item.wasteId}`}>Empaque</Label>
                        <Select
                          items={packagingTypes.map((p) => ({ value: p.name, label: p.name }))}
                          value={item.packagingType || null}
                          onValueChange={(value) => updateItem(item.wasteId, { packagingType: (value as string) ?? '' })}
                        >
                          <SelectTrigger id={`packaging-${item.wasteId}`} disabled={itemsLocked}>
                            <SelectValue placeholder="Empaque" />
                          </SelectTrigger>
                          <SelectContent>
                            {packagingTypes.map((packaging) => (
                              <SelectItem key={packaging.id} value={packaging.name}>
                                {packaging.name}
                              </SelectItem>
                            ))}
                          </SelectContent>
                        </Select>
                      </div>
                      <div className="flex flex-col gap-1">
                        <Label htmlFor={`physicalState-${item.wasteId}`}>Estado Físico</Label>
                        <Select
                          items={physicalStates.map((p) => ({ value: String(p.id), label: p.name }))}
                          value={item.physicalStateId !== null ? String(item.physicalStateId) : null}
                          onValueChange={(value) => updateItem(item.wasteId, { physicalStateId: value !== null ? Number(value) : null })}
                        >
                          <SelectTrigger id={`physicalState-${item.wasteId}`} disabled={itemsLocked}>
                            <SelectValue placeholder="Estado físico" />
                          </SelectTrigger>
                          <SelectContent>
                            {physicalStates.map((physicalState) => (
                              <SelectItem key={physicalState.id} value={String(physicalState.id)}>
                                {physicalState.name}
                              </SelectItem>
                            ))}
                          </SelectContent>
                        </Select>
                      </div>
                      <div className="flex items-center gap-2 pt-5">
                        <Checkbox
                          id={`forklift-${item.wasteId}`}
                          disabled={itemsLocked}
                          checked={item.requiresForklift}
                          onCheckedChange={(checked) => updateItem(item.wasteId, { requiresForklift: checked === true })}
                        />
                        <Label htmlFor={`forklift-${item.wasteId}`} className="font-normal">
                          Montacarga
                        </Label>
                      </div>
                      <div className="flex items-center gap-2 pt-5">
                        <Checkbox
                          id={`isolation-${item.wasteId}`}
                          disabled={itemsLocked}
                          checked={item.requiresIsolation}
                          onCheckedChange={(checked) => updateItem(item.wasteId, { requiresIsolation: checked === true })}
                        />
                        <Label htmlFor={`isolation-${item.wasteId}`} className="font-normal">
                          Aislamiento
                        </Label>
                      </div>
                    </div>
                  </div>
                ))}
              </div>

              <div className="grid grid-cols-1 gap-2 border-t border-border pt-3 text-sm sm:grid-cols-3">
                <p>
                  <span className="text-muted-foreground">Total Residuos: </span>
                  <span className="font-medium">{items.length}</span>
                </p>
                <p>
                  <span className="text-muted-foreground">Cantidad Estimada: </span>
                  <span className="font-medium">{totalEstimatedQuantity > 0 ? totalEstimatedQuantity : '—'}</span>
                </p>
                <p>
                  <span className="text-muted-foreground">Volumen Estimado: </span>
                  <span className="font-medium">{calculatedVolume != null ? `${calculatedVolume} m³` : 'Se calcula en el Paso 3'}</span>
                </p>
              </div>
            </div>
          )}

          {step === 3 && (
            <div className="flex flex-col gap-4">
              <div className="flex flex-col gap-1.5 border-b border-border pb-4">
                <Label htmlFor="siteAccessType">Tipo de Acceso al Sitio</Label>
                <Select
                  items={SITE_ACCESS_OPTIONS}
                  value={state.siteAccessType || null}
                  onValueChange={(value) => setState({ siteAccessType: (value as string) ?? '' })}
                >
                  <SelectTrigger id="siteAccessType">
                    <SelectValue placeholder="Selecciona el tipo de acceso" />
                  </SelectTrigger>
                  <SelectContent>
                    {SITE_ACCESS_OPTIONS.map((option) => (
                      <SelectItem key={option.value} value={option.value}>
                        {option.label}
                      </SelectItem>
                    ))}
                  </SelectContent>
                </Select>
              </div>

              <div className="grid grid-cols-1 gap-4 border-b border-border pb-4 sm:grid-cols-2">
                <div className="flex items-center justify-between rounded-lg border border-border p-3">
                  <div>
                    <Label htmlFor="requiresLiftPlatform" className="font-medium">
                      Requiere Plataforma Hidráulica
                    </Label>
                    <p className="text-xs text-muted-foreground">Para carga/descarga de contenedores pesados</p>
                  </div>
                  <Checkbox
                    id="requiresLiftPlatform"
                    checked={state.requiresLiftPlatform}
                    onCheckedChange={(checked) => setState({ requiresLiftPlatform: checked === true })}
                  />
                </div>
                <div className="flex items-center justify-between rounded-lg border border-border p-3">
                  <div>
                    <Label htmlFor="requiresContainerReturn" className="font-medium">
                      Requiere Retorno de Recipientes
                    </Label>
                    <p className="text-xs text-muted-foreground">Devolución de canecas o tambores vacíos</p>
                  </div>
                  <Checkbox
                    id="requiresContainerReturn"
                    checked={state.requiresContainerReturn}
                    onCheckedChange={(checked) => setState({ requiresContainerReturn: checked === true })}
                  />
                </div>
              </div>

              <div className="flex flex-col gap-2 border-b border-border pb-4">
                <span className="text-xs font-semibold text-muted-foreground">DIMENSIONES APROXIMADAS DE CARGA</span>
                <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
                  <div className="flex flex-col gap-1.5">
                    <Label htmlFor="estimatedHeight">Alto (cm)</Label>
                    <Input
                      id="estimatedHeight"
                      type="number"
                      min={0}
                      value={state.estimatedHeight}
                      onChange={(event) => setState({ estimatedHeight: event.target.value })}
                    />
                  </div>
                  <div className="flex flex-col gap-1.5">
                    <Label htmlFor="estimatedWidth">Ancho (cm)</Label>
                    <Input
                      id="estimatedWidth"
                      type="number"
                      min={0}
                      value={state.estimatedWidth}
                      onChange={(event) => setState({ estimatedWidth: event.target.value })}
                    />
                  </div>
                  <div className="flex flex-col gap-1.5">
                    <Label htmlFor="estimatedLength">Largo (cm)</Label>
                    <Input
                      id="estimatedLength"
                      type="number"
                      min={0}
                      value={state.estimatedLength}
                      onChange={(event) => setState({ estimatedLength: event.target.value })}
                    />
                  </div>
                </div>
                <p className="text-xs text-muted-foreground">
                  Volumen calculado automáticamente: <span className="font-medium">{calculatedVolume != null ? `${calculatedVolume} m³` : '—'}</span>
                </p>
              </div>

              <div className="flex flex-col gap-1.5 border-b border-border pb-4">
                <Label htmlFor="loadingLocation">Ubicación de Carga</Label>
                <Textarea
                  id="loadingLocation"
                  rows={2}
                  value={state.loadingLocation}
                  onChange={(value) => setState({ loadingLocation: value })}
                  placeholder="Patio, bodega, puerta de acceso…"
                />
              </div>
              <div className="flex flex-col gap-1.5">
                <Label htmlFor="entryInstructions">Instrucciones de Ingreso</Label>
                <Textarea
                  id="entryInstructions"
                  value={state.entryInstructions}
                  onChange={(value) => setState({ entryInstructions: value })}
                  placeholder="Portería, contacto en sitio, identificación requerida…"
                />
              </div>
            </div>
          )}

          {step === 4 && (
            <div className="flex flex-col gap-4">
              <div className="flex flex-col gap-3 border-b border-border pb-4">
                <span className="text-xs font-semibold text-muted-foreground">CONTROLES Y CERTIFICACIONES</span>
                <div className="flex items-center justify-between rounded-lg border border-border p-3">
                  <div>
                    <Label htmlFor="requiresAudit" className="font-medium">
                      Requiere Auditoría
                    </Label>
                    <p className="text-xs text-muted-foreground">Verificación presencial por inspector certificado</p>
                  </div>
                  <Checkbox
                    id="requiresAudit"
                    checked={state.requiresAudit}
                    onCheckedChange={(checked) => setState({ requiresAudit: checked === true })}
                  />
                </div>
                <div className="flex items-center justify-between rounded-lg border border-border p-3">
                  <div>
                    <Label htmlFor="requiresPhotoRecord" className="font-medium">
                      Requiere Evidencia Fotográfica
                    </Label>
                    <p className="text-xs text-muted-foreground">Registro fotográfico antes, durante y después del servicio</p>
                  </div>
                  <Checkbox
                    id="requiresPhotoRecord"
                    checked={state.requiresPhotoRecord}
                    onCheckedChange={(checked) => setState({ requiresPhotoRecord: checked === true })}
                  />
                </div>
                <div className="flex items-center justify-between rounded-lg border border-border p-3">
                  <div>
                    <Label htmlFor="requiresServiceReport" className="font-medium">
                      Requiere Acta de Servicio
                    </Label>
                    <p className="text-xs text-muted-foreground">Documento firmado por el representante del generador</p>
                  </div>
                  <Checkbox
                    id="requiresServiceReport"
                    checked={state.requiresServiceReport}
                    onCheckedChange={(checked) => setState({ requiresServiceReport: checked === true })}
                  />
                </div>
                <div className="flex items-center justify-between rounded-lg border border-border p-3">
                  <div>
                    <Label htmlFor="requiresPriorityCertificate" className="font-medium">
                      Requiere Certificado Prioritario
                    </Label>
                    <p className="text-xs text-muted-foreground">Emisión de certificado en 24h (aplica costo adicional)</p>
                  </div>
                  <Checkbox
                    id="requiresPriorityCertificate"
                    checked={state.requiresPriorityCertificate}
                    onCheckedChange={(checked) => setState({ requiresPriorityCertificate: checked === true })}
                  />
                </div>
              </div>

              <div className="flex flex-col gap-1.5">
                <Label htmlFor="operationalNotes">
                  Observaciones Operativas
                </Label>
                <Textarea
                  id="operationalNotes"
                  value={state.operationalNotes}
                  onChange={(value) => setState({ operationalNotes: value })}
                  placeholder="Condiciones operativas especiales, restricciones normativas o alertas internas…"
                />
              </div>
            </div>
          )}

          {step === 5 && (
            <div className="flex flex-col gap-4">
              <div className="rounded-lg border border-dashed border-border p-4 text-center text-sm text-muted-foreground">
                📎 Carga de evidencias -- próximamente
              </div>
              <p className="text-xs text-muted-foreground">
                GAP DE CONTRATO: el repositorio de archivos genérico (`files`) todavía no registra
                `SERVICE_REQUEST` como `entity_type` habilitado (`File::ENTITY_MODELS` solo incluye `WASTE` hoy) --
                no es posible adjuntar fotografías ni documentos de soporte a una solicitud de servicio hasta que el
                backend lo agregue. Reportado como gap explícito, no se implementa el cargue aquí para no simular
                una capacidad inexistente.
              </p>
            </div>
          )}

          {step === 6 && (
            <div className="flex flex-col gap-4">
              <div className="grid grid-cols-1 gap-2 border-b border-border pb-4 text-sm sm:grid-cols-2">
                <p>
                  <span className="text-muted-foreground">Sede: </span>
                  <span className="font-medium">{branches.find((b) => b.id === state.branchId)?.name ?? '—'}</span>
                </p>
                <p>
                  <span className="text-muted-foreground">Fecha Deseada: </span>
                  <span className="font-medium">{state.requestedCollectionDate || '—'}</span>
                </p>
                <p>
                  <span className="text-muted-foreground">Prioridad: </span>
                  <span className="font-medium">{PRIORITY_OPTIONS.find((p) => p.value === state.priority)?.label ?? '—'}</span>
                </p>
                <p>
                  <span className="text-muted-foreground">Servicio: </span>
                  <span className="font-medium">{state.isExclusiveService ? 'Exclusivo' : 'Compartido'}</span>
                </p>
                <p>
                  <span className="text-muted-foreground">Origen: </span>
                  <span className="font-medium">{REQUEST_SOURCE_OPTIONS.find((o) => o.value === state.requestSource)?.label ?? '—'}</span>
                </p>
                <p>
                  <span className="text-muted-foreground">Total Residuos: </span>
                  <span className="font-medium">{items.length}</span>
                </p>
                <p>
                  <span className="text-muted-foreground">Volumen Est.: </span>
                  <span className="font-medium">{calculatedVolume != null ? `${calculatedVolume} m³` : '—'}</span>
                </p>
              </div>

              <div className="flex flex-col gap-2 border-b border-border pb-4">
                <span className="text-xs font-semibold text-muted-foreground">RESIDUOS INCLUIDOS</span>
                <div className="overflow-hidden rounded-xl ring-1 ring-foreground/10">
                  <Table>
                    <TableHeader>
                      <TableRow>
                        <TableHead>Residuo</TableHead>
                        <TableHead>Tratamiento</TableHead>
                        <TableHead>Cantidad</TableHead>
                        <TableHead>Empaque</TableHead>
                      </TableRow>
                    </TableHeader>
                    <TableBody>
                      {items.map((item) => (
                        <TableRow key={item.key}>
                          <TableCell>{item.wasteName}</TableCell>
                          <TableCell className="text-muted-foreground">
                            {item.approvals.find((a) => a.id === item.wasteTreatmentApprovalId)?.treatment_name ?? '—'}
                          </TableCell>
                          <TableCell className="text-muted-foreground">
                            {item.estimatedQuantity || '—'}{' '}
                            {measurementUnits.find((u) => u.id === item.measurementUnitId)?.code ?? ''}
                          </TableCell>
                          <TableCell className="text-muted-foreground">{item.packagingType || '—'}</TableCell>
                        </TableRow>
                      ))}
                    </TableBody>
                  </Table>
                </div>
              </div>

              <div className="flex flex-col gap-2 border-b border-border pb-4">
                <span className="text-xs font-semibold text-muted-foreground">REQUERIMIENTOS</span>
                <div className="flex flex-wrap gap-2">
                  {state.isExclusiveService && <Badge variant="secondary">Servicio exclusivo</Badge>}
                  {state.requiresPhotoRecord && <Badge variant="outline">📷 Evidencia Fotográfica</Badge>}
                  {state.requiresServiceReport && <Badge variant="outline">📋 Acta de Servicio</Badge>}
                  {state.requiresLiftPlatform && <Badge variant="outline">🚛 Plataforma Hidráulica</Badge>}
                  {state.requiresAudit && <Badge variant="outline">🔍 Auditoría</Badge>}
                  {state.requiresContainerReturn && <Badge variant="outline">♻️ Retorno de Recipientes</Badge>}
                  {state.requiresPriorityCertificate && <Badge variant="outline">⚡ Certificado Prioritario</Badge>}
                </div>
              </div>

              <div className="flex flex-col gap-2">
                <span className="text-xs font-semibold text-muted-foreground">VALIDACIÓN FINAL</span>
                <ChecklistList items={finalChecklist} />
              </div>

              {submitError && (
                <p className="text-sm text-destructive" role="alert">
                  {submitError}
                </p>
              )}
            </div>
          )}

          {branchCheck.status === 'loading' && (
            <p className="text-sm text-muted-foreground" role="status">
              Cargando residuos de la sede «{branches.find((b) => b.id === state.branchId)?.name ?? 'seleccionada'}» para
              verificar los ítems agregados…
            </p>
          )}
          {branchCheck.status === 'error' && (
            <div
              className="flex items-center justify-between gap-2 rounded-lg border border-destructive/50 bg-destructive/5 p-3 text-sm"
              role="alert"
            >
              <span className="text-destructive">
                No se pudo verificar qué residuos aplican en la sede: {eligible.error}
              </span>
              <Button type="button" variant="outline" size="sm" onClick={() => setEligibleRetry((current) => current + 1)}>
                Reintentar
              </Button>
            </div>
          )}
          {itemsNotApplicable.length > 0 && (
            <div
              className="flex flex-col gap-2 rounded-lg border border-destructive/50 bg-destructive/5 p-3 text-sm"
              role="alert"
            >
              <p className="text-destructive">
                {itemsNotApplicable.length} residuo(s) agregado(s) no aplica(n) en la sede «
                {branches.find((b) => b.id === state.branchId)?.name ?? 'seleccionada'}». Quítelos o cambie la sede
                para poder guardar y enviar la solicitud.
              </p>
              <ul className="flex flex-col gap-1">
                {itemsNotApplicable.map((item) => (
                  <li key={item.key} className="flex items-center justify-between gap-2">
                    <span>{item.wasteName}</span>
                    <button
                      type="button"
                      aria-label={`Quitar ${item.wasteName} de la solicitud`}
                      className="text-xs text-destructive hover:underline"
                      onClick={() => removeItem(item.wasteId)}
                    >
                      ✕ Quitar
                    </button>
                  </li>
                ))}
              </ul>
            </div>
          )}

          {saveError && (
            <p className="text-sm text-destructive" role="alert">
              {saveError}
            </p>
          )}
          {validationErrors.length > 0 && (
            <div className="flex flex-col gap-1.5 rounded-lg border border-destructive/50 bg-destructive/5 p-3 text-sm" role="alert">
              <p className="font-medium text-destructive">No se pudo guardar o enviar la Solicitud de Cargue:</p>
              <ul className="ml-4 list-disc text-destructive">
                {validationErrors.map((message) => (
                  <li key={message}>{message}</li>
                ))}
              </ul>
            </div>
          )}
          {saveMessage && (
            <p className="text-sm text-muted-foreground" role="status">
              {saveMessage}
            </p>
          )}

          <div className="flex items-center justify-between border-t border-border pt-3">
            <div className="flex items-center gap-2">
              <Button type="button" variant="outline" disabled={step === 1} onClick={handlePrevious}>
                ← Anterior
              </Button>
              <Button type="button" variant="ghost" onClick={() => router.push('/admin/service-requests')}>
                Cancelar
              </Button>
            </div>
            <div className="flex items-center gap-2">
              <Button type="button" variant="outline" disabled={isSaving} onClick={handleSaveDraft}>
                Guardar Borrador
              </Button>
              {step < TOTAL_STEPS ? (
                <Button type="button" onClick={handleNext}>
                  Siguiente →
                </Button>
              ) : (
                <Button type="button" disabled={!isReadyToSubmit || isSubmitting} onClick={handleSubmitRequest}>
                  {isSubmitting ? 'Enviando…' : '✓ Enviar Solicitud'}
                </Button>
              )}
            </div>
          </div>
        </CardContent>
      </Card>

      <Card>
        <CardContent className="flex flex-col gap-4">
          <div className="flex items-center justify-between border-b border-border pb-3">
            <h3 className="text-sm font-semibold">Resumen de la Solicitud de Cargue</h3>
            <Badge variant="secondary">Borrador</Badge>
          </div>

          <div className="flex flex-col gap-1.5">
            <span className="text-xs font-semibold text-muted-foreground">PROGRESO</span>
            <p className="text-sm">
              Paso {step} de {TOTAL_STEPS} — {STEP_TITLES[step]}
            </p>
            <Progress value={(step / TOTAL_STEPS) * 100} />
            <span className="text-xs text-muted-foreground">{Math.round((step / TOTAL_STEPS) * 100)}% completado</span>
          </div>

          <div className="flex flex-col gap-1.5 border-t border-border pt-3">
            <span className="text-xs font-semibold text-muted-foreground">VALIDACIÓN DEL PASO ACTUAL</span>
            <ChecklistList items={stepChecklist} />
          </div>

          <div className="flex flex-col gap-1.5 border-t border-border pt-3 text-xs">
            <span className="text-xs font-semibold text-muted-foreground">INFORMACIÓN DE LA SOLICITUD</span>
            <div className="flex justify-between">
              <span className="text-muted-foreground">Sede</span>
              <span className="font-medium">{branches.find((b) => b.id === state.branchId)?.name ?? '—'}</span>
            </div>
            <div className="flex justify-between">
              <span className="text-muted-foreground">Residuos</span>
              <span className="font-medium">{items.length}</span>
            </div>
            <div className="flex justify-between">
              <span className="text-muted-foreground">Servicio exclusivo</span>
              <span className="font-medium">{state.isExclusiveService ? 'Sí' : 'No'}</span>
            </div>
            <div className="flex justify-between">
              <span className="text-muted-foreground">Cantidad</span>
              <span className="font-medium">{totalEstimatedQuantity > 0 ? totalEstimatedQuantity : 'Por ingresar'}</span>
            </div>
          </div>
        </CardContent>
      </Card>
    </div>
  )
}
