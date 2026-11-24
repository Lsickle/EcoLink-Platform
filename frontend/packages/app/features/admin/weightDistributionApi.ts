// ---- Spec 020: distribución de pesos de descargue (contracts/api.md §2–§4).
// Mismo patrón que `conciliationApi.ts`: archivo propio y `apiFetch`
// compartido (RN-181: cookie de sesión + ciclo CSRF).
//
// §4b (T056): `annulWeightDistribution` (FR-025).
//
// Errores (api-client.ts): 422 con `code` -> `ApiValidationError`
// (`GROUPS_UNBALANCED` con `groups`, `CONFIRMED_IMMUTABLE`, `UNKNOWN_CELL`,
// `MISSING_CELL`); 422 sin código con `errors["cells.<llave>"]` (FR-007);
// 409 -> `ConflictError` (`DISTRIBUTION_CHANGED`, FR-012); 404 ->
// `NotFoundError`. `weightDistributionRejectionOf()` normaliza 409/422 con
// código y `weightDistributionCellErrorsOf()` los errores por celda.
import { ApiValidationError, ConflictError, ForbiddenError, NotFoundError, apiFetch, apiUrl } from '../../lib/api-client'
import type {
  AnnulWeightDistributionParams,
  ConfirmWeightDistributionParams,
  WeightDistributionImportError,
  WeightDistributionImportRef,
  WeightDistributionImportRejection,
  WeightDistributionImportResult,
  WeightDistributionInboxPage,
  WeightDistributionTab,
  WeightDistributionTemplateFile,
  SaveWeightDistributionDraftParams,
  WeightDistributionCellKey,
  WeightDistributionDetail,
  WeightDistributionRejection,
  WeightDistributionUnbalancedGroup,
} from './weightDistributionTypes'

const BASE = '/api/admin/weight-distributions'

const CELL_ERROR_PREFIX = 'cells.'

/** contracts §2: llave de celda `{group_id}:{waste_id}:{branch_id}`. */
export function distributionCellKey(groupId: number, wasteId: number, branchId: number): WeightDistributionCellKey {
  return `${groupId}:${wasteId}:${branchId}`
}

// §2 (US1).
export async function getWeightDistribution(uuid: string): Promise<WeightDistributionDetail> {
  const body = await apiFetch<{ data: WeightDistributionDetail }>(`${BASE}/${encodeURIComponent(uuid)}`)
  return body.data
}

// §3 (FR-008): guarda el borrador aunque algún grupo no cuadre. Reemplazo
// completo: `cells` lleva todas las celdas habilitadas.
export async function saveWeightDistributionDraft(
  uuid: string,
  params: SaveWeightDistributionDraftParams
): Promise<WeightDistributionDetail> {
  const body = await apiFetch<{ data: WeightDistributionDetail }>(`${BASE}/${encodeURIComponent(uuid)}`, {
    method: 'PUT',
    body: JSON.stringify({ expected_version: params.expected_version, cells: params.cells }),
  })
  return body.data
}

// §4 (FR-009): confirma si cada grupo suma su base al gramo.
export async function confirmWeightDistribution(
  uuid: string,
  params: ConfirmWeightDistributionParams
): Promise<WeightDistributionDetail> {
  const body = await apiFetch<{ data: WeightDistributionDetail }>(`${BASE}/${encodeURIComponent(uuid)}/confirm`, {
    method: 'POST',
    body: JSON.stringify({ expected_version: params.expected_version }),
  })
  return body.data
}

// §4b (T056, US5, FR-025, Clarification 21): anula una CONFIRMED con motivo
// (1–2000). Devuelve la anulada (`ANNULLED`, `replaced_by_uuid` null hasta
// que corra la preparación de la nueva). 409 `DISTRIBUTION_CHANGED`; 422
// `NOT_CONFIRMED`, `ALREADY_ANNULLED`, `CERTIFIED` (reservado) o validación
// del motivo; 429 -> `RateLimitError`.
export async function annulWeightDistribution(
  uuid: string,
  params: AnnulWeightDistributionParams
): Promise<WeightDistributionDetail> {
  const body = await apiFetch<{ data: WeightDistributionDetail }>(`${BASE}/${encodeURIComponent(uuid)}/annul`, {
    method: 'POST',
    body: JSON.stringify({ expected_version: params.expected_version, reason: params.reason }),
  })
  return body.data
}

/** `errors["cells.<llave>"]` -> `{ <llave>: primer mensaje }`. Vacío si no es un 422. */
export function weightDistributionCellErrorsOf(error: unknown): Record<WeightDistributionCellKey, string> {
  if (!(error instanceof ApiValidationError)) return {}
  const cellErrors: Record<WeightDistributionCellKey, string> = {}
  for (const [field, messages] of Object.entries(error.errors)) {
    if (field.startsWith(CELL_ERROR_PREFIX) && messages?.[0]) {
      cellErrors[field.slice(CELL_ERROR_PREFIX.length)] = messages[0]
    }
  }
  return cellErrors
}

