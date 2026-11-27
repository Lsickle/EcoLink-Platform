// Spec 023 (T011/T021): formatos y filtros de URL compartidos por la lista y
// la configuración de un aviso. Sin 'use client': la página (server
// component) los usa para leer los filtros de la URL.
import type { ListNotificationEventsParams, NotificationCriticality } from 'app/features/admin/notificationEventsTypes'

export const NOTIFICATION_EVENTS_PATH = '/admin/notification-events'

/** Aviso visible en la lista y en el detalle (Clarifications 14–16). */
export const EMAIL_UNCHANGED_NOTICE =
  'Esta configuración solo cambia la bandeja de notificaciones (la campana de la web). Los correos no cambian: siguen saliendo con su texto y a sus destinatarios de siempre.'

export function notificationEventHref(code: string): string {
  return `${NOTIFICATION_EVENTS_PATH}/${encodeURIComponent(code)}`
}

function single(value: string | string[] | undefined): string | undefined {
  const raw = Array.isArray(value) ? value[0] : value
  return raw === undefined || raw === '' ? undefined : raw
}

const CRITICALITIES: NotificationCriticality[] = ['NORMAL', 'CRITICAL']

/** Filtros de la URL (`?category=&active=1|0&criticality=`); valores desconocidos se ignoran. */
export function notificationEventUrlFilters(searchParams: {
  category?: string | string[]
  active?: string | string[]
  criticality?: string | string[]
}): ListNotificationEventsParams {
  const filters: ListNotificationEventsParams = {}
  const category = single(searchParams.category)
  if (category && /^[a-z_]+$/.test(category)) filters.category = category
  const active = single(searchParams.active)
  if (active === '1') filters.active = true
  if (active === '0') filters.active = false
  const criticality = single(searchParams.criticality)
  if (CRITICALITIES.includes(criticality as NotificationCriticality)) filters.criticality = criticality as NotificationCriticality
  return filters
}

/** URL de la lista con los filtros aplicados (mismo formato que lee `notificationEventUrlFilters`). */
export function notificationEventsListUrl(filters: ListNotificationEventsParams): string {
  const query = new URLSearchParams()
  if (filters.category) query.set('category', filters.category)
  if (filters.active !== undefined) query.set('active', filters.active ? '1' : '0')
  if (filters.criticality) query.set('criticality', filters.criticality)
  const search = query.toString()
  return search ? `${NOTIFICATION_EVENTS_PATH}?${search}` : NOTIFICATION_EVENTS_PATH
}
