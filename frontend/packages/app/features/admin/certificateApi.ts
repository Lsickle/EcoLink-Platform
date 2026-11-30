// ---- Spec 021: certificados (contracts/api.md §1–§8).
// Mismo patrón que `weightDistributionApi.ts`: archivo propio y `apiFetch`
// compartido (RN-181: cookie de sesión + ciclo CSRF).
//
// T019 (US1): `getCertificate`, `saveCertificateDraft`, `issueCertificate`,
// `certificateRejectionOf`, `certificateItemErrorsOf`.
// T028 (US2, adelantado contra el contrato): bandeja, entrega por el
// Subgestor, revocación (§7, US3), PDF y certificado del tercero (§8, US5).
//
// Errores (api-client.ts): 422 con `code` -> `ApiValidationError`
// (`NOT_DRAFT`, `UNKNOWN_ITEM`, `INCOMPLETE_DATES` con `items`,
// `TREATMENT_PENDING` con `pending` (spec 025) y `missing` por lote (spec 028),
// `INVALID_SIGNATURE`, `INVALID_DELIVERY_STATE`, `NOT_ISSUED`; spec 029:
// `SLOT_ALREADY_SIGNED`, `SOURCES_NOT_CONFIRMED`; ya no existe `EXPIRED`);
// 422 sin código con `errors["items.N.campo"]`; 409 -> `ConflictError`
// (`CERTIFICATE_CHANGED`); 403 -> `ForbiddenError`; 404 -> `NotFoundError`;
// 429 -> `RateLimitError`.
import {
  ApiValidationError,
  ConflictError,
  ForbiddenError,
  NotFoundError,
  RateLimitError,
  apiFetch,
  apiUrl,
} from '../../lib/api-client'
import type {
  CertificateDetail,
  CertificateSignatureSlot,
  CertificateFile,
  CertificateFilterOptions,
  CertificateInboxPage,
  CertificateItemErrors,
  CertificateLotNeed,
  CertificateNoteParams,
  CertificatePendingTreatment,
  CertificateRejection,
  EnableCertificateParams,
  IssueCertificateParams,
  ListCertificatesParams,
  RevokeCertificateParams,
  SaveCertificateDraftParams,
  ThirdPartyCertificate,
  UploadThirdPartyCertificateParams,
} from './certificateTypes'

const BASE = '/api/admin/certificates'

const ITEM_ERROR_PATTERN = /^items\.(\d+)\.(.+)$/

const DEFAULT_RETRY_AFTER_SECONDS = 60

function certificatePath(uuid: string, action?: string): string {
  return `${BASE}/${encodeURIComponent(uuid)}${action ? `/${action}` : ''}`
}

async function postAction(uuid: string, action: string, payload: Record<string, unknown>): Promise<CertificateDetail> {
  const body = await apiFetch<{ data: CertificateDetail }>(certificatePath(uuid, action), {
    method: 'POST',
    body: JSON.stringify(payload),
  })
  return body.data
}

// ---- T019 (US1) -------------------------------------------------------------

// §2.
export async function getCertificate(uuid: string): Promise<CertificateDetail> {
  const body = await apiFetch<{ data: CertificateDetail }>(certificatePath(uuid))
  return body.data
}

// §3: guarda el borrador (método de disposición y fechas de tratamiento por ítem).
export async function saveCertificateDraft(uuid: string, params: SaveCertificateDraftParams): Promise<CertificateDetail> {
  const body = await apiFetch<{ data: CertificateDetail }>(certificatePath(uuid), {
    method: 'PUT',
    body: JSON.stringify({ expected_version: params.expected_version, items: params.items }),
  })
  return body.data
}

// §4 (FR-007–FR-010): firma y emite. Devuelve el detalle ISSUED con número,
// fechas y `delivery_status`.
export function issueCertificate(uuid: string, params: IssueCertificateParams): Promise<CertificateDetail> {
  // Spec 029 (contracts §1, Clarification 15): firma una casilla con el trazo;
  // el nombre y el documento los pone el servidor. La tercera emite.
  return postAction(uuid, 'issue', {
    expected_version: params.expected_version,
    slot: params.slot,
    signature: params.signature,
    ...(params.content_hash ? { content_hash: params.content_hash } : {}),
  })
}

/** `errors["items.N.campo"]` -> `{ N: { campo: primer mensaje } }`. Vacío si no es un 422. */
export function certificateItemErrorsOf(error: unknown): CertificateItemErrors {
  if (!(error instanceof ApiValidationError)) return {}
  const itemErrors: CertificateItemErrors = {}
  for (const [field, messages] of Object.entries(error.errors)) {
    const match = ITEM_ERROR_PATTERN.exec(field)
    if (!match || !messages?.[0]) continue
    const index = Number(match[1])
    itemErrors[index] = { ...itemErrors[index], [match[2] as string]: messages[0] }
  }
  return itemErrors
}

