// Spec 024 (T012/T013/T016): formatos y filtros de URL compartidos por la lista
// y el detalle del historial de correos. Sin 'use client': la página (server
// component) los usa para leer los filtros de la URL.
import type {
  MailCategory,
  MailDeliveryEvent,
  MailHistoryFilters,
  MailResendBlockedReason,
  MailStatus,
} from 'app/features/admin/mailHistoryTypes'

export const MAIL_HISTORY_PATH = '/admin/mail-history'

/** US2 escenario 2 / FR-003: aviso visible en los correos de cuenta y seguridad. */
export const ACCOUNT_MASK_NOTICE = 'Los enlaces y códigos de este correo se ocultan por seguridad.'

/** FR-009–FR-011 / research R4: por qué no se puede reenviar. */
export const RESEND_BLOCKED_MESSAGE: Record<MailResendBlockedReason, string> = {
  NOT_RESENDABLE: 'Los correos de cuenta y seguridad no se reenvían; el usuario debe pedir uno nuevo.',
  RECIPIENT_UNAVAILABLE: 'No se puede reenviar: el destinatario ya no tiene un correo válido, su usuario está desactivado o ya no pertenece a la organización.',
  ATTACHMENT_UNAVAILABLE: 'No se puede reenviar: el archivo adjunto ya no está disponible o cambió desde el envío original.',
}

/** Clarification 13: el HTML se guarda 90 días; el texto y la evidencia, 12 meses. */
export const HTML_RETENTION_NOTICE = 'La copia con formato se conserva 90 días.'

export const EXPORT_TOO_LARGE_MESSAGE = 'La exportación supera las 50 000 filas. Acota el rango de fechas u otros filtros e inténtalo de nuevo.'

export function mailHistoryHref(uuid: string): string {
  return `${MAIL_HISTORY_PATH}/${encodeURIComponent(uuid)}`
}

const STATUSES: MailStatus[] = ['SENT', 'FAILED', 'QUEUED']
const CATEGORIES: MailCategory[] = ['BUSINESS', 'ACCOUNT']
const DATE_PATTERN = /^\d{4}-\d{2}-\d{2}$/
const MAIL_TYPE_PATTERN = /^[a-z0-9_.-]{1,80}$/
const MAX_TEXT = 255

type RawSearchParams = Record<string, string | string[] | undefined>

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

export type MailHistoryUrlState = { filters: MailHistoryFilters; page: number }

/** Filtros de la URL (§1); valores desconocidos o mal formados se ignoran. */
export function mailHistoryUrlState(searchParams: RawSearchParams): MailHistoryUrlState {
  const filters: MailHistoryFilters = {}
  const status = single(searchParams.status)
  if (STATUSES.includes(status as MailStatus)) filters.status = status as MailStatus
  const category = single(searchParams.category)
  if (CATEGORIES.includes(category as MailCategory)) filters.category = category as MailCategory
  const mailType = single(searchParams.mail_type)
  if (mailType && MAIL_TYPE_PATTERN.test(mailType)) filters.mail_type = mailType
  const organizationId = positiveInt(single(searchParams.organization_id))
  if (organizationId) filters.organization_id = organizationId
  const recipient = single(searchParams.recipient)
  if (recipient) filters.recipient = recipient.slice(0, MAX_TEXT)
  const from = single(searchParams.from)
  if (from && DATE_PATTERN.test(from)) filters.from = from
  const to = single(searchParams.to)
  if (to && DATE_PATTERN.test(to)) filters.to = to
  const q = single(searchParams.q)
  if (q) filters.q = q.slice(0, MAX_TEXT)
  return { filters, page: positiveInt(single(searchParams.page)) ?? 1 }
}

