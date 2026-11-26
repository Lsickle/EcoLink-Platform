// Cliente HTTP compartido -- extraído de features/auth/api.ts (mismo patrón
// RN-181 de Sanctum SPA: cookie de sesión + ciclo CSRF antes de cualquier
// request autenticado, header X-XSRF-TOKEN leído de la cookie). Los módulos
// de admin (usuarios/roles/permisos) reutilizan este cliente en vez de
// duplicar el ciclo CSRF -- features/auth/api.ts mantiene su propia copia
// para no arriesgar sus tests ya cerrados, ver nota en el resumen del
// agente frontend-web.
const API_URL = process.env.NEXT_PUBLIC_API_URL ?? 'http://localhost'

// Helper genérico para construir URLs absolutas hacia el backend. Usado por
// endpoints que no pasan por `apiFetch()` -- ej. `downloadFile()`/
// `fetchFileObjectUrl()` en `features/admin/api.ts`, que hacen su propio
// `fetch()` porque la respuesta es un binario, no JSON (`apiFetch()` siempre
// hace `response.json()`). CORRECCIÓN (2026-09-28): esta función solía
// documentarse como "el caller abre esta URL directamente
// (`window.open`/`<a href>`)" -- eso era un bug real (RN-181 Sanctum SPA):
// una navegación de navegador plana no manda `Accept: application/json`
// (dispara el manejo de "no autenticado" roto del backend) ni puede
// reaccionar a un error con un mensaje propio. Ver `downloadFile()`.
export function apiUrl(path: string): string {
  return `${API_URL}${path}`
}

export class ApiValidationError extends Error {
  constructor(
    message: string,
    public readonly errors: Record<string, string[]>,
    // Spec 012b: cuerpo completo del 422 (p. ej. `location.warnings` de la
    // ubicación de la sede o `code` de "Sugerir orden"). Opcional para no
    // tocar a quien ya construye el error con dos argumentos.
    public readonly body: Record<string, unknown> | null = null
  ) {
    super(message)
    this.name = 'ApiValidationError'
  }

  firstError(field: string): string | undefined {
    return this.errors[field]?.[0]
  }
}

// 409: el recurso cambió mientras el usuario lo miraba (p. ej. la franja de la
// cita de recepción, spec 009). Extiende `Error` para que los `catch` que ya
// hacen `instanceof Error` sigan mostrando el mensaje del servidor.
export class ConflictError extends Error {
  constructor(
    message: string,
    // Spec 012b: cuerpo completo del 409 (`code: LOCATION_CONFIRMED_BY_OWNER`,
    // `location_version`, el lote activo en `data`...).
    public readonly body: Record<string, unknown> | null = null
  ) {
    super(message)
    this.name = 'ConflictError'
  }

  get code(): string | null {
    return typeof this.body?.code === 'string' ? this.body.code : null
  }
}

// Spec 013 (T073): 403 con el mensaje del servidor. Extiende `Error`, así que
// los `catch` genéricos que ya mostraban `error.message` no cambian; quien
// necesita un texto propio (p. ej. "No tiene permiso para firmar este
// manifiesto") lo distingue con `instanceof`.
export class ForbiddenError extends Error {
  constructor(message: string) {
    super(message)
    this.name = 'ForbiddenError'
  }
}

// 404 con su mensaje del servidor. Hereda de Error, así que quien no lo
// distinga sigue viéndolo igual que antes; la carga masiva (spec 001) lo usa
// para dejar de sondear una carga que ya no existe o no es visible.
export class NotFoundError extends Error {
  constructor(message: string) {
    super(message)
    this.name = 'NotFoundError'
  }
}

// Spec 012b (contracts "Servicio externo no disponible", research R8): 503
// con `code` (`GEOCODER_*`, `ROUTING_*`) y `retry_after`. Distinto del 429 de
// Laravel (`RateLimitError`, demasiados intentos del usuario). Extiende
// `Error` con el mensaje del servidor para los `catch` genéricos.
export class GeoServiceError extends Error {
  constructor(
    message: string,
    public readonly code: string,
    public readonly retryAfterSeconds: number | null
  ) {
    super(message)
    this.name = 'GeoServiceError'
  }
}

// Spec 022 (T014/T020, contracts §5, FR-014): 401 = sesión expirada. La
// campana deja de consultar al recibirlo. Extiende `Error` con el mismo
// mensaje que antes, así que los `catch` genéricos no cambian.
export class UnauthenticatedError extends Error {
  constructor(message: string) {
    super(message)
    this.name = 'UnauthenticatedError'
  }
}

