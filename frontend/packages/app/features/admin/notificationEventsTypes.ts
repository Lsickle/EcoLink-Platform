// Spec 023 "Administración de la bandeja de notificaciones" (contracts/api.md
// §1–§7, data-model §1–§4). Formas espejo del contrato; no inventar campos
// que la API no documenta. Solo se administra la BANDEJA (texto plano); el
// correo no cambia con esta configuración (Clarification 14–16).

/**
 * data-model §1: `notification_events.criticality`. La columna admite
 * LOW|NORMAL|HIGH|CRITICAL (contracts §1, filtro); la pantalla solo permite
 * elegir NORMAL o CRITICAL (contracts §3).
 */
export type NotificationCriticality = 'LOW' | 'NORMAL' | 'HIGH' | 'CRITICAL'

/** contracts §3: valores que se pueden guardar. */
export type EditableNotificationCriticality = 'NORMAL' | 'CRITICAL'

export const NOTIFICATION_CRITICALITY_LABEL: Record<NotificationCriticality, string> = {
  LOW: 'Baja',
  NORMAL: 'Normal',
  HIGH: 'Alta',
  CRITICAL: 'Crítico',
}

/**
 * data-model §1: `ORGANIZATION_PERMISSION` admite roles para la bandeja
 * (FR-010); `FIXED` (persona concreta, por dirección o rol de planta) muestra
 * los destinatarios como fijos (FR-012).
 */
export type NotificationRecipientMode = 'ORGANIZATION_PERMISSION' | 'FIXED'

export type NotificationEventUser = { name: string }

/** contracts §1: una fila de la lista de avisos. */
export type NotificationEventRow = {
  code: string
  name: string
  category: string
  is_active: boolean
  criticality: NotificationCriticality
  recipient_mode: NotificationRecipientMode
  permission_code: string | null
  /** Roles elegidos para la bandeja (0 = todos los del permiso). */
  role_count: number
  roles: Array<{ id: number; name: string }>
  /** Último cambio administrado; null si nadie lo editó. */
  updated_at: string | null
  updated_by: NotificationEventUser | null
}

export type NotificationEventList = {
  data: NotificationEventRow[]
  meta: { categories: string[] }
}

/** contracts §1: filtros; los vacíos no viajan. */
export type ListNotificationEventsParams = {
  category?: string
  active?: boolean
  criticality?: NotificationCriticality
}

/** contracts §2 / FR-006: variable que el aviso ofrece, con descripción y ejemplo. */
export type NotificationTemplateVariable = {
  name: string
  description: string
  example: string
}

export type NotificationRole = {
  id: number
  code: string
  name: string
  /**
   * Solo en `roles` del detalle (§2): false si el rol elegido ya no está
   * disponible (inactivo); se muestra para poder quitarlo, no para volver a elegirlo.
   */
  is_available?: boolean
}

export type NotificationText = { title: string; body: string }

/**
 * contracts §4 (revisión de seguridad B4): vista previa sin recortar, con el
 * largo armado y `near_limit` (le queda menos del 20 % del límite o lo pasa).
 */
export type NotificationPreview = NotificationText & {
  length?: { title: number; body: number }
  near_limit?: boolean
}

/** contracts §2: detalle de un aviso. */
export type NotificationEventDetail = {
  code: string
  name: string
  category: string
  permission_code: string | null
  /** Revisión I2: todos los permisos con que puede salir el aviso, el principal primero. */
  permission_codes?: string[]
  recipient_mode: NotificationRecipientMode
  is_active: boolean
  criticality: NotificationCriticality
  template: NotificationText & {
    version: number
    /**
     * Variables (o llaves mal formadas) del texto vigente que el aviso ya no
     * ofrece; si no está vacío, la bandeja usa el texto por defecto (FR-008).
     */
    invalid_variables?: string[]
  }
  /** Texto por defecto del sistema ("Restablecer texto por defecto"). */
  defaults: NotificationText
  variables: NotificationTemplateVariable[]
  /** Roles elegidos para la bandeja. */
  roles: NotificationRole[]
  /** Roles que se pueden elegir (roles de sistema de la plataforma). */
  available_roles: NotificationRole[]
  /** Largo máximo de título y cuerpo. */
  limits: { title: number; body: number }
  permissions: { manage: boolean }
}

/** contracts §3: todas las claves salvo `expected_version` son opcionales (se envía lo que cambia). */
export type UpdateNotificationEventParams = {
  expected_version: number
  title?: string
  body?: string
  is_active?: boolean
  criticality?: EditableNotificationCriticality
  role_ids?: number[]
}

/** contracts §5: la notificación de prueba creada en la bandeja del actor. */
export type NotificationTestResult = { uuid: string }

/** data-model §4: motivo de cada versión. */
export type NotificationTemplateVersionReason = 'MIGRATION' | 'EDIT' | 'RESTORE'

export const NOTIFICATION_VERSION_REASON_LABEL: Record<NotificationTemplateVersionReason, string> = {
  MIGRATION: 'Migración',
  EDIT: 'Edición',
  RESTORE: 'Restauración',
}

