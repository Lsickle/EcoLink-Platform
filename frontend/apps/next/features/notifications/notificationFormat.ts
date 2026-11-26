// Spec 022 (T015/T019, FR-009, FR-012): formatos compartidos por la campana y
// la página de notificaciones.

import { NOTIFICATION_STATUS_FILTERS, type NotificationStatusFilter } from 'app/features/notifications/notificationsTypes'

export const NOTIFICATIONS_PATH = '/admin/notifications'

// Sin 'use client': la página (server component) la usa para leer `?status=`.
/** `?status=` de la URL; uno desconocido se ignora (queda "Activas"). */
export function notificationUrlStatus(value: string | string[] | undefined): NotificationStatusFilter | undefined {
  const raw = Array.isArray(value) ? value[0] : value
  return NOTIFICATION_STATUS_FILTERS.includes(raw as NotificationStatusFilter) ? (raw as NotificationStatusFilter) : undefined
}

/** FR-009: contador de la campana; null (oculto) sin no leídas, "9+" desde 10. */
export function formatUnreadBadge(count: number): string | null {
  if (!Number.isFinite(count) || count <= 0) return null
  return count > 9 ? '9+' : String(Math.trunc(count))
}

/** Nombre accesible del botón de la campana, con el número real (no "9+"). */
export function unreadAriaLabel(count: number): string {
  return count > 0 ? `Notificaciones, ${count} sin leer` : 'Notificaciones, ninguna sin leer'
}

const RELATIVE = new Intl.RelativeTimeFormat('es', { numeric: 'auto' })
const ABSOLUTE = new Intl.DateTimeFormat('es-CO', { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'America/Bogota' })
const ABSOLUTE_WITH_TIME = new Intl.DateTimeFormat('es-CO', {
  day: 'numeric',
  month: 'short',
  year: 'numeric',
  hour: 'numeric',
  minute: '2-digit',
  timeZone: 'America/Bogota',
})

const MINUTE = 60_000
const HOUR = 60 * MINUTE
const DAY = 24 * HOUR

/** Hace cuánto llegó (US1 escenario 2): "hace 5 minutos", "ayer"; de más de una semana, la fecha. */
export function formatRelativeTime(iso: string, now: number = Date.now()): string {
  const time = new Date(iso).getTime()
  if (Number.isNaN(time)) return ''
  const elapsed = Math.max(0, now - time)
  if (elapsed < MINUTE) return 'hace un momento'
  if (elapsed < HOUR) return RELATIVE.format(-Math.floor(elapsed / MINUTE), 'minute')
  if (elapsed < DAY) return RELATIVE.format(-Math.floor(elapsed / HOUR), 'hour')
  if (elapsed < 7 * DAY) return RELATIVE.format(-Math.floor(elapsed / DAY), 'day')
  return ABSOLUTE.format(time)
}

/** Fecha y hora completas (en Bogotá) para el `title`/`dateTime` del tiempo relativo. */
export function formatAbsoluteDateTime(iso: string): string {
  const time = new Date(iso).getTime()
  return Number.isNaN(time) ? '' : ABSOLUTE_WITH_TIME.format(time)
}

/**
 * FR-012 y data-model §2 (CHECK `href LIKE '/%' AND href NOT LIKE '//%'`):
 * solo se navega a rutas relativas de la propia web. Defensa en profundidad
 * contra un open redirect: rechaza `//host`, `/\host` (los navegadores lo
 * tratan como `//`), esquemas (`https:`, `javascript:`) y caracteres de control.
 */
export function safeNotificationHref(href: string | null | undefined): string | null {
  if (typeof href !== 'string' || !href.startsWith('/')) return null
  if (href.startsWith('//') || href.startsWith('/\\')) return null
  if (/[\u0000-\u001f\u007f]/.test(href)) return null
  return href
}