const DEFAULT_RETRY_AFTER_SECONDS = 60

export class RateLimitError extends Error {
  constructor(public readonly retryAfterSeconds: number) {
    super(`Demasiados intentos. Intenta de nuevo en ${retryAfterSeconds} segundos.`)
    this.name = 'RateLimitError'
  }
}

function readCookie(name: string): string | null {
  const match = document.cookie
    .split('; ')
    .find((row) => row.startsWith(`${name}=`))
  return match ? decodeURIComponent(match.split('=').slice(1).join('=')) : null
}

// Comparte la petición EN VUELO entre llamadas concurrentes (no la
// memoiza más allá de eso): antes, dos `apiFetch()` en paralelo (ej.
// `WastesListScreen` pidiendo categorías + residuos al mismo tiempo)
// disparaban 2 peticiones `/sanctum/csrf-cookie` redundantes -- ahora la
// segunda reutiliza la promesa de la primera en vez de pedir la cookie de
// nuevo. Se limpia con `finally()` apenas resuelve (éxito o error) -- cada
// `apiFetch()` posterior, no concurrente, sigue pidiendo su propia cookie
// (igual que antes; no se vuelve una caché de sesión completa, que además
// rompería el patrón `fetchMock.mock.calls[0]=csrf, [1]=endpoint` que ya
// asumen los tests existentes de este cliente). Detectado midiendo el
// desglose real de carga de una pantalla (2026-08-13).
let inFlightCsrfCookie: Promise<void> | null = null

async function ensureCsrfCookie(): Promise<void> {
  if (!inFlightCsrfCookie) {
    inFlightCsrfCookie = fetch(`${API_URL}/sanctum/csrf-cookie`, { credentials: 'include' })
      .then(() => undefined)
      .finally(() => {
        inFlightCsrfCookie = null
      })
  }

  return inFlightCsrfCookie
}

export async function apiFetch<T>(path: string, options: RequestInit = {}): Promise<T> {
  await ensureCsrfCookie()
  const xsrfToken = readCookie('XSRF-TOKEN')

  // Import CSV (waste-streams/un-codes) manda `body: FormData` -- el
  // navegador debe fijar su propio `Content-Type: multipart/form-data;
  // boundary=...`, nunca `application/json` (rompería el parseo del
  // archivo en el backend). Detectado por tipo de `body`, no por un flag
  // explícito, para no tener que tocar cada caller existente.
  const isFormData = typeof FormData !== 'undefined' && options.body instanceof FormData

  const response = await fetch(`${API_URL}${path}`, {
    ...options,
    credentials: 'include',
    headers: {
      ...(isFormData ? {} : { 'Content-Type': 'application/json' }),
      Accept: 'application/json',
      ...(xsrfToken ? { 'X-XSRF-TOKEN': xsrfToken } : {}),
      ...options.headers,
    },
  })

  const body = await response.json().catch(() => null)

  if (response.status === 422 && body?.errors) {
    throw new ApiValidationError(body.message ?? 'Error de validación.', body.errors, body)
  }

  if (response.status === 409) {
    throw new ConflictError(body?.message ?? 'El recurso cambió mientras tanto. Recarga e inténtalo de nuevo.', body ?? null)
  }

  if (response.status === 401) {
    throw new UnauthenticatedError(body?.message ?? `Error inesperado (${response.status}).`)
  }

  if (response.status === 403) {
    throw new ForbiddenError(body?.message ?? 'No tiene permiso para realizar esta acción.')
  }

  if (response.status === 404) {
    throw new NotFoundError(body?.message ?? `Error inesperado (${response.status}).`)
  }

  if (response.status === 503 && typeof body?.code === 'string') {
    const retryAfterHeader = response.headers.get('Retry-After')
    const fromHeader = retryAfterHeader ? Number.parseInt(retryAfterHeader, 10) : NaN
    const retryAfter = typeof body.retry_after === 'number' ? body.retry_after : Number.isFinite(fromHeader) ? fromHeader : null
    throw new GeoServiceError(body.message ?? 'El servicio externo no está disponible.', body.code, retryAfter)
  }

  if (response.status === 429) {
    const retryAfterHeader = response.headers.get('Retry-After')
    const retryAfterSeconds = retryAfterHeader ? Number.parseInt(retryAfterHeader, 10) : NaN
    throw new RateLimitError(Number.isFinite(retryAfterSeconds) ? retryAfterSeconds : DEFAULT_RETRY_AFTER_SECONDS)
  }

  if (!response.ok) {
    throw new Error(body?.message ?? `Error inesperado (${response.status}).`)
  }

  return body as T
}
