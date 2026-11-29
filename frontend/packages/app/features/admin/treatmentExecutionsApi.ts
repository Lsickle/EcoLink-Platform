// ---- Spec 025: registro de tratamientos del gestor (contracts/api.md §1–§9).
// Mismo patrón que `weightDistributionApi.ts`: archivo propio y `apiFetch`
// compartido (RN-181: cookie de sesión + ciclo CSRF).
//
// Errores (api-client.ts): 422 con `code` -> `ApiValidationError`
// (`MIXING_NOT_ALLOWED`, `TREATMENT_NOT_ENABLED`, `LINE_NOT_PENDING`,
// `DIFFERENT_TREATMENT_OR_BRANCH`, `QUANTITY_EXCEEDS_BALANCE` con `lot_uuid` y
// `available_kg` (spec 028), `NOT_EDITABLE`, `EVIDENCE_REQUIRED`, `INVALID_DATES`,
// `ZERO_QUANTITY`, `NO_BALANCE`, `LINE_IN_PROGRESS`); 422 sin código con
// errores por campo; 409 -> `ConflictError` (`EXECUTION_CHANGED`); 404 ->
// `NotFoundError` (404 idéntico fuera del gestor dueño, FR-017).
import { ApiValidationError, ConflictError, ForbiddenError, NotFoundError, apiFetch, apiUrl } from '../../lib/api-client'
import type {
  CancelTreatmentExecutionParams,
  CloseBalanceResult,
  CloseBalanceParams,
  CreateTreatmentExecutionParams,
  FinalizeTreatmentExecutionParams,
  ListTreatmentExecutionsParams,
  ListTreatmentPendingParams,
  TreatmentBalanceClosure,
  TreatmentEvidence,
  TreatmentEvidenceFile,
  TreatmentExecutionDetail,
  TreatmentExecutionFilters,
  TreatmentExecutionPage,
  TreatmentExecutionStatus,
  TreatmentExecutionStatusCode,
  TreatmentExecutionWriteResult,
  TreatmentPendingQueryParams,
  TreatmentPendingPage,
  TreatmentRejection,
  UpdateTreatmentExecutionParams,
} from './treatmentExecutionsTypes'

const BASE = '/api/admin/treatment-executions'

function executionPath(uuid: string, action?: string): string {
  return `${BASE}/${encodeURIComponent(uuid)}${action ? `/${action}` : ''}`
}

function buildQuery(entries: Array<[string, string | number | undefined]>): URLSearchParams {
  const query = new URLSearchParams()
  for (const [key, value] of entries) {
    if (value === undefined || value === '') continue
    query.set(key, String(value).trim())
  }
  return query
}

function withQuery(path: string, query: URLSearchParams, page?: number): string {
  if (page && page > 1) query.set('page', String(page))
  const search = query.toString()
  return search ? `${path}?${search}` : path
}

/** §1: filtros de Pendientes (los vacíos no viajan), en el orden del contrato. */
export function treatmentPendingQuery(filters: TreatmentPendingQueryParams): URLSearchParams {
  return buildQuery([
    ['gestor_organization_id', filters.gestor_organization_id],
    ['branch_id', filters.branch_id],
    ['treatment_id', filters.treatment_id],
    ['generator_organization_id', filters.generator_organization_id],
    ['received_from', filters.received_from],
    ['received_to', filters.received_to],
    ['eligible_branch_id', filters.eligible_branch_id],
    ['available_only', filters.available_only ? 1 : undefined],
    ['per_page', filters.per_page],
  ])
}

/** §2: filtros de la lista de tratamientos. */
export function treatmentExecutionsQuery(filters: TreatmentExecutionFilters): URLSearchParams {
  return buildQuery([
    ['gestor_organization_id', filters.gestor_organization_id],
    ['status', filters.status],
    ['branch_id', filters.branch_id],
    ['treatment_id', filters.treatment_id],
    ['from', filters.from],
    ['to', filters.to],
  ])
}

/** `status` puede llegar como código o como `{code, name}`. */
export function treatmentStatusCodeOf(status: TreatmentExecutionStatus): TreatmentExecutionStatusCode {
  return typeof status === 'string' ? status : status.code
}

// §1 (US1, FR-001, FR-002).
export async function listTreatmentPending(params: ListTreatmentPendingParams = {}): Promise<TreatmentPendingPage> {
  const { page, ...filters } = params
  return apiFetch<TreatmentPendingPage>(withQuery(`${BASE}/pending`, treatmentPendingQuery(filters), page))
}

// §2 (US4, FR-015).
export async function listTreatmentExecutions(params: ListTreatmentExecutionsParams = {}): Promise<TreatmentExecutionPage> {
  const { page, ...filters } = params
  return apiFetch<TreatmentExecutionPage>(withQuery(BASE, treatmentExecutionsQuery(filters), page))
}

type WriteBody = { data: TreatmentExecutionDetail; storage_returns?: TreatmentExecutionWriteResult['storage_returns'] }

