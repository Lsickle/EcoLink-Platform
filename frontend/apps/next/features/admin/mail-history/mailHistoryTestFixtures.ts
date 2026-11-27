import type { MailHistoryDetail, MailHistoryList, MailHistoryRow, MailTypeOption } from 'app/features/admin/mailHistoryTypes'

export const MAIL_TYPES: MailTypeOption[] = [
  { key: 'service_request.submitted', label: 'Solicitud de Cargue enviada', category: 'BUSINESS' },
  { key: 'certificate.available', label: 'Certificado disponible', category: 'BUSINESS' },
  { key: 'account.password_recovery_code', label: 'Código de recuperación de contraseña', category: 'ACCOUNT' },
]

export function mailRow(overrides: Partial<MailHistoryRow> = {}): MailHistoryRow {
  return {
    uuid: 'mail-1',
    created_at: '2026-11-26T10:00:00-05:00',
    status: 'SENT',
    category: 'BUSINESS',
    mail_type: 'service_request.submitted',
    mail_type_label: 'Solicitud de Cargue enviada',
    recipient_email: 'ana@generador.co',
    recipient_user: { name: 'Ana Pérez' },
    organization: { id: 3, name: 'Generador Andes' },
    subject: 'Solicitud SC-2026-000001 enviada',
    attempts: 1,
    is_resend: false,
    ...overrides,
  }
}

export function mailList(rows: MailHistoryRow[] = [mailRow()], meta: Partial<MailHistoryList['meta']> = {}): MailHistoryList {
  return { data: rows, meta: { current_page: 1, last_page: 1, per_page: 25, total: rows.length, mail_types: MAIL_TYPES,
      organizations: [
        { id: 3, name: 'Generador Andes S.A.S.' },
        { id: 7, name: 'Gestor Verde S.A.S.' },
      ],
      permissions: { resend: false, export: false },
      ...meta, } }
}

export function mailDetail(overrides: Partial<MailHistoryDetail> = {}): MailHistoryDetail {
  return {
    ...mailRow(),
    text_body: 'Hola Ana,\nLa solicitud SC-2026-000001 fue enviada.',
    html_available: true,
    attachments: [],
    deliveries: [
      { event_type: 'QUEUED', attempt: null, occurred_at: '2026-11-26T10:00:00-05:00', external_message_id: null, error_message: null, unconfirmed: false },
      { event_type: 'ATTEMPT', attempt: 1, occurred_at: '2026-11-26T10:00:05-05:00', external_message_id: null, error_message: null, unconfirmed: false },
      { event_type: 'ACCEPTED', attempt: 1, occurred_at: '2026-11-26T10:00:06-05:00', external_message_id: '<abc123@ecolink.co>', error_message: null, unconfirmed: false },
    ],
    parent: null,
    resends: [],
    last_error: null,
    permissions: { resend: true, export: true },
    can_resend: true,
    resend_blocked_reason: null,
    resend_blocked_message: null,
    resend_address: 'ana@generador.co',
    ...overrides,
  }
}
