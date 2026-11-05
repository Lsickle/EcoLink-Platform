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
import {
  ApiValidationError,
  applyPreapprovedSource,
  clearPreapprovedSource,
  createWaste,
  fetchBranches,
  fetchGenerationFrequencies,
  fetchHazardCharacteristics,
  fetchMeasurementUnits,
  fetchNextWasteCode,
  fetchPhysicalStates,
  fetchUnCodes,
  fetchWaste,
  fetchWasteCategories,
  fetchWasteFiles,
  fetchWastePreapprovedMatches,
  fetchWasteStreams,
  submitWaste,
  syncWasteHazardCharacteristics,
  syncWasteUnCodes,
  syncWasteWasteStreams,
  updateWaste,
  uploadFile,
  usePreapprovedTreatmentMatch,
  deleteFile,
  type AdminBranch,
  type AdminFile,
  type AdminGenerationFrequency,
  type AdminHazardCharacteristic,
  type AdminMeasurementUnit,
  type AdminPhysicalState,
  type AdminUnCode,
  type AdminWasteCategory,
  type AdminWasteDetail,
  type AdminWasteStream,
  type AdminWasteWithPreapprovedSource,
  type PreapprovedCatalogItem,
  type PreapprovedSource,
  type PreapprovedTreatmentMatch,
  type WasteStatus,
} from 'app/features/admin/api'
import { HAZARD_RISK_LEVEL_CLASSES, HAZARD_RISK_LEVEL_LABELS, hazardRiskLevel } from 'app/features/admin/hazardRiskLevel'
import { useAuth, useRequireAuth } from 'app/provider/auth'
import { MultiChipPicker } from './MultiChipPicker'
import { HazardRiskLevelInfo } from '../HazardRiskLevelInfo'
import { OrganizationQuickSelect } from '../OrganizationQuickSelect'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'
import { PREAPPROVED_CHOSEN_MESSAGE, PREAPPROVED_INHERITED_MESSAGE } from './preapprovedMessages'
import { PreapprovedPicker } from './PreapprovedPicker'

const TOTAL_STEPS = 3
const MAX_PHOTOS = 5
// Spec 004 (research D7): el backend exige `name` para crear el Borrador, y la
// tarjeta "Residuo Preaprobado" necesita un Borrador antes de abrir el
// catálogo. Solo viaja al servidor; al aplicar el preaprobado se reemplaza.
const PROVISIONAL_PREAPPROVED_NAME = 'Residuo desde preaprobado'

type SdsFileRef = { id: number; original_filename: string }

function errorMessage(error: unknown, key: string): string {
  if (error instanceof ApiValidationError) {
    return error.firstError(key) ?? error.message
  }
  return error instanceof Error ? error.message : 'Error inesperado.'
}

function Textarea({
  id,
  value,
  onChange,
  placeholder,
  rows = 3,
}: {
  id: string
  value: string
  onChange: (value: string) => void
  placeholder?: string
  rows?: number
}) {
  return (
    <textarea
      id={id}
      value={value}
      rows={rows}
      placeholder={placeholder}
      onChange={(event) => onChange(event.target.value)}
      className="w-full min-w-0 rounded-lg border border-input bg-transparent px-2.5 py-1.5 text-sm outline-none placeholder:text-muted-foreground focus-visible:border-ring focus-visible:ring-3 focus-visible:ring-ring/50"
    />
  )
}

type WizardState = {
  organizationId: number | null
  organizationLabel: string | null
  code: string
  name: string
  description: string
  wasteCategoryId: number | null
  physicalStateId: number | null
  streamYIds: number[]
  streamAIds: number[]
  unCodeIds: number[]
  hazardCharacteristicIds: number[]
  branchId: number | null
  quantity: string
  measurementUnitId: number | null
  generationFrequencyId: number | null
  internalReference: string
  operationalNotes: string
}

const initialState: WizardState = {
  organizationId: null,
  organizationLabel: null,
  code: '',
  name: '',
  description: '',
  wasteCategoryId: null,
  physicalStateId: null,
  streamYIds: [],
  streamAIds: [],
  unCodeIds: [],
  hazardCharacteristicIds: [],
  branchId: null,
  quantity: '',
  measurementUnitId: null,
  generationFrequencyId: null,
  internalReference: '',
  operationalNotes: '',
}

// Tarjetas de "TIPO DE DECLARACIÓN": la elegida con borde de acento.
function declarationCardClass(isSelected: boolean): string {
  return isSelected
    ? 'flex cursor-pointer flex-col gap-1 rounded-lg border-2 border-primary bg-primary/5 p-3'
    : 'flex cursor-pointer flex-col gap-1 rounded-lg border border-border p-3 hover:border-primary/50'
}

