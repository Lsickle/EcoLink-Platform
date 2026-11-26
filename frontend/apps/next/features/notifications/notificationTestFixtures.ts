import type { InboxNotification, NotificationPage } from 'app/features/notifications/notificationsTypes'

let sequence = 0

export function inboxNotification(overrides: Partial<InboxNotification> = {}): InboxNotification {
  sequence += 1
  return {
    uuid: `00000000-0000-4000-8000-${String(sequence).padStart(12, '0')}`,
    event: 'certificate.available',
    category: 'certificates',
    title: 'Certificado disponible',
    body: 'CER-2026-000004 de Gestor Planta Norte',
    href: '/admin/certificates/abc',
    created_at: new Date(Date.now() - 5 * 60_000).toISOString(),
    read_at: null,
    archived_at: null,
    ...overrides,
  }
}

export function notificationPage(
  data: InboxNotification[],
  meta: Partial<NotificationPage['meta']> = {}
): NotificationPage {
  return {
    data,
    meta: { current_page: 1, last_page: 1, per_page: 20, total: data.length, categories: ['certificates', 'logistics'], ...meta },
  }
}
