// Spec 024 "Historial de correos con evidencia de envío" (CU-058, contracts/api.md
// §1–§5, data-model §1–§2). Formas espejo del contrato; no inventar campos que
// la API no documenta. Solo staff de EcoLink con `notifications.history.read`
// (`.resend`, `.export`); para el resto la API responde 404 idéntico (FR-013).

/** data-model §1: `notifications.status` (caché del último evento). */
export type MailStatus = 'QUEUED' | 'SENT' | 'FAILED'

export const MAIL_STATUS_LABEL: Record<MailStatus, string> = {
  SENT: 'Enviado',
  FAILED: 'Fallido',
  QUEUED: 'En cola',
}

/** data-model §1: `notifications.category` (BUSINESS = aviso de negocio, spec 022). */
export type MailCategory = 'BUSINESS' | 'ACCOUNT'

export const MAIL_CATEGORY_LABEL: Record<MailCategory, string> = {
  BUSINESS: 'Avisos de negocio',
  ACCOUNT: 'Cuenta y seguridad',
}

/** contracts §1 `meta.mail_types`: catálogo de tipos de correo para el filtro. */
export type MailTypeOption = { key: string; label: string; category: MailCategory }

/** contracts §1: una fila de la lista. */
export type MailHistoryRow = {
  uuid: string
  created_at: string
  status: MailStatus
  category: MailCategory
  mail_type: string
  mail_type_label: string
  recipient_email: string
  recipient_user: { name: string } | null
  organization: { id: number; name: string } | null
  subject: string
  attempts: number
  is_resend: boolean
}

/**
 * contracts §1: `meta` = paginación (25 por página), `mail_types`,
 * `organizations` (solo las que tienen correos, por nombre) y los permisos del
 * actor (`export` decide si se muestra "Exportar CSV").
 */
export type MailHistoryList = {
  data: MailHistoryRow[]
  meta: {
    current_page: number
    last_page: number
    per_page: number
    total: number
    mail_types: MailTypeOption[]
    organizations?: Array<{ id: number; name: string }>
    permissions?: { resend: boolean; export: boolean }
  }
}

/** contracts §1 / §5: filtros (los vacíos no viajan). `from`/`to` en `AAAA-MM-DD`. */
export type MailHistoryFilters = {
  status?: MailStatus
  category?: MailCategory
  mail_type?: string
  organization_id?: number
  /** Busca en correo y nombre del destinatario. */
  recipient?: string
  from?: string
  to?: string
  /** Busca en el asunto. */
  q?: string
}

export type ListMailHistoryParams = MailHistoryFilters & { page?: number }

/** contracts §2 `attachments`: metadatos, nunca el archivo (Clarification 6); siempre presentes y no nulos. */
export type MailAttachment = {
  name: string
  mime: string
  size: number
  sha256: string
}

/** data-model §2: `notification_deliveries.event_type`. */
export type MailDeliveryEventType = 'QUEUED' | 'ATTEMPT' | 'ACCEPTED' | 'FAILED'

/** contracts §2 `deliveries[]`: un evento de la línea de tiempo de evidencia. */
export type MailDeliveryEvent = {
  event_type: MailDeliveryEventType
  attempt: number | null
  occurred_at: string
  external_message_id: string | null
  error_message: string | null
  /**
   * contracts §2: true solo en el FAILED que puso el cierre de intentos
   * (`notifications:close-stale-mail`, "Sin confirmación del servidor de correo").
   */
  unconfirmed: boolean
}

/** contracts §2 / research R4: motivos por los que no se puede reenviar. */
export type MailResendBlockedReason = 'NOT_RESENDABLE' | 'RECIPIENT_UNAVAILABLE' | 'ATTACHMENT_UNAVAILABLE'

/** contracts §2: detalle de un correo. */
export type MailHistoryDetail = MailHistoryRow & {
  text_body: string
  html_available: boolean
  attachments: MailAttachment[]
  deliveries: MailDeliveryEvent[]
  parent: { uuid: string; created_at: string } | null
  resends: Array<{ uuid: string; created_at: string; status: MailStatus }>
  last_error: string | null
  permissions: { resend: boolean; export: boolean }
  can_resend: boolean
  resend_blocked_reason: MailResendBlockedReason | null
  /** contracts §2/§4: motivo del bloqueo en español (igual al `message` del 422); null si se puede reenviar. */
  resend_blocked_message: string | null
  /**
   * contracts §2/§4: dirección a la que iría el reenvío (correo vigente del
   * usuario destinatario). Null en cuenta y seguridad o si el destinatario no
   * está disponible. Puede diferir de `recipient_email`.
   */
  resend_address: string | null
}

/** contracts §4 (202): la entrada nueva del reenvío. */
export type MailResendResult = { uuid: string }

/** contracts §5: CSV descargado. */
export type MailHistoryExportFile = { blob: Blob; filename: string }

/** Códigos de rechazo documentados en contracts §4 y §5. */
export type MailHistoryRejectionCode = MailResendBlockedReason | 'EXPORT_TOO_LARGE'

export type MailHistoryRejection = {
  status: 422
  code: MailHistoryRejectionCode | (string & {})
  message: string
}