/** URL de la lista con los filtros y la página (mismo formato que lee `mailHistoryUrlState`). */
export function mailHistoryListUrl(filters: MailHistoryFilters, page = 1): string {
  const query = new URLSearchParams()
  if (filters.status) query.set('status', filters.status)
  if (filters.category) query.set('category', filters.category)
  if (filters.mail_type) query.set('mail_type', filters.mail_type)
  if (filters.organization_id) query.set('organization_id', String(filters.organization_id))
  if (filters.recipient?.trim()) query.set('recipient', filters.recipient.trim())
  if (filters.from) query.set('from', filters.from)
  if (filters.to) query.set('to', filters.to)
  if (filters.q?.trim()) query.set('q', filters.q.trim())
  if (page > 1) query.set('page', String(page))
  const search = query.toString()
  return search ? `${MAIL_HISTORY_PATH}?${search}` : MAIL_HISTORY_PATH
}

/** Tamaño legible de un adjunto (`1,5 MB`). */
export function formatBytes(size: number | null | undefined): string {
  if (typeof size !== 'number' || !Number.isFinite(size) || size < 0) return 'Tamaño desconocido'
  if (size < 1024) return `${size} B`
  const units = ['KB', 'MB', 'GB']
  let value = size / 1024
  let unit = 0
  while (value >= 1024 && unit < units.length - 1) {
    value /= 1024
    unit++
  }
  const rounded = value >= 100 ? Math.round(value) : Math.round(value * 10) / 10
  return `${rounded.toLocaleString('es-CO')} ${units[unit]}`
}

/** Huella SHA-256 abreviada (los 12 primeros caracteres); la completa va en `title`. */
export function shortHash(hash: string | null | undefined): string | null {
  if (!hash) return null
  return hash.length > 12 ? `${hash.slice(0, 12)}…` : hash
}

/** Aclaración para los intentos cerrados por `notifications:close-stale-mail` (research R1). */
export const UNCONFIRMED_NOTICE = 'Sin confirmación no garantiza que el correo no haya salido.'

/**
 * FAILED que puso el cierre de intentos (el intento quedó abierto, no hubo error
 * del transporte). Decide `unconfirmed` (contracts §2); solo si el campo no
 * viene se reconoce por el texto "Sin confirmación del servidor de correo".
 */
export function isUnconfirmedFailure(event: MailDeliveryEvent): boolean {
  if (event.event_type !== 'FAILED') return false
  if (typeof event.unconfirmed === 'boolean') return event.unconfirmed
  return /sin confirmaci[oó]n/i.test(event.error_message ?? '')
}

/** FR-002: texto de cada evento de la línea de tiempo. */
export function deliveryEventTitle(event: MailDeliveryEvent): string {
  switch (event.event_type) {
    case 'QUEUED':
      return 'En cola'
    case 'ATTEMPT':
      return event.attempt ? `Intento ${event.attempt}` : 'Intento'
    case 'ACCEPTED':
      return 'Aceptado por el servidor de correo'
    case 'FAILED':
      return event.error_message ? `Falló: ${event.error_message}` : 'Falló'
    default:
      return event.event_type
  }
}

/**
 * CSP del `srcDoc` (revisión de seguridad, 2026-11-26): más estricta que la de
 * contracts §3: sin imágenes remotas (`https:` quitado: evita píxeles de
 * rastreo al abrir el correo), sin envío de formularios ni `<base>`.
 */
export const MAIL_HTML_CSP = "default-src 'none'; img-src data:; style-src 'unsafe-inline'; form-action 'none'; base-uri 'none'"

/**
 * Documento para el `srcDoc` del `<iframe sandbox="">`: el HTML guardado con
 * la CSP de contracts §3 por delante (en `srcDoc` no llegan las cabeceras de
 * la respuesta). El `sandbox` vacío ya bloquea scripts, formularios y el
 * mismo origen; la CSP además bloquea recursos externos salvo imágenes https.
 */
export function mailHtmlDocument(html: string): string {
  return `<meta http-equiv="Content-Security-Policy" content="${MAIL_HTML_CSP}">${html}`
}