/** Spec 027 (contracts §3): `storage_returns` llega junto a `data`; se adjunta al detalle si viene. */
function withReturns(body: WriteBody): TreatmentExecutionWriteResult {
  return body.storage_returns !== undefined ? { ...body.data, storage_returns: body.storage_returns } : body.data
}

// §3 (US2, FR-003): 201 con el detalle. Spec 027: `quantities` y `storage_sources` solo si vienen.
export async function createTreatmentExecution(params: CreateTreatmentExecutionParams): Promise<TreatmentExecutionWriteResult> {
  const payload: Record<string, unknown> = { branch_id: params.branch_id, treatment_id: params.treatment_id, lot_uuids: params.lot_uuids }
  if (params.started_on) payload.started_on = params.started_on
  if (params.quantities && params.quantities.length > 0) payload.quantities = params.quantities
  if (params.storage_sources !== undefined) payload.storage_sources = params.storage_sources
  return withReturns(await apiFetch<WriteBody>(BASE, { method: 'POST', body: JSON.stringify(payload) }))
}

// §4.
export async function getTreatmentExecution(uuid: string): Promise<TreatmentExecutionDetail> {
  const body = await apiFetch<{ data: TreatmentExecutionDetail }>(executionPath(uuid))
  return body.data
}

// §5 (FR-004–FR-006): solo viajan los campos dados.
export async function updateTreatmentExecution(uuid: string, params: UpdateTreatmentExecutionParams): Promise<TreatmentExecutionWriteResult> {
  return withReturns(await apiFetch<WriteBody>(executionPath(uuid), { method: 'PUT', body: JSON.stringify(params) }))
}

// §6 (FR-007): multipart con `file` (PDF/JPG/PNG ≤ 10 MB, máx. 20: 422
// `EVIDENCE_LIMIT`; el servidor revalida) → 201 con el detalle.
export async function uploadTreatmentEvidence(uuid: string, file: File): Promise<TreatmentExecutionDetail> {
  const formData = new FormData()
  formData.append('file', file)
  const body = await apiFetch<{ data: TreatmentExecutionDetail }>(executionPath(uuid, 'evidences'), { method: 'POST', body: formData })
  return body.data
}

// §6: solo en proceso → 200 con el detalle.
export async function deleteTreatmentEvidence(uuid: string, fileUuid: string): Promise<TreatmentExecutionDetail> {
  const body = await apiFetch<{ data: TreatmentExecutionDetail }>(`${executionPath(uuid, 'evidences')}/${encodeURIComponent(fileUuid)}`, { method: 'DELETE' })
  return body.data
}

// §7 (FR-009).
export async function finalizeTreatmentExecution(uuid: string, params: FinalizeTreatmentExecutionParams): Promise<TreatmentExecutionDetail> {
  const body = await apiFetch<{ data: TreatmentExecutionDetail }>(executionPath(uuid, 'finalize'), {
    method: 'POST',
    body: JSON.stringify({ expected_version: params.expected_version, finished_on: params.finished_on }),
  })
  return body.data
}

// §8 (FR-008, RN-199): anular con motivo.
export async function cancelTreatmentExecution(uuid: string, params: CancelTreatmentExecutionParams): Promise<TreatmentExecutionWriteResult> {
  const body = await apiFetch<WriteBody>(executionPath(uuid, 'cancel'), {
    method: 'POST',
    body: JSON.stringify({ expected_version: params.expected_version, reason: params.reason }),
  })
  return withReturns(body)
}

// Spec 028 (contracts §2, Clarification 16 y 17; `.close_balance`): cierre
// de saldo por lote, sin deshacer. Sin `quantity_kg` cierra todo el saldo.
// 422 `DISTRIBUTION_REQUIRED`, `NO_BALANCE`, `LINE_IN_PROGRESS`,
// `NO_TREATMENT_YET`, `QUANTITY_EXCEEDS_BALANCE` (con `lot_uuid`, `available_kg`),
// `CLOSURE_REQUIRES_ADMIN` (con `free_limit_kg`, `closed_kg`), `EVIDENCE_REQUIRED`.
export async function closeTreatmentBalance(params: CloseBalanceParams): Promise<CloseBalanceResult> {
  // Clarification 22: multipart con `evidences[]` (`apiFetch` deja el boundary al navegador).
  const form = new FormData()
  form.append('lot_uuid', params.lot_uuid)
  if (params.quantity_kg !== undefined) form.append('quantity_kg', String(params.quantity_kg))
  form.append('justification', params.justification)
  for (const file of params.evidences ?? []) form.append('evidences[]', file)
  const body = await apiFetch<{ data: CloseBalanceResult }>(`${BASE}/balance-closures`, { method: 'POST', body: form })
  return body.data
}

/** `filename*=UTF-8''…` (RFC 5987) gana sobre `filename="…"` (mismo criterio que `certificateApi.ts`). */
function filenameFromContentDisposition(header: string | null): string | null {
  if (!header) return null
  const extended = /filename\*\s*=\s*(?:UTF-8|utf-8)''([^;]+)/.exec(header)
  if (extended?.[1]) {
    try {
      return decodeURIComponent(extended[1].trim())
    } catch {
      // Codificación inválida: se intenta el `filename` simple.
    }
  }
  const plain = /filename\s*=\s*"([^"]+)"|filename\s*=\s*([^;]+)/.exec(header)
  const value = (plain?.[1] ?? plain?.[2])?.trim()
  return value ? value : null
}