/** contracts §6: campos de `changed_fields`. */
export type NotificationVersionField = 'title' | 'body' | 'is_active' | 'criticality' | 'role_ids'

/** contracts §6: una versión (más reciente primero en la lista). */
export type NotificationTemplateVersion = {
  version: number
  reason: NotificationTemplateVersionReason
  title: string
  body: string
  is_active: boolean
  criticality: NotificationCriticality
  roles: NotificationRole[]
  /** Campos que cambiaron respecto de la versión anterior (vacío en la primera). */
  changed_fields: NotificationVersionField[]
  restored_from_version: number | null
  created_by: NotificationEventUser | null
  created_at: string
}

/** contracts §7. */
export type RestoreNotificationVersionParams = { expected_version: number }

/** Códigos de rechazo documentados en contracts §3 y §7. */
export type NotificationEventRejectionCode =
  | 'TEMPLATE_CHANGED'
  | 'UNKNOWN_VARIABLE'
  | 'CRITICAL_CANNOT_BE_DISABLED'
  | 'RECIPIENTS_FIXED'
  | 'UNKNOWN_ROLE'
  | 'RENDERED_TOO_LONG'

export type NotificationEventRejection = {
  status: 409 | 422
  code: NotificationEventRejectionCode | (string & {})
  message: string
  /** Solo en `UNKNOWN_VARIABLE`: nombres de variables que el aviso no ofrece. */
  variables?: string[]
  /** Solo en `UNKNOWN_VARIABLE`: hay llaves sueltas, vacías o con nombre mal formado. */
  malformed?: boolean
  /** Solo en 409 `TEMPLATE_CHANGED`: versión vigente en el servidor. */
  current_version?: number
  /** Solo en `UNKNOWN_ROLE`: roles rechazados. */
  role_ids?: number[]
}

export type TemplateTextIssues = {
  /** Variables `{x}` que el aviso no ofrece, sin repetir y en orden de aparición. */
  unknown: string[]
  /** Llaves sueltas o vacías (research R3: también se rechazan). */
  malformed: boolean
}

const VARIABLE_TOKEN = /\{([^{}]*)\}/g

/**
 * Spec 023 FR-006 / research R3: validación local del texto antes de
 * guardar. Solo se permiten `{nombre}` de la lista del aviso; llaves sueltas
 * o vacías también se marcan. El servidor valida igual (422 `UNKNOWN_VARIABLE`).
 */
export function templateTextIssues(text: string, variableNames: readonly string[]): TemplateTextIssues {
  const unknown: string[] = []
  let malformed = false
  for (const match of Array.from(text.matchAll(VARIABLE_TOKEN))) {
    const name = match[1] ?? ''
    if (name.trim() === '') {
      malformed = true
      continue
    }
    if (!variableNames.includes(name) && !unknown.includes(name)) unknown.push(name)
  }
  const rest = text.replace(VARIABLE_TOKEN, '')
  if (rest.includes('{') || rest.includes('}')) malformed = true
  return { unknown, malformed }
}

const URL_PATTERN = /\b(?:https?:\/\/|www\.)\S+/i
const EMAIL_PATTERN = /[^\s@{}]+@[^\s@{}]+\.[a-z]{2,}/i
// Dominio: etiqueta + TLD conocido, seguido de fin, espacio, '/', ',' o '.' final. Sin
// TLD de una o dos letras sueltas para no confundir "S.A.S." ni "1.250".
const DOMAIN_PATTERN = /\b[a-z0-9-]{2,}(?:\.[a-z0-9-]{2,})*\.(?:com|co|net|org|io|gov|edu|info|biz|app|dev|me|ly|xyz|online|site)\b(?![-\w])/i
// Caracteres de dirección (bidi) y de control salvo salto de línea y tabulador.
const CONTROL_PATTERN = /[\u0000-\u0008\u000B\u000C\u000E-\u001F\u007F-\u009F\u200E\u200F\u202A-\u202E\u2066-\u2069]/

export const FORBIDDEN_LINK_MESSAGE = 'No se permiten direcciones web, correos ni dominios.'
export const FORBIDDEN_CONTROL_MESSAGE = 'El texto tiene caracteres de control o de dirección no permitidos.'

/**
 * Spec 023 (revisión de seguridad; contracts §3–§5 "reglas de texto"): aviso
 * local antes de guardar. El servidor es quien decide (422 por campo); esta
 * copia solo adelanta los casos claros: direcciones web, correos, dominios y
 * caracteres de control o de dirección. No marca `CER-2026-000001`, `1.250`
 * ni `S.A.S.`.
 */
export function forbiddenTextReason(text: string): string | null {
  if (CONTROL_PATTERN.test(text)) return FORBIDDEN_CONTROL_MESSAGE
  if (URL_PATTERN.test(text) || EMAIL_PATTERN.test(text) || DOMAIN_PATTERN.test(text)) return FORBIDDEN_LINK_MESSAGE
  return null
}
