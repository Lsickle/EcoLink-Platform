// Spec 024 (T011, contracts/api.md §1–§5): historial de correos con evidencia
// de envío (solo staff con `notifications.history.read`; `.resend` y
// `.export` donde se indica). Mismo patrón que `notificationEventsApi.ts`:
// `apiFetch` compartido (RN-181: cookie de sesión + ciclo CSRF).
//
// Errores: 404 -> `NotFoundError` (no staff o correo inexistente, cuerpo
// idéntico, FR-013); 422 con `code` -> `ApiValidationError`
// (`NOT_RESENDABLE`, `RECIPIENT_UNAVAILABLE`, `ATTACHMENT_UNAVAILABLE` en §4;
// `EXPORT_TOO_LARGE` en §5); 429 -> `RateLimitError` (10/min reenvío, 5/min
// exportación).
//
// El HTML (§3) y el CSV (§5) no son JSON: no pasan por `apiFetch()` (que
// siempre hace `response.json()`). Son GET sin CSRF, con la cookie de sesión y
// `Accept` que prefiere JSON para que un error llegue como JSON (mismo
// criterio que `downloadBinary()` de `certificateApi.ts`).
import { ApiValidationError, ForbiddenError, NotFoundError, RateLimitError, apiFetch, apiUrl } from '../../lib/api-client'
import type {
  ListMailHistoryParams,
  MailHistoryDetail,
  MailHistoryExportFile,
  MailHistoryFilters,
  MailHistoryList,
  MailHistoryRejection,
  MailResendResult,
} from './mailHistoryTypes'

const BASE = '/api/admin/mail-history'
const DEFAULT_RETRY_AFTER_SECONDS = 60
const DEFAULT_EXPORT_FILENAME = 'historial-correos.csv'

function entryPath(uuid: string, action?: string): string {
  return `${BASE}/${encodeURIComponent(uuid)}${action ? `/${action}` : ''}`
}

function text(value: string | undefined): string | undefined {
  const trimmed = value?.trim()
  return trimmed ? trimmed : undefined
}

/** §1 / §5: filtros de la lista (los vacíos no viajan), en el orden del contrato. */
export function mailHistoryQuery(filters: MailHistoryFilters): URLSearchParams {
  const query = new URLSearchParams()
  const entries: Array<[string, string | number | undefined]> = [
    ['status', filters.status],
    ['category', filters.category],
    ['mail_type', text(filters.mail_type)],
    ['organization_id', filters.organization_id],
    ['recipient', text(filters.recipient)],
    ['from', text(filters.from)],
    ['to', text(filters.to)],
    ['q', text(filters.q)],
  ]
  for (const [key, value] of entries) {
    if (value !== undefined && value !== '') query.set(key, String(value))
  }
  return query
}

function withQuery(path: string, query: URLSearchParams): string {
  const search = query.toString()
  return search ? `${path}?${search}` : path
}

/** §1: 25 por página, `created_at` DESC. La página 1 no viaja. */
export async function listMailHistory(params: ListMailHistoryParams = {}): Promise<MailHistoryList> {
  const { page, ...filters } = params
  const query = mailHistoryQuery(filters)
  if (page && page > 1) query.set('page', String(page))
  return apiFetch<MailHistoryList>(withQuery(BASE, query))
}

/** §2. */
export async function getMailHistoryEntry(uuid: string): Promise<MailHistoryDetail> {
  const body = await apiFetch<{ data: MailHistoryDetail }>(entryPath(uuid))
  return body.data
}

/** Errores de §3 y §5 (respuestas que no son JSON cuando salen bien). */
async function throwForResponse(response: Response): Promise<never> {
  const body = (await response.json().catch(() => null)) as Record<string, unknown> | null
  const message = typeof body?.message === 'string' ? body.message : `Error inesperado (${response.status}).`
  if (response.status === 401) throw new Error('Tu sesión expiró. Vuelve a iniciar sesión.')
  if (response.status === 403) throw new ForbiddenError(message)
  if (response.status === 404) throw new NotFoundError(message)
  if (response.status === 422) {
    const errors = (body?.errors && typeof body.errors === 'object' ? body.errors : {}) as Record<string, string[]>
    throw new ApiValidationError(message, errors, body)
  }
  if (response.status === 429) {
    const retryAfter = Number.parseInt(response.headers.get('Retry-After') ?? '', 10)
    throw new RateLimitError(Number.isFinite(retryAfter) ? retryAfter : DEFAULT_RETRY_AFTER_SECONDS)
  }
  throw new Error(message)
}

function authenticatedGet(path: string): Promise<Response> {
  return fetch(apiUrl(path), {
    credentials: 'include',
    headers: { Accept: 'application/json, text/html;q=0.9, text/csv;q=0.9' },
  })
}

/**
 * §3: HTML guardado (solo avisos de negocio). Se trae con la cookie de sesión
 * y la pantalla lo muestra en un `<iframe sandbox="">` con `srcDoc` (sin
 * scripts ni mismo origen). No se usa `src` directo: la API responde con
 * `X-Frame-Options: SAMEORIGIN` y la web corre en otro origen (otro puerto en
 * desarrollo), así que el navegador bloquearía el marco.
 */
export async function fetchMailHistoryHtml(uuid: string): Promise<string> {
  const response = await authenticatedGet(entryPath(uuid, 'html'))
  if (!response.ok) return throwForResponse(response)
  return response.text()
}

/** §4 (`.resend`): 202 con la entrada nueva del reenvío. */
export async function resendMail(uuid: string): Promise<MailResendResult> {
  const body = await apiFetch<{ data: MailResendResult }>(entryPath(uuid, 'resend'), { method: 'POST', body: JSON.stringify({}) })
  return body.data
}

/** `filename*=UTF-8''…` (RFC 5987) gana sobre `filename="…"`. Igual que en `certificateApi.ts`. */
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

/** §5 (`.export`): CSV con los mismos filtros de la lista (sin `page`). */
export async function exportMailHistory(filters: MailHistoryFilters): Promise<MailHistoryExportFile> {
  const response = await authenticatedGet(withQuery(`${BASE}/export`, mailHistoryQuery(filters)))
  if (!response.ok) return throwForResponse(response)
  return {
    blob: await response.blob(),
    filename: filenameFromContentDisposition(response.headers.get('Content-Disposition')) ?? DEFAULT_EXPORT_FILENAME,
  }
}

/** Rechazo con código (422) de §4 y §5; `null` si el error no trae código. */
export function mailHistoryRejectionOf(error: unknown): MailHistoryRejection | null {
  if (!(error instanceof ApiValidationError)) return null
  const code = error.body?.code
  if (typeof code !== 'string' || code === '') return null
  return { status: 422, code, message: Object.values(error.errors)[0]?.[0] ?? error.message }
}