/**
 * Binario sin `apiFetch()`. GET sin efectos: cookie de sesión y `Accept`
 * JSON para que un error llegue como JSON (RN-181, igual que `downloadCertificatePdf`).
 */
async function downloadBinary(path: string, fallbackName: string): Promise<TreatmentEvidenceFile> {
  const response = await fetch(apiUrl(path), {
    credentials: 'include',
    headers: { Accept: 'application/json' },
  })
  if (!response.ok) {
    const body = await response.json().catch(() => null)
    const message: string = body?.message ?? `Error inesperado (${response.status}).`
    if (response.status === 401) throw new Error('Tu sesión expiró. Vuelve a iniciar sesión.')
    if (response.status === 403) throw new ForbiddenError(message)
    if (response.status === 404) throw new NotFoundError(message)
    throw new Error(message)
  }
  return {
    blob: await response.blob(),
    filename: filenameFromContentDisposition(response.headers.get('Content-Disposition')) ?? fallbackName,
  }
}

// §6 GET (también el staff, Clarification 10).
export function downloadTreatmentEvidence(uuid: string, evidence: Pick<TreatmentEvidence, 'uuid' | 'name'>): Promise<TreatmentEvidenceFile> {
  return downloadBinary(`${executionPath(uuid, 'evidences')}/${encodeURIComponent(evidence.uuid)}`, evidence.name)
}

// Spec 028 (Clarification 22): cierres de saldo del lote, con sus evidencias
// (gestor dueño y staff; 403 sin `treatments.executions.read`, 404 idéntico).
export async function listLotBalanceClosures(lotUuid: string): Promise<TreatmentBalanceClosure[]> {
  const body = await apiFetch<{ data: TreatmentBalanceClosure[] }>(`${BASE}/lots/${encodeURIComponent(lotUuid)}/balance-closures`)
  return body.data ?? []
}

// Spec 028 (Clarification 22): descarga de una evidencia de un cierre.
export function downloadBalanceClosureEvidence(closureUuid: string, evidence: { uuid: string; name: string }): Promise<TreatmentEvidenceFile> {
  return downloadBinary(`${BASE}/balance-closures/${encodeURIComponent(closureUuid)}/evidences/${encodeURIComponent(evidence.uuid)}`, evidence.name)
}

/** Errores por campo (`errors[campo]` -> primer mensaje). Vacío si no es un 422. */
export function treatmentFieldErrorsOf(error: unknown): Record<string, string> {
  if (!(error instanceof ApiValidationError)) return {}
  const fields: Record<string, string> = {}
  for (const [field, messages] of Object.entries(error.errors)) {
    if (messages?.[0]) fields[field] = messages[0]
  }
  return fields
}

function kgOf(value: unknown): string | null {
  return typeof value === 'string' || typeof value === 'number' ? String(value) : null
}

/** 409/422 con `code` -> forma única para las pantallas; `null` si no trae código. */
export function treatmentRejectionOf(error: unknown): TreatmentRejection | null {
  if (error instanceof ApiValidationError) {
    const code = error.body?.code
    if (typeof code !== 'string' || code === '') return null
    const lotUuid = error.body?.lot_uuid
    const available = kgOf(error.body?.available_kg)
    const balance = kgOf(error.body?.balance_kg) ?? available
    const fieldErrors = treatmentFieldErrorsOf(error)
    return {
      status: 422,
      code,
      message: Object.values(error.errors)[0]?.[0] ?? error.message,
      ...(typeof lotUuid === 'string' && lotUuid !== '' ? { lot_uuid: lotUuid } : {}),
      ...(available !== null ? { available_kg: available } : {}),
      ...(balance !== null ? { balance_kg: balance } : {}),
      ...(kgOf(error.body?.free_limit_kg) !== null ? { free_limit_kg: kgOf(error.body?.free_limit_kg)! } : {}),
      ...(kgOf(error.body?.closed_kg) !== null ? { closed_kg: kgOf(error.body?.closed_kg)! } : {}),
      ...(Array.isArray(error.body?.placements) ? { placements: error.body.placements as TreatmentRejection['placements'] } : {}),
      ...(Array.isArray(error.body?.lots) ? { lots: error.body.lots as TreatmentRejection['lots'] } : {}),
      ...(kgOf(error.body?.increase_kg) !== null ? { increase_kg: kgOf(error.body?.increase_kg)! } : {}),
      ...(kgOf(error.body?.excess_kg) !== null ? { excess_kg: kgOf(error.body?.excess_kg)! } : {}),
      ...(Object.keys(fieldErrors).length > 0 ? { field_errors: fieldErrors } : {}),
    }
  }
  if (error instanceof ConflictError) {
    const code = error.code
    if (!code) return null
    return { status: 409, code, message: error.message }
  }
  return null
}