// 409/422 con `code` -> forma única para la pantalla (T020). `null` si no es
// un rechazo con código (p. ej. la validación por celda sin código).
export function weightDistributionRejectionOf(error: unknown): WeightDistributionRejection | null {
  if (error instanceof ApiValidationError) {
    const code = error.body?.code
    if (typeof code !== 'string') return null
    const groups = error.body?.groups
    const cellErrors = weightDistributionCellErrorsOf(error)
    return {
      status: 422,
      code,
      message: Object.values(error.errors)[0]?.[0] ?? error.message,
      ...(Array.isArray(groups) ? { groups: groups as WeightDistributionUnbalancedGroup[] } : {}),
      ...(Object.keys(cellErrors).length > 0 ? { cell_errors: cellErrors } : {}),
    }
  }
  if (error instanceof ConflictError) {
    const code = error.code
    if (!code) return null
    return { status: 409, code, message: error.message }
  }
  return null
}

// ---- US2 (T034, contracts §5–§6): plantilla de Excel ----------------------

/** `filename*=UTF-8''…` (RFC 5987) gana sobre `filename="…"`. */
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

// §5: el binario no pasa por `apiFetch()` (siempre hace `response.json()`).
// Es un GET sin efectos: solo la cookie de sesión y `Accept: application/json`
// para que un error llegue como JSON (mismo criterio que `downloadFile()` en
// `api.ts`, RN-181). Requiere `manage` y solo sirve en DRAFT.
export async function downloadWeightDistributionTemplate(uuid: string): Promise<WeightDistributionTemplateFile> {
  const response = await fetch(apiUrl(`${BASE}/${encodeURIComponent(uuid)}/template`), {
    credentials: 'include',
    headers: { Accept: 'application/json' },
  })

  if (!response.ok) {
    const body = await response.json().catch(() => null)
    const message: string = body?.message ?? `Error inesperado (${response.status}).`
    if (response.status === 401) throw new Error('Tu sesión expiró. Vuelve a iniciar sesión.')
    if (response.status === 403) throw new ForbiddenError(body?.message ?? 'No tiene permiso para realizar esta acción.')
    if (response.status === 404) throw new NotFoundError(message)
    if (response.status === 422) throw new ApiValidationError(message, body?.errors ?? {}, body ?? null)
    throw new Error(message)
  }

  return {
    blob: await response.blob(),
    filename: filenameFromContentDisposition(response.headers.get('Content-Disposition')) ?? `distribucion-${uuid}.xlsx`,
  }
}

// §6 (FR-014/FR-015): multipart con `file`; `apiFetch` detecta `FormData` y
// deja que el navegador ponga el boundary. Si se acepta, el borrador quedó
// reemplazado por completo; si no, no cambió.
export async function importWeightDistribution(uuid: string, file: File): Promise<WeightDistributionImportResult> {
  const formData = new FormData()
  formData.append('file', file)
  const body = await apiFetch<{ data: WeightDistributionImportResult }>(`${BASE}/${encodeURIComponent(uuid)}/import`, {
    method: 'POST',
    body: formData,
  })
  return body.data
}

/**
 * §6 422 con código -> forma única para el panel. En `IMPORT_REJECTED`,
 * `errors` es la lista de errores ubicados (no el mapa campo -> mensajes de
 * Laravel), así que se lee del cuerpo. `null` si no es un 422 con código.
 */
export function weightDistributionImportRejectionOf(error: unknown): WeightDistributionImportRejection | null {
  if (!(error instanceof ApiValidationError)) return null
  const code = error.body?.code
  if (typeof code !== 'string') return null
  const rawErrors = error.body?.errors
  const importRef = error.body?.import
  return {
    code,
    message: error.message,
    ...(importRef && typeof importRef === 'object' ? { import: importRef as WeightDistributionImportRef } : {}),
    errors: Array.isArray(rawErrors) ? (rawErrors as WeightDistributionImportError[]) : [],
  }
}

// ---- US4 (T043, contracts §1 y §1b) ----------------------------------------

export type ListWeightDistributionsParams = { tab: WeightDistributionTab; page?: number }

// §1 (FR-020): una pestaña por llamada; `meta.counts` trae las cuatro.
export async function listWeightDistributions(params: ListWeightDistributionsParams): Promise<WeightDistributionInboxPage> {
  const search = new URLSearchParams({ tab: params.tab })
  if (params.page !== undefined) search.set('page', String(params.page))
  return apiFetch<WeightDistributionInboxPage>(`${BASE}?${search.toString()}`)
}

// §1b (FR-024, Clarification 20): prepara la distribución de un descargue con
// base que no la tiene. Idempotente: 201 la crea, 200 devuelve la existente.
// 422 `NOT_READY` si la recepción no está cerrada o hay un grupo esperando
// conciliación (ver `weightDistributionRejectionOf`).
export async function requestWeightDistribution(receptionUuid: string): Promise<WeightDistributionDetail> {
  const body = await apiFetch<{ data: WeightDistributionDetail }>(
    `/api/admin/unload-receptions/${encodeURIComponent(receptionUuid)}/weight-distribution`,
    { method: 'POST' }
  )
  return body.data
}
