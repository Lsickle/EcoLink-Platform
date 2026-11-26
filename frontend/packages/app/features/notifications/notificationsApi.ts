// Spec 022 (T014, contracts/api.md §1–§5): bandeja de notificaciones del
// usuario autenticado. RN-181: cookie de sesión + ciclo CSRF vía `apiFetch`.
//
// Errores (api-client.ts): 401 -> `UnauthenticatedError` (la campana deja de
// consultar, FR-014); 404 -> `NotFoundError` (ajena o sin permiso, cuerpo
// idéntico); 422 -> `ApiValidationError`; 429 (limitador `inbox`, 60/min) ->
// `RateLimitError` con los segundos de `Retry-After`.
import { apiFetch } from '../../lib/api-client'
import type {
  InboxNotification,
  ListNotificationsParams,
  MarkAllReadResult,
  NotificationPage,
  NotificationSummary,
  UpdateNotificationParams,
} from './notificationsTypes'

const BASE = '/api/admin/me/notifications'

/** §1: contador de no leídas y las 10 más recientes no archivadas. */
export async function getNotificationSummary(): Promise<NotificationSummary> {
  const body = await apiFetch<{ data: NotificationSummary }>(`${BASE}/summary`)
  return body.data
}

/** §2: lista paginada con filtros; solo viajan los que tienen valor. */
export async function listNotifications(params: ListNotificationsParams = {}): Promise<NotificationPage> {
  const query = new URLSearchParams()
  for (const key of ['status', 'category', 'from', 'to', 'page'] as const) {
    const value = params[key]
    if (value === undefined || value === null || value === '') continue
    query.set(key, String(value))
  }
  const search = query.toString()
  return apiFetch<NotificationPage>(search ? `${BASE}?${search}` : BASE)
}

/** §3: leída/no leída y/o archivada/desarchivada. */
export async function updateNotification(uuid: string, params: UpdateNotificationParams): Promise<InboxNotification> {
  const body = await apiFetch<{ data: InboxNotification }>(`${BASE}/${encodeURIComponent(uuid)}`, {
    method: 'PATCH',
    body: JSON.stringify(params),
  })
  return body.data
}

/** §4: marca como leídas todas las visibles no leídas del usuario. */
export async function markAllNotificationsRead(): Promise<MarkAllReadResult> {
  const body = await apiFetch<{ data: MarkAllReadResult }>(`${BASE}/read-all`, { method: 'POST' })
  return body.data
}