/** `INCOMPLETE_DATES`: el contrato dice "lista de ítems"; se aceptan ids o `{id}`. */
function incompleteItemsOf(raw: unknown): number[] | null {
  if (!Array.isArray(raw)) return null
  const ids: number[] = []
  for (const entry of raw) {
    if (typeof entry === 'number') ids.push(entry)
    else if (entry && typeof entry === 'object' && typeof (entry as { id?: unknown }).id === 'number') {
      ids.push((entry as { id: number }).id)
    }
  }
  return ids
}

// 409/422 con `code` -> forma única para las pantallas (T020/T021, T029,
// T034). `null` si no es un rechazo con código (la validación por ítem sin
// código se lee con `certificateItemErrorsOf`).
export function certificateRejectionOf(error: unknown): CertificateRejection | null {
  if (error instanceof ApiValidationError) {
    const code = error.body?.code
    if (typeof code !== 'string' || code === '') return null
    const incompleteItems = code === 'INCOMPLETE_DATES' ? incompleteItemsOf(error.body?.items) : null
    const itemErrors = certificateItemErrorsOf(error)
    // Spec 025 (FR-011, contracts §10): residuos sin tratar con su saldo.
    const pending = code === 'TREATMENT_PENDING' ? (Array.isArray(error.body?.pending) ? (error.body.pending as CertificatePendingTreatment[]) : []) : null
    // Spec 028 (FR-008, contracts §3): lotes sin disponible suficiente.
    const missing = code === 'TREATMENT_PENDING' ? (Array.isArray(error.body?.missing) ? (error.body.missing as CertificateLotNeed[]) : []) : null
    const slots = slotsOf(error.body?.slots)
    return {
      status: 422,
      code,
      message: Object.values(error.errors)[0]?.[0] ?? error.message,
      ...(slots ? { slots } : {}),
      ...(incompleteItems ? { incomplete_items: incompleteItems } : {}),
      ...(pending ? { pending } : {}),
      ...(missing ? { missing } : {}),
      ...(Object.keys(itemErrors).length > 0 ? { item_errors: itemErrors } : {}),
    }
  }
  if (error instanceof ConflictError) {
    const code = error.code
    if (!code) return null
    const slots = slotsOf(error.body?.slots)
    return { status: 409, code, message: error.message, ...(slots ? { slots } : {}) }
  }
  return null
}

/** Spec 029: casillas de `SIGNED_CONTENT_CHANGED` / `SIGNATURE_TRACE_INVALID`. */
function slotsOf(value: unknown): CertificateSignatureSlot[] | null {
  if (!Array.isArray(value)) return null
  return value.filter((slot): slot is CertificateSignatureSlot => slot === 'OPERATIONS' || slot === 'PLANT_DIRECTION' || slot === 'LOGISTICS')
}

// ---- T028 (US2): bandeja, entrega y PDF -------------------------------------

// §1: una pestaña por llamada (sin `tab`, la primera de la unión de
// perspectivas); las llaves de `meta.counts` son las pestañas visibles.
// Filtros vacíos no viajan.
export async function listCertificates(params: ListCertificatesParams): Promise<CertificateInboxPage> {
  const search = new URLSearchParams()
  for (const [key, value] of Object.entries(params)) {
    // Spec 028: `ready_to_issue` viaja como 1 y solo si es true.
    if (value === undefined || value === null || value === '' || value === false) continue
    search.set(key, value === true ? '1' : String(value))
  }
  return apiFetch<CertificateInboxPage>(`${BASE}?${search.toString()}`)
}

// §1b: opciones de los filtros (generadores, sedes y residuos visibles). Se
// acepta con o sin envoltorio `data` (el precedente `conciliations/filters`
// lo trae; el contrato muestra el objeto plano).
export async function getCertificateFilters(): Promise<CertificateFilterOptions> {
  const body = await apiFetch<{ data?: CertificateFilterOptions } & Partial<CertificateFilterOptions>>(`${BASE}/filters`)
  const options = (body.data ?? body) as Partial<CertificateFilterOptions>
  return { generators: options.generators ?? [], branches: options.branches ?? [], wastes: options.wastes ?? [] }
}

// §6 (FR-012): Subgestor -> AVAILABLE.
export function enableCertificate(uuid: string, params: EnableCertificateParams): Promise<CertificateDetail> {
  return postAction(uuid, 'enable', { expected_version: params.expected_version })
}

// §6 (FR-013): Subgestor -> RETAINED, nota obligatoria.
export function retainCertificate(uuid: string, params: CertificateNoteParams): Promise<CertificateDetail> {
  return postAction(uuid, 'retain', { expected_version: params.expected_version, note: params.note })
}

