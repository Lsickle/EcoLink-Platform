// Spec 025 (T012/T013/T019): rutas, filtros de URL, selección y validación
// local de los tratamientos. Sin 'use client': las páginas (server
// components) leen aquí los filtros de la URL.
import {
  type TreatmentLotFields,
  TREATMENT_EXECUTION_STATUSES,
  TREATMENT_EXECUTION_STATUS_LABEL,
  type TreatmentExecutionFilters,
  type TreatmentExecutionStatusCode,
  type TreatmentPendingFilters,
  type TreatmentPendingLine,
} from 'app/features/admin/treatmentExecutionsTypes'
import { parseDecimalInput, toNumber } from '../unload-receptions/receptionFormat'

export const TREATMENTS_PENDING_PATH = '/admin/treatments/pending'
export const TREATMENT_EXECUTIONS_PATH = '/admin/treatments/executions'

export function treatmentExecutionHref(uuid: string): string {
  return `${TREATMENT_EXECUTIONS_PATH}/${encodeURIComponent(uuid)}`
}

export function serviceRequestHref(id: number): string {
  return `/admin/service-requests/${encodeURIComponent(String(id))}`
}

export const LINK_CLASS = 'font-medium text-blue-700 underline-offset-4 hover:underline dark:text-blue-400'

export const TREATMENT_STATUS_BADGE: Record<TreatmentExecutionStatusCode, 'default' | 'secondary' | 'destructive' | 'outline'> = {
  PENDING: 'outline',
  IN_PROGRESS: 'secondary',
  FINALIZED: 'default',
  CANCELLED: 'destructive',
}

export function treatmentStatusLabel(code: TreatmentExecutionStatusCode, name?: string | null): string {
  return name || TREATMENT_EXECUTION_STATUS_LABEL[code] || code
}

// ---- Filtros de la URL ------------------------------------------------------

type RawSearchParams = Record<string, string | string[] | undefined>

const DATE_PATTERN = /^\d{4}-\d{2}-\d{2}$/

function single(value: string | string[] | undefined): string | undefined {
  const raw = Array.isArray(value) ? value[0] : value
  const trimmed = raw?.trim()
  return trimmed ? trimmed : undefined
}

function positiveInt(value: string | undefined): number | undefined {
  if (!value || !/^\d{1,9}$/.test(value)) return undefined
  const parsed = Number(value)
  return parsed > 0 ? parsed : undefined
}

function date(value: string | undefined): string | undefined {
  return value && DATE_PATTERN.test(value) ? value : undefined
}

function compact<T extends object>(value: T): T {
  const next = { ...value }
  for (const key of Object.keys(next) as Array<keyof T>) {
    if (next[key] === undefined) delete next[key]
  }
  return next
}

export type UrlState<F> = { filters: F; page: number }

/** §1: `?branch_id=&treatment_id=&generator_organization_id=&received_from=&received_to=&page=`. */
export function treatmentPendingUrlState(searchParams: RawSearchParams): UrlState<TreatmentPendingFilters> {
  return {
    filters: compact({
      gestor_organization_id: positiveInt(single(searchParams.gestor_organization_id)),
      branch_id: positiveInt(single(searchParams.branch_id)),
      treatment_id: positiveInt(single(searchParams.treatment_id)),
      generator_organization_id: positiveInt(single(searchParams.generator_organization_id)),
      received_from: date(single(searchParams.received_from)),
      received_to: date(single(searchParams.received_to)),
    }),
    page: positiveInt(single(searchParams.page)) ?? 1,
  }
}

/** §2: `?status=&branch_id=&treatment_id=&from=&to=&page=`. */
export function treatmentExecutionsUrlState(searchParams: RawSearchParams): UrlState<TreatmentExecutionFilters> {
  const status = single(searchParams.status)
  return {
    filters: compact({
      gestor_organization_id: positiveInt(single(searchParams.gestor_organization_id)),
      status: TREATMENT_EXECUTION_STATUSES.includes(status as TreatmentExecutionStatusCode) ? (status as TreatmentExecutionStatusCode) : undefined,
      branch_id: positiveInt(single(searchParams.branch_id)),
      treatment_id: positiveInt(single(searchParams.treatment_id)),
      from: date(single(searchParams.from)),
      to: date(single(searchParams.to)),
    }),
    page: positiveInt(single(searchParams.page)) ?? 1,
  }
}

function urlWith(path: string, entries: Array<[string, string | number | undefined]>, page: number): string {
  const query = new URLSearchParams()
  for (const [key, value] of entries) if (value !== undefined && value !== '') query.set(key, String(value))
  if (page > 1) query.set('page', String(page))
  const search = query.toString()
  return search ? `${path}?${search}` : path
}

export function treatmentPendingUrl(filters: TreatmentPendingFilters, page = 1): string {
  return urlWith(
    TREATMENTS_PENDING_PATH,
    [
      ['gestor_organization_id', filters.gestor_organization_id],
      ['branch_id', filters.branch_id],
      ['treatment_id', filters.treatment_id],
      ['generator_organization_id', filters.generator_organization_id],
      ['received_from', filters.received_from],
      ['received_to', filters.received_to],
    ],
    page
  )
}

export function treatmentExecutionsUrl(filters: TreatmentExecutionFilters, page = 1): string {
  return urlWith(
    TREATMENT_EXECUTIONS_PATH,
    [
      ['gestor_organization_id', filters.gestor_organization_id],
      ['status', filters.status],
      ['branch_id', filters.branch_id],
      ['treatment_id', filters.treatment_id],
      ['from', filters.from],
      ['to', filters.to],
    ],
    page
  )
}

// ---- Selección (FR-003, Clarification 11) ------------------------------------

