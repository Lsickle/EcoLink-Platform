// Spec 023 (T010, contracts/api.md §1–§7): administración de la bandeja de
// notificaciones (solo staff con `notifications.templates.read`/`.manage`).
// Mismo patrón que `certificateApi.ts`: `apiFetch` compartido (RN-181: cookie
// de sesión + ciclo CSRF).
//
// Errores (api-client.ts): 404 -> `NotFoundError` (no staff o aviso
// inexistente, cuerpo idéntico, FR-016); 409 -> `ConflictError`
// (`TEMPLATE_CHANGED`, FR-015); 422 con `code` -> `ApiValidationError`
// (`UNKNOWN_VARIABLE` con `variables`, `CRITICAL_CANNOT_BE_DISABLED`,
// `RECIPIENTS_FIXED`, `UNKNOWN_ROLE`, `RENDERED_TOO_LONG` en la prueba); 422 sin código con `errors.title` /
// `errors.body` (largo o vacío); 429 (prueba, 10/min) -> `RateLimitError`.
import { ApiValidationError, ConflictError, apiFetch } from '../../lib/api-client'
import type {
  ListNotificationEventsParams,
  NotificationEventDetail,
  NotificationEventList,
  NotificationEventRejection,
  NotificationPreview,
  NotificationTemplateVersion,
  NotificationTestResult,
  NotificationText,
  RestoreNotificationVersionParams,
  UpdateNotificationEventParams,
} from './notificationEventsTypes'

const BASE = '/api/admin/notification-events'

function eventPath(code: string, action?: string): string {
  return `${BASE}/${encodeURIComponent(code)}${action ? `/${action}` : ''}`
}

/** §1: lista con filtros; `active` viaja como 1/0 (regla `boolean` de Laravel). */
export async function listNotificationEvents(params: ListNotificationEventsParams = {}): Promise<NotificationEventList> {
  const query = new URLSearchParams()
  if (params.category) query.set('category', params.category)
  if (params.active !== undefined) query.set('active', params.active ? '1' : '0')
  if (params.criticality) query.set('criticality', params.criticality)
  const search = query.toString()
  return apiFetch<NotificationEventList>(search ? `${BASE}?${search}` : BASE)
}

/** §2. */
export async function getNotificationEvent(code: string): Promise<NotificationEventDetail> {
  const body = await apiFetch<{ data: NotificationEventDetail }>(eventPath(code))
  return body.data
}

/** §3: guarda lo que cambia con `expected_version`; devuelve el detalle con la versión nueva. */
export async function updateNotificationEvent(code: string, params: UpdateNotificationEventParams): Promise<NotificationEventDetail> {
  const body = await apiFetch<{ data: NotificationEventDetail }>(eventPath(code), {
    method: 'PUT',
    body: JSON.stringify(params),
  })
  return body.data
}

/** §4: renderiza título y cuerpo (aún sin guardar) con los ejemplos de las variables. */
export async function previewNotificationEvent(code: string, text: NotificationText): Promise<NotificationPreview> {
  const body = await apiFetch<{ data: NotificationPreview }>(eventPath(code, 'preview'), {
    method: 'POST',
    body: JSON.stringify({ title: text.title, body: text.body }),
  })
  return body.data
}

/** §5: notificación de prueba en la bandeja del actor (sin texto, la plantilla vigente). */
export async function sendNotificationEventTest(code: string, text?: NotificationText): Promise<NotificationTestResult> {
  const body = await apiFetch<{ data: NotificationTestResult }>(eventPath(code, 'test'), {
    method: 'POST',
    body: JSON.stringify(text ? { title: text.title, body: text.body } : {}),
  })
  return body.data
}

/** §6: versiones, más reciente primero. */
export async function listNotificationEventVersions(code: string): Promise<NotificationTemplateVersion[]> {
  const body = await apiFetch<{ data: NotificationTemplateVersion[] }>(eventPath(code, 'versions'))
  return body.data
}

/** §7: restaura una versión como versión nueva (`reason = RESTORE`). */
export async function restoreNotificationEventVersion(
  code: string,
  version: number,
  params: RestoreNotificationVersionParams
): Promise<NotificationEventDetail> {
  const body = await apiFetch<{ data: NotificationEventDetail }>(eventPath(code, `versions/${encodeURIComponent(String(version))}/restore`), {
    method: 'POST',
    body: JSON.stringify({ expected_version: params.expected_version }),
  })
  return body.data
}

/** Rechazo con código (409/422) de §3 y §7; `null` si el error no trae código. */
export function notificationEventRejectionOf(error: unknown): NotificationEventRejection | null {
  if (error instanceof ApiValidationError) {
    const code = error.body?.code
    if (typeof code !== 'string' || code === '') return null
    const rawVariables = error.body?.variables
    const variables = Array.isArray(rawVariables) ? rawVariables.filter((value): value is string => typeof value === 'string') : null
    const malformed = error.body?.malformed
    const rawRoleIds = error.body?.role_ids
    const roleIds = Array.isArray(rawRoleIds) ? rawRoleIds.filter((value): value is number => typeof value === 'number') : null
    return {
      status: 422,
      code,
      message: Object.values(error.errors)[0]?.[0] ?? error.message,
      ...(variables ? { variables } : {}),
      ...(typeof malformed === 'boolean' ? { malformed } : {}),
      ...(roleIds ? { role_ids: roleIds } : {}),
    }
  }
  if (error instanceof ConflictError) {
    const code = error.code
    if (!code) return null
    const currentVersion = error.body?.current_version
    return { status: 409, code, message: error.message, ...(typeof currentVersion === 'number' ? { current_version: currentVersion } : {}) }
  }
  return null
}