// Spec 004, FR-008 / US2 escenario 4.
function classificationLockedMessage(source: PreapprovedSource | null): string {
  const wasteName = source?.preapproved_waste?.name
  const gestor = source?.organization?.legal_name
  if (wasteName && gestor) {
    return `La clasificación viene del residuo preaprobado «${wasteName}» de «${gestor}» y no se puede modificar.`
  }
  return 'La clasificación viene de un residuo preaprobado y no se puede modificar.'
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

// Núcleo del Módulo Residuos -- WIZARD de 3 pasos (Figma fileKey
// pX6vqXxnJ66YSIYpE7v9pV, nodeId 777:9186 -- referencia original de 5 pasos,
// reestructurado a 3 por pedido explícito de UX del usuario, 2026-09-28: el
// viejo Paso 2 "Caracterización" se fusionó al Paso 1 y el viejo Paso 5
// "Confirmación y Envío" desapareció como paso de navegación, ver detalle
// abajo). Ajustes deliberados vs. el mock (documentados en el encargo de
// este lote, NO reabrir):
//   1. El select simple "Peligrosidad" del Paso 1 se elimina -- reemplazado
//      por el multi-select real de Características de Peligrosidad, ahora
//      en el mismo Paso 1 fusionado (`waste_hazard_characteristics`), con
//      `waste_danger` derivado de solo lectura.
//   2. El select "Tipo de Residuo: RESPEL" del Paso 1 se reemplaza por el
//      selector real de Categoría de Residuo (`waste_category_id`). El
//      banner "RESPEL detectado" pasa a ser dinámico según si ya hay
//      alguna corriente Y/A o código UN asignado.
//   3. Organización + Sede Generadora se ubican juntas al inicio del Paso 1
//      (Organización solo para platform staff, Sede siempre visible) --
//      Organización NUNCA sale del Paso 1: el wizard exige elegirla antes
//      de poder avanzar (gate en `persistCore()`), así que moverla a otro
//      paso la dejaría pidiéndose a sí misma en un paso al que no se podría
//      llegar sin ella.
//   4. El viejo Paso 5 (solo un resumen de lo ya ingresado) desaparece como
//      paso de navegación: su grid de resumen (Categoría/Sede/Frecuencia)
//      se integró al panel lateral "Resumen de Declaración" (ya visible en
//      todos los pasos), y su checklist "VALIDACIÓN FINAL" + el texto legal
//      exacto (Decreto 1076 de 2015) migraron al final del nuevo Paso 3
//      (Evidencias y Documentos), justo antes de la botonera.
//
// Funciona tanto para crear un residuo nuevo (sin `wasteId`) como para
// retomar un Borrador existente (`wasteId` -- navegación
// `/admin/wastes/{id}/edit`, solo mientras `status` sea BR). El residuo se
// crea (`createWaste`) en el primer "Guardar"/"Siguiente" del Paso 1 --
// pasos posteriores usan `updateWaste(wasteId, ...)`.
export function WasteWizard({ wasteId: initialWasteId }: { wasteId?: number | string } = {}) {
  const router = useRouter()
  const { user } = useAuth()
  const { isAuthorized } = useRequireAuth(initialWasteId ? 'wastes.update' : 'wastes.create')
  const isPlatformStaff = Boolean(user?.is_platform_staff)

  // Se deriva de `initialWasteId` (el residuo con el que se ABRIÓ la
  // pantalla), NO de `wasteId`: ese último también se llena al auto-guardar
  // el borrador durante una creación, y ahí la organización sí debe poder
  // elegirse hasta terminar el wizard.
  const isEditing = Boolean(initialWasteId)
  const [wasteId, setWasteId] = useState<number | string | null>(initialWasteId ?? null)
  const [step, setStep] = useState(1)
  const [state, setStateRaw] = useState<WizardState>(initialState)
  const [wasteDanger, setWasteDanger] = useState<string | null>(null)
  const [isLoadingDraft, setIsLoadingDraft] = useState(Boolean(initialWasteId))
  // El usuario escribió su propio código: deja de proponerse uno (RN-047).
  const [codeWasEdited, setCodeWasEdited] = useState(false)
  const [loadError, setLoadError] = useState<string | null>(null)

  const [isSaving, setIsSaving] = useState(false)
  const [saveError, setSaveError] = useState<string | null>(null)
  const [saveMessage, setSaveMessage] = useState<string | null>(null)

  const [wasteCategories, setWasteCategories] = useState<AdminWasteCategory[]>([])
  const [physicalStates, setPhysicalStates] = useState<AdminPhysicalState[]>([])
  const [wasteStreamsY, setWasteStreamsY] = useState<AdminWasteStream[]>([])
  const [wasteStreamsA, setWasteStreamsA] = useState<AdminWasteStream[]>([])
  const [unCodes, setUnCodes] = useState<AdminUnCode[]>([])
  const [hazardCharacteristics, setHazardCharacteristics] = useState<AdminHazardCharacteristic[]>([])
  const [branches, setBranches] = useState<AdminBranch[]>([])
  const [measurementUnits, setMeasurementUnits] = useState<AdminMeasurementUnit[]>([])
  const [generationFrequencies, setGenerationFrequencies] = useState<AdminGenerationFrequency[]>([])

  const [photos, setPhotos] = useState<AdminFile[]>([])
  const [sdsFile, setSdsFile] = useState<SdsFileRef | null>(null)
  // Spec 004, FR-010b: la ficha vino copiada del preaprobado al aplicarlo.
  const [isSdsInherited, setIsSdsInherited] = useState(false)
  // Estado del residuo en el servidor (BR al crear). Decide si se ofrece
  // quitar la SDS de un residuo peligroso (FR-016d).
  const [wasteStatus, setWasteStatus] = useState<WasteStatus>('BR')
  const [additionalDocuments, setAdditionalDocuments] = useState<AdminFile[]>([])
  const [filesError, setFilesError] = useState<string | null>(null)

  const [isSubmitting, setIsSubmitting] = useState(false)
  const [submitError, setSubmitError] = useState<string | null>(null)
  // Resultado de declarar con un preaprobado de origen (spec 004, FR-011/
  // FR-013): en vez de navegar de inmediato, se muestra qué pasó (heredó la
  // aprobación técnica o se declaró sin heredar) con un botón al detalle. Con
  // un valor, el residuo ya no es Borrador y no se puede volver a declarar.
  const [declarationResult, setDeclarationResult] = useState<{ kind: 'inherited' | 'warning'; message: string } | null>(null)

  // "Tratamiento Preaprobado Detectado" (Paso 2) -- se revisa UNA SOLA VEZ
  // por sesión de wizard, al agregar la PRIMERA corriente/código. `useRef`
  // (no `useState`) A PROPÓSITO: si fuera estado y estuviera en las
  // dependencias del efecto de abajo, marcarlo synchrónicamente DENTRO del
  // mismo efecto dispara su propia limpieza (cleanup, `cancelled = true`)
  // antes de que el `persist()`/`persistClassification()` en vuelo
  // terminen -- un ref evita ese falso "cancelado" sin causar un re-render
  // extra. `fetchWastePreapprovedMatches()` consulta la clasificación YA
  // GUARDADA en el servidor, por eso el efecto de abajo primero
  // persiste/sincroniza (mismo trabajo que "Guardar Borrador") antes de
  // consultar.
  const [preapprovedMatches, setPreapprovedMatches] = useState<PreapprovedTreatmentMatch[]>([])
  const preapprovedCheckedRef = useRef(false)
  const [isUsingPreapprovedMatch, setIsUsingPreapprovedMatch] = useState(false)
  const [usePreapprovedMessage, setUsePreapprovedMessage] = useState<string | null>(null)
  const [usePreapprovedError, setUsePreapprovedError] = useState<string | null>(null)

  // Spec 004, US2 (FR-006–FR-009, FR-015): tarjeta "Residuo Preaprobado".
  // `declarationMode` es la tarjeta marcada; `preapprovedSource` es el origen
  // que el servidor tiene registrado (TEMPLATE = clasificación fija).
  const [declarationMode, setDeclarationMode] = useState<'NEW' | 'PREAPPROVED'>('NEW')
  const [preapprovedSource, setPreapprovedSource] = useState<PreapprovedSource | null>(null)
  const [isPickerOpen, setIsPickerOpen] = useState(false)
  const [isPreparingPicker, setIsPreparingPicker] = useState(false)
  const [isApplyingSource, setIsApplyingSource] = useState(false)
  const [sourceError, setSourceError] = useState<string | null>(null)
  const isTemplate = preapprovedSource?.mode === 'TEMPLATE'

  const hasClassification = state.streamYIds.length > 0 || state.streamAIds.length > 0 || state.unCodeIds.length > 0

  function setState(patch: Partial<WizardState>) {
    setStateRaw((current) => ({ ...current, ...patch }))
  }

  // Catálogos del wizard -- todos de solo lectura (ya sembrados).
  useEffect(() => {
    if (!isAuthorized) return
    Promise.all([
      fetchWasteCategories({ perPage: 100, status: 'active' }).then((result) => setWasteCategories(result.data)),
      fetchPhysicalStates({ perPage: 100, status: 'active' }).then((result) => setPhysicalStates(result.data)),
      fetchWasteStreams({ perPage: 200, status: 'active', tipo: 'Y' }).then((result) => setWasteStreamsY(result.data)),
      fetchWasteStreams({ perPage: 200, status: 'active', tipo: 'A' }).then((result) => setWasteStreamsA(result.data)),
      fetchUnCodes({ perPage: 200, status: 'active' }).then((result) => setUnCodes(result.data)),
      fetchHazardCharacteristics({ perPage: 100, status: 'active' }).then((result) => setHazardCharacteristics(result.data)),
      fetchMeasurementUnits({ perPage: 100, status: 'active' }).then((result) => setMeasurementUnits(result.data)),
      fetchGenerationFrequencies({ perPage: 100, status: 'active' }).then((result) => setGenerationFrequencies(result.data)),
    ]).catch(() => {})
  }, [isAuthorized])

  // Sedes de la organización -- para tenant users, `fetchBranches()` ya
  // acota por su propia organización server-side (acceso dual); para
  // platform staff, se filtra por la organización elegida en el Paso 1.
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

  // Retomar un Borrador existente.
  useEffect(() => {
    if (!isAuthorized || !initialWasteId) return
    let cancelled = false
    Promise.all([fetchWaste(initialWasteId), fetchWasteFiles(initialWasteId)])
      .then(([wasteResult, filesResult]) => {
        if (cancelled) return
        const waste: AdminWasteDetail = wasteResult.waste
        setStateRaw({
          organizationId: waste.organization_id,
          organizationLabel: waste.organization.legal_name,
          code: waste.code ?? '',
          name: waste.name,
          description: waste.description ?? '',
          wasteCategoryId: waste.waste_category_id,
          physicalStateId: waste.physical_state_id,
          streamYIds: waste.waste_stream_assignments.filter((a) => a.waste_stream.tipo === 'Y').map((a) => a.waste_stream_id),
          streamAIds: waste.waste_stream_assignments.filter((a) => a.waste_stream.tipo === 'A').map((a) => a.waste_stream_id),
          unCodeIds: waste.waste_un_codes.map((a) => a.un_code_id),
          hazardCharacteristicIds: waste.waste_hazard_characteristics.map((a) => a.hazard_characteristic_id),
          branchId: waste.branch_id,
          quantity: waste.quantity != null ? String(waste.quantity) : '',
          measurementUnitId: waste.measurement_unit_id,
          generationFrequencyId: waste.generation_frequency_id,
          internalReference: waste.internal_reference ?? '',
          operationalNotes: waste.operational_notes ?? '',
        })
        setWasteDanger(waste.waste_danger_characteristic?.name ?? waste.waste_danger)
        setWasteStatus(waste.status)
        // Reabrir un Borrador con origen restaura la tarjeta (spec 004, T027).
        if (waste.preapproved_source_mode) {
          setPreapprovedSource(
            waste.preapproved_source ?? {
              mode: waste.preapproved_source_mode,
              treatment_approval_id: waste.preapproved_source_approval_id ?? 0,
              preapproved_waste: null,
              organization: null,
            }
          )
          if (waste.preapproved_source_mode === 'TEMPLATE') setDeclarationMode('PREAPPROVED')
        }
        setPhotos(filesResult.files.WASTE_PHOTO ?? [])
        setSdsFile((filesResult.files.SDS ?? [])[0] ?? null)
        setAdditionalDocuments(filesResult.files.ADDITIONAL_DOCUMENT ?? [])
        setLoadError(null)
      })
      .catch((error) => {
        if (cancelled) return
        setLoadError(error instanceof Error ? error.message : 'Error inesperado.')
      })
      .finally(() => {
        if (!cancelled) setIsLoadingDraft(false)
      })
    return () => {
      cancelled = true
    }
  }, [isAuthorized, initialWasteId])

  // Preselección de Categoría de Residuo/Estado Físico (pedido de UX,
  // agiliza la captura -- sin RN de negocio asociada). Códigos verificados
  // contra los seeders reales del backend (`WasteCategorySeeder.php`/
  // `PhysicalStateSeeder.php`): 'APROVECHABLE' y 'SOLIDO' (sin tilde).
  // Condicionado a `!isLoadingDraft` y a que el campo siga `null` para no
  // pisar un valor ya guardado al reanudar un borrador en paralelo. Ambos
  // campos siguen siendo editables por el usuario a cualquier otro valor
  // del catálogo.
  useEffect(() => {
    // Con un preaprobado de origen, un catálogo heredado inactivo queda vacío
    // para que lo complete el usuario (spec 004, Edge Cases): no se rellena.
    if (!isAuthorized || isLoadingDraft || isTemplate || state.wasteCategoryId != null) return
    const aprovechable = wasteCategories.find((c) => c.code === 'APROVECHABLE')
    if (aprovechable) setState({ wasteCategoryId: aprovechable.id })
  }, [isAuthorized, isLoadingDraft, isTemplate, wasteCategories, state.wasteCategoryId])

  useEffect(() => {
    if (!isAuthorized || isLoadingDraft || isTemplate || state.physicalStateId != null) return
    const solido = physicalStates.find((p) => p.code === 'SOLIDO')
    if (solido) setState({ physicalStateId: solido.id })
  }, [isAuthorized, isLoadingDraft, isTemplate, physicalStates, state.physicalStateId])

  // Código interno propuesto (RN-047, decisión del usuario 2026-11-03): solo
  // al CREAR y mientras el usuario no lo haya tocado. Para platform staff
  // depende de la organización elegida, así que se vuelve a pedir si cambia.
  useEffect(() => {
    if (!isAuthorized || isEditing || wasteId || codeWasEdited) return
    if (isPlatformStaff && !state.organizationId) return
    let cancelled = false
    fetchNextWasteCode(isPlatformStaff ? state.organizationId! : undefined)
      .then((result) => {
        if (!cancelled) setState({ code: result.code })
      })
      .catch(() => {})
    return () => {
      cancelled = true
    }
  }, [isAuthorized, isEditing, wasteId, codeWasEdited, isPlatformStaff, state.organizationId])

  function buildPayload(provisionalName?: string) {
    return {
      // Vacío al crear = el backend asigna el consecutivo (`Waste::booted()`).
      code: state.code.trim() || undefined,
      waste_category_id: state.wasteCategoryId ?? undefined,
      name: state.name.trim() ? state.name : (provisionalName ?? state.name),
      description: state.description || undefined,
      physical_state_id: state.physicalStateId ?? undefined,
      branch_id: state.branchId ?? undefined,
      quantity: state.quantity ? Number(state.quantity) : undefined,
      measurement_unit_id: state.measurementUnitId ?? undefined,
      generation_frequency_id: state.generationFrequencyId ?? undefined,
      internal_reference: state.internalReference || undefined,
      operational_notes: state.operationalNotes || undefined,
    }
  }

  // Persiste el estado actual -- crea el residuo en el primer guardado
  // (Paso 1), actualiza en cualquier paso posterior. Retorna el id del
  // residuo (nuevo o existente), o null si falló.
  // Núcleo de `persist()` SIN tocar `isSaving` -- usado también por el
  // chequeo silencioso de "Tratamiento Preaprobado Detectado" en segundo
  // plano (ver efecto de abajo), que NO debe deshabilitar "Siguiente"/
  // "Guardar Borrador" mientras corre (bug real detectado en TDD: si
  // reutiliza `isSaving`, una carrera entre el auto-guardado en segundo
  // plano y el click del usuario en "Siguiente" deja el botón deshabilitado
  // justo cuando el usuario intenta avanzar).
  async function persistCore(provisionalName?: string): Promise<number | string | null> {
    setSaveError(null)
    try {
      if (!wasteId) {
        if (isPlatformStaff && !state.organizationId) {
          setSaveError('Selecciona la organización dueña del residuo.')
          return null
        }
        const { waste: created } = await createWaste({
          ...buildPayload(provisionalName),
          organization_id: isPlatformStaff ? state.organizationId! : undefined,
        })
        setWasteId(created.id)
        // Si se dejó vacío, el backend asignó uno: se adopta para que los
        // guardados siguientes no intenten dejarlo sin código.
        setState({ code: created.code ?? state.code })
        return created.id
      }
      if (!state.code.trim()) {
        setSaveError('El código interno es obligatorio.')
        return null
      }
      await updateWaste(wasteId, buildPayload(provisionalName))
      return wasteId
    } catch (error) {
      setSaveError(errorMessage(error, 'name'))
      return null
    }
  }

  async function persist(provisionalName?: string): Promise<number | string | null> {
    setIsSaving(true)
    try {
      return await persistCore(provisionalName)
    } finally {
      setIsSaving(false)
    }
  }

  async function persistClassification(id: number | string) {
    const { waste: streamsResult } = await syncWasteWasteStreams(id, [...state.streamYIds, ...state.streamAIds])
    await syncWasteUnCodes(id, state.unCodeIds)
    const { waste: hazardResult } = await syncWasteHazardCharacteristics(id, state.hazardCharacteristicIds)
    type WasteDangerFields = { waste_danger?: string | null; waste_danger_characteristic?: { name: string } | null }
    const hazard = hazardResult as WasteDangerFields
    const streams = streamsResult as WasteDangerFields
    setWasteDanger(
      hazard.waste_danger_characteristic?.name ?? hazard.waste_danger ?? streams.waste_danger_characteristic?.name ?? streams.waste_danger ?? null,
    )
  }

  // "Tratamiento Preaprobado Detectado" -- al agregar la PRIMERA corriente/
  // código (Y, A o UN), guarda automáticamente el Borrador (si el residuo
  // aún no existe) y sincroniza la clasificación (si aún no se ha guardado),
  // igual que "Guardar Borrador", para que `fetchWastePreapprovedMatches()`
  // -- que consulta la clasificación YA guardada en el servidor -- pueda
  // encontrar matches reales. Se revisa una única vez por sesión de wizard
  // (`preapprovedChecked`).
  //
  // Guard de Organización (riesgo menor introducido al fusionar Corrientes/
  // Peligrosidad con Organización en el mismo Paso 1, sin orden forzado
  // entre ambos campos): si un platform staff agrega una corriente ANTES de
  // elegir organización, `persistCore()` fallaría por su propio gate
  // (`organizationId` requerido) -- pero `preapprovedCheckedRef.current` ya
  // se habría marcado `true` ANTES de esa llamada, dejando el chequeo
  // "gastado" para siempre en esa sesión aunque el usuario elija la
  // organización después. Se espera explícitamente a que la organización
  // esté resuelta antes de marcar el chequeo como hecho. Para tenants el
  // comportamiento es idéntico a antes (Organización nunca se muestra, la
  // condición nunca bloquea).
  useEffect(() => {
    if (!isAuthorized || step !== 1 || preapprovedCheckedRef.current || !hasClassification) return
    if (isPlatformStaff && !state.organizationId) return
    // FR-018: con la tarjeta "Residuo Preaprobado" no hay sugerencia pasiva, y
    // sincronizar una clasificación TEMPLATE respondería 422 (FR-008).
    if (isTemplate || declarationMode === 'PREAPPROVED') return
    preapprovedCheckedRef.current = true
    let cancelled = false
    ;(async () => {
      const id = await persistCore()
      if (!id || cancelled) return
      try {
        await persistClassification(id)
        const { matches } = await fetchWastePreapprovedMatches(id)
        if (!cancelled) setPreapprovedMatches(matches)
      } catch {
        if (!cancelled) setPreapprovedMatches([])
      }
    })()
    return () => {
      cancelled = true
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [isAuthorized, step, hasClassification, isPlatformStaff, state.organizationId, isTemplate, declarationMode])

  // POST .../preapproved-matches/{id}/use (spec 004, FR-017b/FR-017c): con el
  // residuo en Borrador solo deja elegido el tratamiento (`inherited: false`);
  // el residuo SIGUE en Borrador (el wizard no toca su estado), así que
  // "Enviar Declaración" sigue funcionando y la herencia de la aprobación
  // técnica ocurre al declarar. El mensaje no dice que el Gestor confirme nada.
  async function handleUsePreapprovedMatch(matchId: number) {
    if (!wasteId) return
    setUsePreapprovedError(null)
    setIsUsingPreapprovedMatch(true)
    try {
      const result = await usePreapprovedTreatmentMatch(wasteId, matchId)
      setUsePreapprovedMessage(result.inherited ? PREAPPROVED_INHERITED_MESSAGE : PREAPPROVED_CHOSEN_MESSAGE)
    } catch (error) {
      setUsePreapprovedError(errorMessage(error, 'treatment_approval_id'))
    } finally {
      setIsUsingPreapprovedMatch(false)
    }
  }

  // Spec 004, T027 (research D7): elegir la tarjeta guarda primero el
  // Borrador (catálogo y aplicación van con alcance de residuo) y abre el
  // catálogo. Si el guardado falla, la tarjeta vuelve a "Residuo Nuevo".
  async function handleChoosePreapprovedCard() {
    setSourceError(null)
    setDeclarationMode('PREAPPROVED')
    setIsPreparingPicker(true)
    try {
      const usesProvisionalName = !state.name.trim()
      const id = await persist(PROVISIONAL_PREAPPROVED_NAME)
      if (!id) {
        if (!isTemplate) setDeclarationMode('NEW')
        return
      }
      // El servidor ya guardó el nombre provisional (y el listado lo muestra):
      // el campo lo refleja para que el usuario lo vea y lo cambie, y para que
      // un guardado posterior sin aplicar el preaprobado no envíe `name: ''`.
      if (usesProvisionalName) setState({ name: PROVISIONAL_PREAPPROVED_NAME })
      setIsPickerOpen(true)
    } finally {
      setIsPreparingPicker(false)
    }
  }

  // Refresca el asistente desde `waste` de POST/DELETE preapproved-source.
  // Solo los campos que el backend copia o recalcula (FR-007): sede, cantidad,
  // código y notas siguen siendo los del usuario.
  function applySourceWaste(waste: AdminWasteWithPreapprovedSource) {
    const assignments = waste.waste_stream_assignments ?? []
    setState({
      name: waste.name,
      description: waste.description ?? '',
      wasteCategoryId: waste.waste_category_id,
      physicalStateId: waste.physical_state_id,
      measurementUnitId: waste.measurement_unit_id ?? null,
      generationFrequencyId: waste.generation_frequency_id,
      streamYIds: assignments.filter((a) => a.waste_stream.tipo === 'Y').map((a) => a.waste_stream_id),
      streamAIds: assignments.filter((a) => a.waste_stream.tipo === 'A').map((a) => a.waste_stream_id),
      unCodeIds: (waste.waste_un_codes ?? []).map((a) => a.un_code_id),
      hazardCharacteristicIds: (waste.waste_hazard_characteristics ?? []).map((a) => a.hazard_characteristic_id),
    })
    setWasteDanger(waste.waste_danger_characteristic?.name ?? waste.waste_danger)
    setPreapprovedSource(waste.preapproved_source ?? null)
  }

  async function handleApplyPreapproved(item: PreapprovedCatalogItem) {
    if (!wasteId) return
    setSourceError(null)
    setIsApplyingSource(true)
    try {
      const { waste } = await applyPreapprovedSource(wasteId, item.treatment_approval_id)
      applySourceWaste(waste)
      // FR-010b: el backend ya copió la ficha del preaprobado al residuo; si el
      // preaprobado no trae, `sds_file` es la que el residuo ya tuviera.
      setSdsFile(waste.sds_file ?? null)
      setIsSdsInherited(Boolean(waste.sds_file) && item.preapproved_waste.has_sds)
      // FR-018: sin sugerencia pasiva con un preaprobado de origen.
      setPreapprovedMatches([])
      setUsePreapprovedMessage(null)
      setIsPickerOpen(false)
    } catch (error) {
      setSourceError(errorMessage(error, 'treatment_approval_id'))
    } finally {
      setIsApplyingSource(false)
    }
  }

  // FR-015: volver a "Residuo Nuevo" quita el origen en el servidor; los datos
  // copiados se quedan, ahora editables. Sin origen aplicado, solo se cierra.
  async function handleChooseNewCard() {
    setSourceError(null)
    if (!isTemplate || !wasteId) {
      setIsPickerOpen(false)
      setDeclarationMode('NEW')
      return
    }
    setIsApplyingSource(true)
    try {
      const { waste } = await clearPreapprovedSource(wasteId)
      setPreapprovedSource(waste.preapproved_source ?? null)
      setIsSdsInherited(false)
      setIsPickerOpen(false)
      setDeclarationMode('NEW')
    } catch (error) {
      setSourceError(errorMessage(error, 'status'))
    } finally {
      setIsApplyingSource(false)
    }
  }

  async function handleSaveDraft() {
    const id = await persist()
    if (!id) return
    // TEMPLATE: la clasificación es la del preaprobado y el backend rechaza
    // cambiarla con 422 (FR-008); no se reenvía.
    if (step === 1 && !isTemplate) {
      await persistClassification(id).catch((error) => setSaveError(errorMessage(error, 'waste_stream_ids')))
    }
    setSaveMessage('Borrador guardado.')
  }

  async function handleNext() {
    setSaveMessage(null)
    const id = await persist()
    if (!id) return
    if (step === 1 && !isTemplate) {
      try {
        await persistClassification(id)
      } catch (error) {
        setSaveError(errorMessage(error, 'waste_stream_ids'))
        return
      }
    }
    setStep((current) => Math.min(TOTAL_STEPS, current + 1))
  }

  function handlePrevious() {
    setSaveMessage(null)
    setSaveError(null)
    setStep((current) => Math.max(1, current - 1))
  }

  async function handleUploadPhotos(fileList: FileList | null) {
    if (!fileList || !wasteId) return
    const remaining = MAX_PHOTOS - photos.length
    const toUpload = Array.from(fileList).slice(0, Math.max(0, remaining))
    for (const file of toUpload) {
      try {
        const { file: uploaded } = await uploadFile({ file, entityType: 'WASTE', entityId: wasteId, fileCategory: 'WASTE_PHOTO' })
        setPhotos((current) => [...current, uploaded])
        setFilesError(null)
      } catch (error) {
        setFilesError(errorMessage(error, 'file'))
      }
    }
  }

  async function handleUploadSds(fileList: FileList | null) {
    const file = fileList?.[0]
    if (!file || !wasteId) return
    try {
      const { file: uploaded } = await uploadFile({ file, entityType: 'WASTE', entityId: wasteId, fileCategory: 'SDS' })
      setSdsFile(uploaded)
      setIsSdsInherited(false)
      setFilesError(null)
    } catch (error) {
      setFilesError(errorMessage(error, 'file'))
    }
  }

  async function handleUploadAdditionalDocument(fileList: FileList | null) {
    const file = fileList?.[0]
    if (!file || !wasteId) return
    try {
      const { file: uploaded } = await uploadFile({ file, entityType: 'WASTE', entityId: wasteId, fileCategory: 'ADDITIONAL_DOCUMENT' })
      setAdditionalDocuments((current) => [...current, uploaded])
      setFilesError(null)
    } catch (error) {
      setFilesError(errorMessage(error, 'file'))
    }
  }

  // FR-016d: el backend responde 422 si es la última SDS de un peligroso fuera
  // de Borrador; en ese caso la UI ni siquiera ofrece quitarla.
  async function handleRemoveSds() {
    if (!sdsFile) return
    try {
      await deleteFile(sdsFile.id)
      setSdsFile(null)
      setIsSdsInherited(false)
      setFilesError(null)
    } catch (error) {
      setFilesError(errorMessage(error, 'file'))
    }
  }

  async function handleRemovePhoto(id: number) {
    try {
      await deleteFile(id)
      setPhotos((current) => current.filter((photo) => photo.id !== id))
    } catch (error) {
      setFilesError(errorMessage(error, 'file'))
    }
  }

  async function handleSubmitDeclaration() {
    if (!wasteId) return
    setSubmitError(null)
    setIsSubmitting(true)
    try {
      const result = await submitWaste(wasteId)
      // FR-013: el preaprobado de origen ya no era válido; quedó Declarado sin
      // heredar y el usuario debe leer el aviso del backend.
      if (result.preapproved_warning) {
        setDeclarationResult({
          kind: 'warning',
          message: `Residuo declarado sin heredar el tratamiento preaprobado. ${result.preapproved_warning}`,
        })
        return
      }
      // FR-011/FR-017b: heredó la aprobación técnica y quedó Clasificado.
      const inherited = result.inherited_treatment_approval
      if (inherited) {
        const treatmentName = inherited.branch_treatment?.treatment?.name
        const organizationName = inherited.organization?.legal_name
        const source = treatmentName ? ` de ${treatmentName}${organizationName ? ` (${organizationName})` : ''}` : ''
        setDeclarationResult({
          kind: 'inherited',
          message: `Residuo declarado. Heredó la aprobación técnica${source} y quedó Clasificado; falta la aprobación final.`,
        })
        return
      }
      router.push(`/admin/wastes/${wasteId}`)
    } catch (error) {
      setSubmitError(errorMessage(error, 'status'))
    } finally {
      setIsSubmitting(false)
    }
  }

  const isRespelDetected = hasClassification

  // Residuo PELIGROSO: corriente Y/A o característica de peligrosidad. Exige la
  // ficha de seguridad para declarar (decisión del usuario, 2026-11-03; mismo
  // criterio que `Waste::isHazardous()` en el backend, que también la exige).
  const isHazardous =
    state.streamYIds.length > 0 || state.streamAIds.length > 0 || state.hazardCharacteristicIds.length > 0

  const finalChecklist: ChecklistItem[] = useMemo(
    () => [
      { label: 'Residuo identificado y clasificado', complete: state.name.trim().length > 0 && state.wasteCategoryId != null },
      { label: 'Corrientes regulatorias asignadas (Y/A/UN)', complete: hasClassification },
      { label: 'Cantidad y unidad declaradas', complete: state.quantity.trim().length > 0 && state.measurementUnitId != null },
      { label: 'Sede generadora confirmada', complete: state.branchId != null },
      { label: 'Frecuencia de generación registrada', complete: state.generationFrequencyId != null },
      // Fotografías: siempre opcionales al declarar (decisión del usuario,
      // 2026-11-05) -- no entran en la validación final.
      // Solo para residuos peligrosos (2026-11-03). Para los demás sigue siendo
      // opcional al declarar; el Gestor puede pedirla al evaluar
      // (`waste_treatment_approvals.requires_sds`, decisión del 2026-08-13).
      ...(isHazardous ? [{ label: 'Ficha de seguridad SDS (residuo peligroso)', complete: sdsFile != null }] : []),
    ],
    [state, hasClassification, isHazardous, sdsFile]
  )

  const isReadyToSubmit = finalChecklist.every((item) => item.complete)

  const stepChecklist: ChecklistItem[] = useMemo(() => {
    if (step === 1) {
      return [
        { label: 'Tipo de declaración', complete: true },
        { label: 'Nombre del residuo', complete: state.name.trim().length > 0 },
        { label: 'Descripción técnica', complete: state.description.trim().length > 0 },
        { label: 'Categoría de Residuo', complete: state.wasteCategoryId != null },
        { label: 'Estado físico', complete: state.physicalStateId != null },
        // Sede generadora se completa en este mismo paso (ver fusión de
        // Organización+Sede al inicio del Paso 1) -- el item se mueve aquí
        // desde el viejo checklist del Paso 3.
        { label: 'Sede generadora', complete: state.branchId != null },
        { label: 'Corrientes/UN asignados', complete: hasClassification },
        { label: 'Características de Peligrosidad', complete: state.hazardCharacteristicIds.length > 0 },
      ]
    }
    if (step === 2) {
      return [
        { label: 'Cantidad y unidad', complete: state.quantity.trim().length > 0 && state.measurementUnitId != null },
        { label: 'Frecuencia de generación', complete: state.generationFrequencyId != null },
      ]
    }
    return [
      { label: 'Fotografías (opcional)', complete: photos.length > 0 },
      // Obligatoria solo para residuos peligrosos (2026-11-03); si no, se marca
      // si ya se adjuntó, pero no bloquea el envío.
      {
        label: isHazardous ? 'Ficha de seguridad SDS (obligatoria)' : 'Ficha de seguridad SDS (opcional)',
        complete: sdsFile != null,
      },
    ]
  }, [step, state, hasClassification, photos.length, sdsFile, isHazardous])

  if (!isAuthorized || isLoadingDraft) {
    return (
      <EcoLinkSpinner />
    )
  }

  if (loadError) {
    return (
      <p className="text-sm text-destructive" role="alert">
        {loadError}
      </p>
    )
  }

  const streamYItems = wasteStreamsY.map((s) => ({ id: s.id, label: s.code, sublabel: s.name }))
  const streamAItems = wasteStreamsA.map((s) => ({ id: s.id, label: s.code, sublabel: s.name }))
  const unCodeItems = unCodes.map((c) => ({ id: c.id, label: c.code, sublabel: c.name }))

  const stepTitles: Record<number, string> = {
    1: 'Identificación y Caracterización',
    2: 'Información de Generación',
    3: 'Evidencias y Documentos',
  }

  return (
    <div className="grid grid-cols-1 gap-4 lg:grid-cols-[1fr_360px]">
      <Card>
        <CardContent className="flex flex-col gap-4">
          <div className="flex items-center justify-between border-b border-border pb-3">
            <h2 className="text-sm font-semibold">
              Paso {step} de {TOTAL_STEPS} — {stepTitles[step]}
            </h2>
            <Badge variant="outline">{step}/{TOTAL_STEPS}</Badge>
          </div>

          {step === 1 && (
            <div className="flex flex-col gap-4">
              <div className="flex flex-col gap-2">
                <span className="text-xs font-semibold text-muted-foreground">TIPO DE DECLARACIÓN</span>
                <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                  <label className={declarationCardClass(declarationMode === 'NEW')}>
                    <span className="flex items-center gap-2 text-sm font-semibold">
                      <input
                        type="radio"
                        name="declarationType"
                        checked={declarationMode === 'NEW'}
                        disabled={isApplyingSource || isPreparingPicker}
                        onChange={() => handleChooseNewCard()}
                        aria-label="Residuo Nuevo"
                      />
                      Residuo Nuevo
                    </span>
                    <span className="text-xs text-muted-foreground">Declaración desde cero</span>
                  </label>
                  <label
                    className="flex cursor-not-allowed flex-col gap-1 rounded-lg border border-border p-3 opacity-60"
                    title="Próximamente"
                  >
                    <span className="flex items-center gap-2 text-sm font-semibold">
                      <input type="radio" name="declarationType" disabled aria-label="Residuo Existente" />
                      Residuo Existente
                    </span>
                    <span className="text-xs text-muted-foreground">Usar registro previo</span>
                  </label>
                  {/* Spec 004, FR-006: habilitada (antes "Próximamente"). */}
                  <label className={declarationCardClass(declarationMode === 'PREAPPROVED')}>
                    <span className="flex items-center gap-2 text-sm font-semibold">
                      <input
                        type="radio"
                        name="declarationType"
                        checked={declarationMode === 'PREAPPROVED'}
                        disabled={isApplyingSource || isPreparingPicker}
                        onChange={() => handleChoosePreapprovedCard()}
                        aria-label="Residuo Preaprobado"
                      />
                      Residuo Preaprobado
                    </span>
                    <span className="text-xs text-muted-foreground">Tratamiento aprobado</span>
                  </label>
                </div>
                {isPreparingPicker && (
                  <p className="text-xs text-muted-foreground" role="status">
                    Guardando el borrador…
                  </p>
                )}
                {isTemplate && preapprovedSource && (
                  <div className="flex flex-col items-start gap-2 rounded-lg border border-primary/40 bg-primary/5 p-3 text-xs sm:flex-row sm:items-center sm:justify-between">
                    <p>
                      Origen: residuo preaprobado{' '}
                      <span className="font-semibold">«{preapprovedSource.preapproved_waste?.name ?? 'preaprobado'}»</span>
                      {preapprovedSource.organization ? ` de ${preapprovedSource.organization.legal_name}` : ''}
                    </p>
                    {!isPickerOpen && (
                      <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        disabled={isApplyingSource}
                        onClick={() => setIsPickerOpen(true)}
                      >
                        Cambiar preaprobado
                      </Button>
                    )}
                  </div>
                )}
                {isPickerOpen && wasteId && (
                  <PreapprovedPicker
                    wasteId={wasteId}
                    selectedApprovalId={preapprovedSource?.mode === 'TEMPLATE' ? preapprovedSource.treatment_approval_id : null}
                    isApplying={isApplyingSource}
                    onSelect={handleApplyPreapproved}
                    onCancel={isTemplate ? () => setIsPickerOpen(false) : handleChooseNewCard}
                  />
                )}
                {sourceError && (
                  <p className="text-xs text-destructive" role="alert">
                    {sourceError}
                  </p>
                )}
              </div>

              <div className="flex flex-col gap-3 border-t border-border pt-3">
                <span className="text-xs font-semibold text-muted-foreground">INFORMACIÓN BÁSICA</span>
                {isPlatformStaff && (
                  // Catálogo de organizaciones acotado (mercado colombiano
                  // regulado) -- se reemplaza el selector con debounce+red
                  // (`OrganizationSearchSelect`) por uno que carga el
                  // catálogo completo una vez y filtra en memoria (ver
                  // docblock de `OrganizationQuickSelect`), este selector
                  // solo lo usa platform staff.
                  <>
                    <OrganizationQuickSelect
                      label="Organización"
                      htmlId="wasteOrganizationId"
                      // Solo se exige al crear (`persistCore()`); después es inmutable.
                      required={wasteId == null}
                      // Inmutable al EDITAR: el update nunca manda
                      // `organization_id` (el frontend lo omite y el backend
                      // además lo descarta), así que dejarlo editable era un
                      // no-op silencioso -- se cambiaba, se guardaba sin error
                      // y no tenía efecto (reporte del usuario, 2026-08-13).
                      disabled={isEditing}
                      selectedId={state.organizationId}
                      selectedLabel={state.organizationLabel}
                      onSelect={(result) => setState({ organizationId: result.id, organizationLabel: result.legal_name })}
                      onClear={() => setState({ organizationId: null, organizationLabel: null })}
                    />
                    {isEditing && (
                      <p className="text-xs text-muted-foreground">
                        La organización no se puede cambiar después de declarar el residuo: sus evaluaciones,
                        tratamientos asignados y servicios ya procesados quedarían apuntando a otra organización.
                      </p>
                    )}
                  </>
                )}
                {/* Sede Generadora -- se movió aquí (pedido explícito de UX,
                    2026-09-28), justo después de Organización: para platform
                    staff la carga de sedes ya depende de `state.organizationId`
                    (ver efecto correspondiente, sin cambios); para el resto de
                    organizaciones (tenant), Sede queda sola en este lugar,
                    precargada con las sedes de su propia organización. */}
                <div className="flex flex-col gap-1.5">
                  <Label htmlFor="branchId" required>Sede Generadora</Label>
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
                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                  <div className="flex flex-col gap-1.5">
                    {/* RN-047: al crear, vacío = el backend asigna el consecutivo;
                        una vez guardado ya no puede quedar vacío -- `*` dinámico. */}
                    <Label htmlFor="wasteCode" required={wasteId != null}>
                      Código Interno
                    </Label>
                    <Input
                      id="wasteCode"
                      aria-required={wasteId != null}
                      value={state.code}
                      maxLength={50}
                      onChange={(event) => {
                        setCodeWasEdited(true)
                        setState({ code: event.target.value })
                      }}
                    />
                    <p className="text-xs text-muted-foreground">Propuesto por el sistema; puedes cambiarlo.</p>
                  </div>
                  <div className="flex flex-col gap-1.5">
                    <Label htmlFor="wasteName" required>Nombre del Residuo</Label>
                    <Input id="wasteName" aria-required="true" value={state.name} onChange={(event) => setState({ name: event.target.value })} />
                  </div>
                </div>
                <div className="flex flex-col gap-1.5">
                  <Label htmlFor="wasteDescription">Descripción Técnica</Label>
                  <Textarea
                    id="wasteDescription"
                    value={state.description}
                    onChange={(value) => setState({ description: value })}
                    placeholder="Descripción técnica del residuo, proceso generador, características…"
                  />
                </div>
                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                  <div className="flex flex-col gap-1.5">
                    <Label htmlFor="wasteCategoryId" required>Categoría de Residuo</Label>
                    <Select
                      items={wasteCategories.map((c) => ({ value: String(c.id), label: c.name }))}
                      value={state.wasteCategoryId !== null ? String(state.wasteCategoryId) : null}
                      onValueChange={(value) => setState({ wasteCategoryId: value !== null ? Number(value) : null })}
                    >
                      <SelectTrigger id="wasteCategoryId" aria-required="true">
                        <SelectValue placeholder="Selecciona una categoría" />
                      </SelectTrigger>
                      <SelectContent>
                        {wasteCategories.map((category) => (
                          <SelectItem key={category.id} value={String(category.id)}>
                            {category.name}
                          </SelectItem>
                        ))}
                      </SelectContent>
                    </Select>
                  </div>
                  <div className="flex flex-col gap-1.5">
                    <Label htmlFor="physicalStateId">Estado Físico</Label>
                    <Select
                      items={physicalStates.map((p) => ({ value: String(p.id), label: p.name }))}
                      value={state.physicalStateId !== null ? String(state.physicalStateId) : null}
                      onValueChange={(value) => setState({ physicalStateId: value !== null ? Number(value) : null })}
                    >
                      <SelectTrigger id="physicalStateId">
                        <SelectValue placeholder="Selecciona un estado" />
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
                </div>
              </div>

              {/* Caracterización (viejo Paso 2, fusionado aquí, 2026-09-28):
                  Corrientes Regulatorias + Características de Peligrosidad en
                  un grid de 2 columnas (colapsa a 1 en móvil) -- su contenido
                  compacto (chips + checkboxes) dejaba mucho espacio en blanco
                  apilado en una sola columna angosta (reporte de UX del
                  usuario). Mismo estilo simple sin divisores verticales que ya
                  usa el resto del proyecto (ver CreateOrganizationForm.tsx). */}
              <div className="grid grid-cols-1 gap-4 border-b border-border pb-4 lg:grid-cols-2 lg:gap-6">
                <div className="flex flex-col gap-3">
                  {/* Requisito de GRUPO para enviar: al menos una corriente Y/A o un
                      código UN -- misma marca `*` que `<Label required>`. */}
                  <span
                    className="flex items-center gap-2 text-xs font-semibold text-muted-foreground"
                    data-slot="label"
                    data-required
                  >
                    CORRIENTES REGULATORIAS
                  </span>
                  <p className="-mt-2 text-xs text-muted-foreground">Al menos una corriente Y/A o un código UN.</p>
                  {/* Spec 004, FR-008: con un preaprobado de origen la
                      clasificación es fija (el backend también la bloquea). */}
                  {isTemplate && (
                    <p className="rounded-lg border border-amber-300 bg-amber-50 p-2 text-xs text-amber-900 dark:bg-amber-950/20 dark:text-amber-200" role="note">
                      {classificationLockedMessage(preapprovedSource)}
                    </p>
                  )}
                  <MultiChipPicker
                    label="Corrientes Y"
                    addLabel="+ Agregar Y"
                    items={streamYItems}
                    selectedIds={state.streamYIds}
                    onChange={(ids) => setState({ streamYIds: ids })}
                    readOnly={isTemplate}
                  />
                  <MultiChipPicker
                    label="Corrientes A"
                    addLabel="+ Agregar A"
                    items={streamAItems}
                    selectedIds={state.streamAIds}
                    onChange={(ids) => setState({ streamAIds: ids })}
                    readOnly={isTemplate}
                  />
                  <MultiChipPicker
                    label="Códigos UN"
                    addLabel="+ Agregar UN"
                    items={unCodeItems}
                    selectedIds={state.unCodeIds}
                    onChange={(ids) => setState({ unCodeIds: ids })}
                    readOnly={isTemplate}
                  />
                  {isRespelDetected && (
                    <div className="rounded-lg border border-blue-300 bg-blue-50 p-2 text-xs text-blue-800 dark:bg-blue-950/40 dark:text-blue-300">
                      ℹ Residuo RESPEL detectado · Se requerirán documentos técnicos en el Paso 3
                    </div>
                  )}
                </div>

                {/* El bloque "CARACTERÍSTICAS ESPECIALES" (SDS, caracterización
                    química, transporte especial y EPP) se retiró de aquí el
                    2026-08-13 por corrección del modelo de negocio: no las
                    diligencia el Generador al declarar, las marca el GESTOR al
                    evaluar el residuo para asignarle un tratamiento -- son
                    exigencias de ESE tratamiento, no propiedades del residuo.
                    Viven ahora en la pantalla de evaluación, ver
                    TreatmentApprovalDetailScreen. */}

                <div className="flex flex-col gap-3">
                  <span className="flex items-center gap-1.5 text-xs font-semibold text-muted-foreground">
                    CARACTERÍSTICAS DE PELIGROSIDAD
                    <HazardRiskLevelInfo />
                  </span>
                  <div className="flex flex-col gap-2">
                    {hazardCharacteristics.map((characteristic) => {
                      const checked = state.hazardCharacteristicIds.includes(characteristic.id)
                      const level = hazardRiskLevel(characteristic.risk_level)
                      return (
                        <label key={characteristic.id} className="flex items-center justify-between gap-2 rounded-lg border border-border p-2">
                          <span className="flex items-center gap-2 text-sm">
                            <Checkbox
                              checked={checked}
                              disabled={isTemplate}
                              onCheckedChange={(next) => {
                                const ids = next === true
                                  ? [...state.hazardCharacteristicIds, characteristic.id]
                                  : state.hazardCharacteristicIds.filter((id) => id !== characteristic.id)
                                setState({ hazardCharacteristicIds: ids })
                              }}
                            />
                            {characteristic.name}
                          </span>
                          <span className={`rounded-full px-2 py-0.5 text-xs font-medium ${HAZARD_RISK_LEVEL_CLASSES[level]}`}>
                            {HAZARD_RISK_LEVEL_LABELS[level]}
                          </span>
                        </label>
                      )
                    })}
                  </div>
                  {wasteDanger && (
                    <p className="text-xs text-muted-foreground">
                      Peligrosidad derivada: <Badge variant="destructive">{wasteDanger}</Badge>
                    </p>
                  )}
                </div>
              </div>

              {!isTemplate && preapprovedMatches.length > 0 && (
                <div className="flex flex-col gap-2 rounded-lg border border-blue-300 bg-blue-50 p-3 dark:bg-blue-950/20">
                  <span className="text-xs font-semibold text-blue-900 dark:text-blue-200">Tratamiento Preaprobado Detectado</span>
                  {preapprovedMatches.map((match) => (
                    <div
                      key={match.treatment_approval_id}
                      className="flex flex-col items-start justify-between gap-2 rounded-lg border border-blue-200 bg-background p-2 sm:flex-row sm:items-center dark:border-blue-900"
                    >
                      <div className="text-xs">
                        <p className="font-medium">
                          {match.branch_treatment.treatment.name} · {match.organization.legal_name}
                        </p>
                        {/* Spec 004 (ajuste de seguridad): sin precio; se
                            muestra el preaprobado de origen. */}
                        <p className="text-muted-foreground">
                          {`${match.branch_treatment.branch.name} · ${match.preapproved_waste.name}`}
                        </p>
                      </div>
                      <Button
                        type="button"
                        size="sm"
                        disabled={isUsingPreapprovedMatch}
                        onClick={() => handleUsePreapprovedMatch(match.treatment_approval_id)}
                      >
                        Usar este tratamiento
                      </Button>
                    </div>
                  ))}
                </div>
              )}
              {usePreapprovedMessage && (
                <p className="text-xs text-muted-foreground" role="status">
                  {usePreapprovedMessage}
                </p>
              )}
              {usePreapprovedError && (
                <p className="text-xs text-destructive" role="alert">
                  {usePreapprovedError}
                </p>
              )}
            </div>
          )}

          {step === 2 && (
            <div className="flex flex-col gap-4">
              {/* Sede Generadora se movió al Paso 1 (junto a Organización,
                  pedido explícito de UX, 2026-09-28) -- ya no vive aquí. */}
              <div className="grid grid-cols-1 gap-4 border-b border-border pb-4 sm:grid-cols-2">
                <div className="flex flex-col gap-1.5">
                  <Label htmlFor="generationFrequencyId" required>Frecuencia de Generación</Label>
                  <Select
                    items={generationFrequencies.map((f) => ({ value: String(f.id), label: f.name }))}
                    value={state.generationFrequencyId !== null ? String(state.generationFrequencyId) : null}
                    onValueChange={(value) => setState({ generationFrequencyId: value !== null ? Number(value) : null })}
                  >
                    <SelectTrigger id="generationFrequencyId" aria-required="true">
                      <SelectValue placeholder="Selecciona una frecuencia" />
                    </SelectTrigger>
                    <SelectContent>
                      {generationFrequencies.map((frequency) => (
                        <SelectItem key={frequency.id} value={String(frequency.id)}>
                          {frequency.name}
                        </SelectItem>
                      ))}
                    </SelectContent>
                  </Select>
                </div>
                <div className="flex flex-col gap-1.5">
                  <Label htmlFor="internalReference">
                    Referencia Interna
                  </Label>
                  <Input
                    id="internalReference"
                    value={state.internalReference}
                    onChange={(event) => setState({ internalReference: event.target.value })}
                  />
                </div>
              </div>

              <div className="grid grid-cols-1 gap-4 border-b border-border pb-4 sm:grid-cols-2">
                <div className="flex flex-col gap-1.5">
                  <Label htmlFor="quantity" required>Cantidad estimada</Label>
                  <Input id="quantity" aria-required="true" type="number" min={0} value={state.quantity} onChange={(event) => setState({ quantity: event.target.value })} />
                </div>
                <div className="flex flex-col gap-1.5">
                  <Label htmlFor="measurementUnitId" required>Unidad</Label>
                  <Select
                    items={measurementUnits.map((u) => ({ value: String(u.id), label: u.name }))}
                    value={state.measurementUnitId !== null ? String(state.measurementUnitId) : null}
                    onValueChange={(value) => setState({ measurementUnitId: value !== null ? Number(value) : null })}
                  >
                    <SelectTrigger id="measurementUnitId" aria-required="true">
                      <SelectValue placeholder="Selecciona una unidad" />
                    </SelectTrigger>
                    <SelectContent>
                      {measurementUnits.map((unit) => (
                        <SelectItem key={unit.id} value={String(unit.id)}>
                          {unit.name}
                        </SelectItem>
                      ))}
                    </SelectContent>
                  </Select>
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
                  placeholder="Contexto de la generación, almacenamiento temporal, condiciones especiales…"
                />
              </div>
            </div>
          )}

          {step === 3 && (
            <div className="flex flex-col gap-4">
              <div className="flex flex-col gap-2 border-b border-border pb-4">
                <span
                  className="flex items-center gap-2 text-xs font-semibold text-muted-foreground"
                  data-slot="label"
                >
                  FOTOGRAFÍAS DEL RESIDUO
                </span>
                <p className="text-xs text-muted-foreground">Opcional, máximo {MAX_PHOTOS}</p>
                <label
                  className="flex cursor-pointer flex-col items-center justify-center gap-1 rounded-lg border-2 border-dashed border-blue-300 bg-blue-50/40 p-4 text-center dark:bg-blue-950/10"
                  onDragOver={(event) => event.preventDefault()}
                  onDragEnter={(event) => event.preventDefault()}
                  onDrop={(event) => {
                    event.preventDefault()
                    event.stopPropagation()
                    handleUploadPhotos(event.dataTransfer.files)
                  }}
                >
                  <span className="text-sm font-medium">Arrastra fotos aquí o haz clic para seleccionar</span>
                  <span className="text-xs text-muted-foreground">JPG, PNG · Máx. 10 MB</span>
                  <input
                    type="file"
                    accept="image/jpeg,image/png,image/webp"
                    multiple
                    className="sr-only"
                    aria-label="Seleccionar fotos"
                    disabled={photos.length >= MAX_PHOTOS}
                    onChange={(event) => handleUploadPhotos(event.target.files)}
                  />
                </label>
                {photos.length > 0 && (
                  <p className="text-xs font-medium text-emerald-700">{photos.length} foto(s) cargada(s)</p>
                )}
                <div className="grid grid-cols-2 gap-2 sm:grid-cols-4">
                  {photos.map((photo) => (
                    <div key={photo.id} className="relative rounded-lg border border-border p-2 text-center">
                      <p className="truncate text-xs">{photo.original_filename}</p>
                      <button
                        type="button"
                        aria-label={`Eliminar ${photo.original_filename}`}
                        className="absolute right-1 top-1 flex size-4 items-center justify-center rounded-full bg-destructive text-[10px] text-destructive-foreground"
                        onClick={() => handleRemovePhoto(photo.id)}
                      >
                        ✕
                      </button>
                    </div>
                  ))}
                </div>
              </div>

              {/* Siempre visible (2026-08-13). Obligatoria para un residuo
                  peligroso -- corriente Y/A o característica de peligrosidad
                  (decisión del usuario, 2026-11-03; el backend también la
                  exige al declarar). Para los demás es opcional y el Gestor
                  puede pedirla al evaluar. */}
              <div className="flex flex-col gap-2 border-b border-border pb-4">
                <span
                  className="flex items-center gap-2 text-xs font-semibold text-muted-foreground"
                  data-slot="label"
                  data-required={isHazardous || undefined}
                >
                  FICHA DE SEGURIDAD (SDS)
                </span>
                <p className="text-xs text-muted-foreground">
                  {isHazardous
                    ? 'Formato PDF · Obligatoria: el residuo es peligroso (tiene corriente Y/A o característica de peligrosidad)'
                    : 'Formato PDF · Adjúntela si la tiene; el Gestor puede solicitarla al evaluar'}
                </p>
                  {sdsFile ? (
                    <div className="flex flex-col gap-1">
                      <div className="flex items-center justify-between gap-2 rounded-lg border border-emerald-300 bg-emerald-50 p-2 text-sm dark:bg-emerald-950/20">
                        <span className="min-w-0 truncate">{sdsFile.original_filename}</span>
                        <div className="flex shrink-0 items-center gap-3">
                          <label
                            className="cursor-pointer text-xs font-medium text-primary hover:underline"
                            onDragOver={(event) => event.preventDefault()}
                            onDragEnter={(event) => event.preventDefault()}
                            onDrop={(event) => {
                              event.preventDefault()
                              event.stopPropagation()
                              handleUploadSds(event.dataTransfer.files)
                            }}
                          >
                            Reemplazar
                            <input
                              type="file"
                              accept="application/pdf"
                              className="sr-only"
                              aria-label="Reemplazar Ficha de Seguridad"
                              onChange={(event) => handleUploadSds(event.target.files)}
                            />
                          </label>
                          {/* FR-016d: en un peligroso ya declarado solo se reemplaza. */}
                          {!(isHazardous && wasteStatus !== 'BR') && (
                            <button
                              type="button"
                              className="text-xs font-medium text-destructive hover:underline"
                              aria-label="Quitar Ficha de Seguridad"
                              onClick={handleRemoveSds}
                            >
                              Quitar
                            </button>
                          )}
                        </div>
                      </div>
                      {isSdsInherited && (
                        <p className="text-xs text-muted-foreground">Heredada del residuo preaprobado; puede reemplazarla por la suya.</p>
                      )}
                      {isHazardous && wasteStatus !== 'BR' && (
                        <p className="text-xs text-muted-foreground">
                          En un residuo peligroso ya declarado la ficha no se puede quitar, solo reemplazar.
                        </p>
                      )}
                    </div>
                  ) : (
                    <label
                      className="cursor-pointer rounded-lg border border-dashed border-border p-3 text-center text-sm text-muted-foreground"
                      onDragOver={(event) => event.preventDefault()}
                      onDragEnter={(event) => event.preventDefault()}
                      onDrop={(event) => {
                        event.preventDefault()
                        event.stopPropagation()
                        handleUploadSds(event.dataTransfer.files)
                      }}
                    >
                      📎 Adjuntar Ficha de Seguridad (PDF)
                      <input
                        type="file"
                        accept="application/pdf"
                        className="sr-only"
                        aria-label="Adjuntar Ficha de Seguridad"
                        onChange={(event) => handleUploadSds(event.target.files)}
                      />
                    </label>
                  )}
              </div>

              <div className="flex flex-col gap-2">
                <span className="text-xs font-semibold text-muted-foreground">DOCUMENTOS ADICIONALES</span>
                <p className="text-xs text-muted-foreground">Manifiestos, permisos, autorizaciones</p>
                <label
                  className="cursor-pointer rounded-lg border border-dashed border-border p-3 text-center text-sm text-muted-foreground"
                  onDragOver={(event) => event.preventDefault()}
                  onDragEnter={(event) => event.preventDefault()}
                  onDrop={(event) => {
                    event.preventDefault()
                    event.stopPropagation()
                    handleUploadAdditionalDocument(event.dataTransfer.files)
                  }}
                >
                  📎 Adjuntar documento adicional
                  <input
                    type="file"
                    className="sr-only"
                    aria-label="Adjuntar documento adicional"
                    onChange={(event) => handleUploadAdditionalDocument(event.target.files)}
                  />
                </label>
                <ul className="flex flex-col gap-1">
                  {additionalDocuments.map((document) => (
                    <li key={document.id} className="rounded-lg border border-border p-2 text-xs">
                      {document.original_filename}
                    </li>
                  ))}
                </ul>
              </div>

              {filesError && (
                <p className="text-sm text-destructive" role="alert">
                  {filesError}
                </p>
              )}

              <div className="rounded-lg border border-blue-300 bg-blue-50 p-2 text-xs text-blue-800 dark:bg-blue-950/40 dark:text-blue-300">
                📁 {photos.length + (sdsFile ? 1 : 0) + additionalDocuments.length} archivos adjuntos
              </div>

              {/* Viejo Paso 5 ("Confirmación y Envío"), 2026-09-28: dejó de
                  ser un paso de navegación aparte -- era solo un resumen de
                  información ya ingresada, que obligaba a un click adicional
                  sin aportar nada nuevo salvo esta checklist y el texto legal.
                  Su grid de resumen (Categoría/Sede/Frecuencia) se integró al
                  panel lateral "Resumen de Declaración" (ya visible en todos
                  los pasos); los badges de corrientes y el conteo de
                  "Documentos y Tratamiento" se descartaron sin pérdida real
                  (el panel lateral ya resume "Corrientes: N asignadas" y
                  "Archivos: N cargados" al mismo nivel de detalle). */}
              <div className="flex flex-col gap-2 border-t border-border pt-4">
                <span className="text-xs font-semibold text-muted-foreground">VALIDACIÓN FINAL</span>
                <ChecklistList items={finalChecklist} />
              </div>

              <div className="rounded-lg border border-border bg-muted/40 p-3 text-xs text-muted-foreground">
                Declaro bajo juramento que la información consignada en este formulario es verídica y completa, conforme a
                los requisitos del Decreto 1076 de 2015 y las normas concordantes. Entiendo que la falsedad en la
                declaración conlleva sanciones administrativas y penales según la legislación colombiana vigente.
              </div>

              {submitError && (
                <p className="text-sm text-destructive" role="alert">
                  {submitError}
                </p>
              )}
              {declarationResult && (
                <div
                  role={declarationResult.kind === 'warning' ? 'alert' : 'status'}
                  className={`flex flex-col items-start gap-2 rounded-lg border p-3 text-sm sm:flex-row sm:items-center sm:justify-between ${
                    declarationResult.kind === 'warning'
                      ? 'border-amber-300 bg-amber-50 text-amber-900 dark:bg-amber-950/20 dark:text-amber-200'
                      : 'border-emerald-300 bg-emerald-50 text-emerald-900 dark:bg-emerald-950/20 dark:text-emerald-200'
                  }`}
                >
                  <p>{declarationResult.message}</p>
                  <Button type="button" size="sm" variant="outline" onClick={() => router.push(`/admin/wastes/${wasteId}`)}>
                    Ver residuo
                  </Button>
                </div>
              )}
            </div>
          )}

          {saveError && (
            <p className="text-sm text-destructive" role="alert">
              {saveError}
            </p>
          )}
          {saveMessage && (
            <p className="text-sm text-muted-foreground" role="status">
              {saveMessage}
            </p>
          )}

          <div className="flex items-center justify-between border-t border-border pt-3">
            <Button type="button" variant="outline" disabled={step === 1} onClick={handlePrevious}>
              ← Anterior
            </Button>
            <div className="flex items-center gap-2">
              <Button type="button" variant="outline" disabled={isSaving || declarationResult != null} onClick={handleSaveDraft}>
                Guardar Borrador
              </Button>
              {step < TOTAL_STEPS ? (
                <Button type="button" disabled={isSaving} onClick={handleNext}>
                  Siguiente →
                </Button>
              ) : (
                <Button
                  type="button"
                  disabled={!isReadyToSubmit || isSubmitting || declarationResult != null}
                  onClick={handleSubmitDeclaration}
                >
                  {isSubmitting ? 'Enviando…' : '✓ Enviar Declaración'}
                </Button>
              )}
            </div>
          </div>
        </CardContent>
      </Card>

      <Card>
        <CardContent className="flex flex-col gap-4">
          <div className="flex items-center justify-between border-b border-border pb-3">
            <h3 className="text-sm font-semibold">Resumen de Declaración</h3>
            <Badge variant="secondary">Borrador</Badge>
          </div>

          <div className="flex flex-col gap-1.5">
            <span className="text-xs font-semibold text-muted-foreground">PROGRESO</span>
            <p className="text-sm">
              Paso {step} de {TOTAL_STEPS} — {stepTitles[step]}
            </p>
            <Progress value={(step / TOTAL_STEPS) * 100} />
            <span className="text-xs text-muted-foreground">{Math.round((step / TOTAL_STEPS) * 100)}% completado</span>
          </div>

          <div className="flex flex-col gap-1.5 border-t border-border pt-3">
            <span className="text-xs font-semibold text-muted-foreground">VALIDACIÓN DEL PASO ACTUAL</span>
            <ChecklistList items={stepChecklist} />
          </div>

          <div className="flex flex-col gap-1.5 border-t border-border pt-3 text-xs">
            <span className="text-xs font-semibold text-muted-foreground">INFORMACIÓN DEL RESIDUO</span>
            <div className="flex justify-between">
              <span className="text-muted-foreground">Nombre</span>
              <span className="font-medium">{state.name || '—'}</span>
            </div>
            <div className="flex justify-between">
              <span className="text-muted-foreground">Tipo</span>
              <span className="font-medium">{isRespelDetected ? 'RESPEL' : '—'}</span>
            </div>
            <div className="flex justify-between">
              <span className="text-muted-foreground">Corrientes</span>
              <span className="font-medium">{hasClassification ? `${state.streamYIds.length + state.streamAIds.length + state.unCodeIds.length} asignadas` : 'Sin seleccionar'}</span>
            </div>
            <div className="flex justify-between">
              <span className="text-muted-foreground">Cantidad</span>
              <span className="font-medium">{state.quantity ? `${state.quantity}` : 'Por ingresar'}</span>
            </div>
            {/* Del viejo grid de resumen del Paso 5 (ver docblock del
                bloque de VALIDACIÓN FINAL en el Paso 3) -- se integra aquí
                porque este panel ya es visible en todos los pasos. */}
            <div className="flex justify-between">
              <span className="text-muted-foreground">Categoría</span>
              <span className="font-medium">{wasteCategories.find((c) => c.id === state.wasteCategoryId)?.name ?? '—'}</span>
            </div>
            <div className="flex justify-between">
              <span className="text-muted-foreground">Sede</span>
              <span className="font-medium">{branches.find((b) => b.id === state.branchId)?.name ?? '—'}</span>
            </div>
            <div className="flex justify-between">
              <span className="text-muted-foreground">Frecuencia</span>
              <span className="font-medium">{generationFrequencies.find((f) => f.id === state.generationFrequencyId)?.name ?? '—'}</span>
            </div>
            <div className="flex justify-between">
              <span className="text-muted-foreground">Archivos</span>
              <span className="font-medium">{photos.length + (sdsFile ? 1 : 0) + additionalDocuments.length} cargados</span>
            </div>
          </div>

          {isRespelDetected && (
            <div className="rounded-lg border border-blue-300 bg-blue-50 p-3 text-xs text-blue-800 dark:bg-blue-950/40 dark:text-blue-300">
              <p className="font-semibold">💡 Residuo RESPEL</p>
              <p>Requiere corrientes Y/A/UN obligatorias y documentos técnicos para cumplimiento normativo.</p>
            </div>
          )}
        </CardContent>
      </Card>
    </div>
  )
}