export const MIXED_SELECTION_MESSAGE =
  'Un tratamiento solo agrupa residuos del mismo tratamiento. Quite la selección actual para elegir residuos de otro tratamiento.'

export const NO_COMMON_BRANCH_MESSAGE = 'Los residuos marcados no tienen una sede en común con este tratamiento habilitado.'

export const CLOSE_BALANCE_NEEDS_TREATMENT = 'Para cerrar el saldo, el residuo debe tener al menos un tratamiento finalizado.'

/** Spec 028 (Clarification 17): Por residuo exige la distribución confirmada para cerrar saldo. */
export const CLOSE_BALANCE_NEEDS_DISTRIBUTION = 'Para cerrar el saldo de un residuo Por residuo, primero se confirma la distribución de pesos.'

// ---- Lotes recibidos (spec 028, contracts §2) --------------------------------

type LotLike = Pick<TreatmentLotFields, 'kind' | 'name' | 'waste' | 'generator' | 'generators_count' | 'wastes_count' | 'service_request'>

/** Nombre del agrupado, o del residuo si es Por residuo. */
export function lotName(lot: Pick<TreatmentLotFields, 'name' | 'waste'>): string {
  return lot.name ?? lot.waste?.name ?? (lot.waste ? `Residuo ${lot.waste.id}` : 'Residuo sin nombre')
}

export function isGroupedLot(lot: Pick<TreatmentLotFields, 'kind'>): boolean {
  return lot.kind === 'GROUPED'
}

function plural(count: number, one: string, many: string): string {
  return `${count.toLocaleString('es-CO')} ${count === 1 ? one : many}`
}

/** Agrupado: "3 generadores"; Por residuo: el generador. */
export function lotGeneratorLabel(lot: LotLike): string {
  if (isGroupedLot(lot)) return lot.generators_count === null ? 'Varios generadores' : plural(lot.generators_count, 'generador', 'generadores')
  return lot.generator?.name ?? '—'
}

/** Agrupado: "3 residuos"; Por residuo: null. */
export function lotWastesLabel(lot: LotLike): string | null {
  if (!isGroupedLot(lot) || lot.wastes_count === null) return null
  return plural(lot.wastes_count, 'residuo', 'residuos')
}

/** Para avisos y diálogos: "Aceite usado de Generador Andes" o el nombre del agrupado. */
export function lotDescription(lot: LotLike): string {
  if (isGroupedLot(lot)) return lotName(lot)
  return `${lotName(lot)} de ${lot.generator?.name ?? 'el generador'}`
}

/** Mismo tratamiento del catálogo que lo ya seleccionado (la sede de recepción puede ser otra). */
export function isCompatibleLine(line: Pick<TreatmentPendingLine, 'treatment'>, selected: Array<Pick<TreatmentPendingLine, 'treatment'>>): boolean {
  const first = selected[0]
  if (!first) return true
  return first.treatment.id === line.treatment.id
}

/** Sedes elegibles comunes a todas las líneas (intersección, en el orden de la primera). */
export function commonEligibleBranches(lines: Array<Pick<TreatmentPendingLine, 'eligible_branches'>>): Array<{ id: number; name: string | null }> {
  const [first, ...rest] = lines
  if (!first) return []
  return (first.eligible_branches ?? []).filter((branch) => rest.every((line) => (line.eligible_branches ?? []).some((other) => other.id === branch.id)))
}

// ---- Cantidades (FR-005) ----------------------------------------------------

export const QUANTITY_EXCEEDS_MESSAGE = 'Supera el saldo disponible del residuo.'
export const QUANTITY_NEGATIVE_MESSAGE = 'La cantidad no puede ser negativa.'

/** Cantidad tratada escrita (es-CO) contra el saldo: mensaje de error o null. */
export function quantityError(raw: string, balanceKg: string | number | null | undefined): string | null {
  if (raw.trim() === '') return null
  const value = parseDecimalInput(raw)
  if (value === null) return 'Escriba un número válido, por ejemplo 1250,5.'
  if (value < 0) return QUANTITY_NEGATIVE_MESSAGE
  const balance = toNumber(balanceKg)
  if (balance !== null && value > balance + 1e-9) return QUANTITY_EXCEEDS_MESSAGE
  return null
}

/** `YYYY-MM-DD` del ISO del servidor, en Bogotá. */
export function isoDateInBogota(value: string | null | undefined): string | null {
  if (!value) return null
  if (DATE_PATTERN.test(value)) return value
  const parsed = new Date(value)
  if (Number.isNaN(parsed.getTime())) return null
  return new Intl.DateTimeFormat('en-CA', { year: 'numeric', month: '2-digit', day: '2-digit', timeZone: 'America/Bogota' }).format(parsed)
}

// ---- Evidencias (FR-007, contracts §6) ----------------------------------------

export const EVIDENCE_ACCEPT = 'application/pdf,image/jpeg,image/png'
export const EVIDENCE_MAX_BYTES = 10 * 1024 * 1024

export function evidenceFileError(file: File): string | null {
  if (!['application/pdf', 'image/jpeg', 'image/png'].includes(file.type)) return 'La evidencia debe ser un PDF o una imagen JPG o PNG.'
  if (file.size > EVIDENCE_MAX_BYTES) return 'La evidencia supera el tamaño máximo de 10 MB.'
  return null
}

/** Motivo / justificación (data-model §2 y §6: varchar(500)). */
export const REASON_MAX = 500
/** data-model §2: `method_applied` varchar(200). */
export const METHOD_MAX = 200
/** data-model §4: `description` y `destination` varchar(300). */
export const OUTPUT_TEXT_MAX = 300