// §6 (FR-014): Subgestor -> CORRECTION_REQUESTED, nota obligatoria.
export function requestCertificateCorrection(uuid: string, params: CertificateNoteParams): Promise<CertificateDetail> {
  return postAction(uuid, 'request-correction', { expected_version: params.expected_version, note: params.note })
}

// §6 (FR-015): el gestor responde -> PENDING_ENABLEMENT.
export function answerCertificateCorrection(uuid: string, params: CertificateNoteParams): Promise<CertificateDetail> {
  return postAction(uuid, 'answer-correction', { expected_version: params.expected_version, note: params.note })
}

// §7 (US3, FR-020/FR-021): revoca con motivo; el detalle REVOKED trae
// `replaced_by` (el borrador nuevo) o null si la solicitud aún no está lista.
export function revokeCertificate(uuid: string, params: RevokeCertificateParams): Promise<CertificateDetail> {
  return postAction(uuid, 'revoke', { expected_version: params.expected_version, reason: params.reason })
}

/** `filename*=UTF-8''…` (RFC 5987) gana sobre `filename="…"`. Igual que en `weightDistributionApi.ts`. */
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

// El binario no pasa por `apiFetch()` (siempre hace `response.json()`). GET
// sin CSRF: solo la cookie de sesión y `Accept: application/json` para que un
// error llegue como JSON (mismo criterio que `downloadFile()`, RN-181). El
// backend registra la descarga (FR-019).
async function downloadBinary(path: string, fallbackName: string): Promise<CertificateFile> {
  const response = await fetch(apiUrl(path), {
    credentials: 'include',
    headers: { Accept: 'application/json' },
  })

  if (!response.ok) {
    const body = await response.json().catch(() => null)
    const message: string = body?.message ?? `Error inesperado (${response.status}).`
    if (response.status === 401) throw new Error('Tu sesión expiró. Vuelve a iniciar sesión.')
    if (response.status === 403) throw new ForbiddenError(body?.message ?? 'No tiene permiso para realizar esta acción.')
    if (response.status === 404) throw new NotFoundError(message)
    if (response.status === 429) {
      const retryAfter = Number.parseInt(response.headers.get('Retry-After') ?? '', 10)
      throw new RateLimitError(Number.isFinite(retryAfter) ? retryAfter : DEFAULT_RETRY_AFTER_SECONDS)
    }
    throw new Error(message)
  }

  return {
    blob: await response.blob(),
    filename: filenameFromContentDisposition(response.headers.get('Content-Disposition')) ?? fallbackName,
  }
}

// §5: PDF emitido (`CER-2026-000001.pdf`).
export function downloadCertificatePdf(uuid: string): Promise<CertificateFile> {
  return downloadBinary(certificatePath(uuid, 'pdf'), `certificado-${uuid}.pdf`)
}

// ---- T028 (US5, §8): certificado del tercero --------------------------------

function thirdPartyPath(serviceRequestUuid: string): string {
  return `/api/admin/service-requests/${encodeURIComponent(serviceRequestUuid)}/third-party-certificates`
}

// §8: versiones por gestor externo de una solicitud.
export async function listThirdPartyCertificates(serviceRequestUuid: string): Promise<ThirdPartyCertificate[]> {
  const body = await apiFetch<{ data: ThirdPartyCertificate[] }>(thirdPartyPath(serviceRequestUuid))
  return body.data
}

// §8 (FR-026/FR-027): multipart; `apiFetch` detecta `FormData` y deja que el
// navegador ponga el boundary. `replacement_reason` solo si viene (al
// reemplazar; si falta, 422 `REASON_REQUIRED`).
export async function uploadThirdPartyCertificate(
  serviceRequestUuid: string,
  params: UploadThirdPartyCertificateParams
): Promise<ThirdPartyCertificate> {
  const formData = new FormData()
  formData.append('external_gestor_organization_id', String(params.external_gestor_organization_id))
  formData.append('file', params.file)
  formData.append('external_certificate_number', params.external_certificate_number)
  formData.append('external_issued_on', params.external_issued_on)
  formData.append('external_gestor_name', params.external_gestor_name)
  if (params.replacement_reason !== undefined && params.replacement_reason !== '') {
    formData.append('replacement_reason', params.replacement_reason)
  }
  const body = await apiFetch<{ data: ThirdPartyCertificate }>(thirdPartyPath(serviceRequestUuid), {
    method: 'POST',
    body: formData,
  })
  return body.data
}

// §8: descarga (registrada por el backend).
export function downloadThirdPartyCertificate(uuid: string): Promise<CertificateFile> {
  return downloadBinary(
    `/api/admin/third-party-certificates/${encodeURIComponent(uuid)}/file`,
    `certificado-tercero-${uuid}.pdf`
  )
}
