import type { Metadata } from 'next'
import { SetPageTitle } from '@/components/page-title'
import { NotificationEventScreen } from '@/features/admin/notification-events/NotificationEventScreen'

// Spec 023 (T011, US1–US4, contracts §2–§7): configuración de un aviso en la
// bandeja (texto, activación, criticidad, roles e historial), solo staff.
export const metadata: Metadata = { title: 'Notificación' }

function decodedCode(code: string): string {
  try {
    return decodeURIComponent(code)
  } catch {
    return code
  }
}

export default async function AdminNotificationEventPage({ params }: { params: Promise<{ code: string }> }) {
  const { code } = await params

  return (
    <>
      <SetPageTitle title="Notificaciones" />
      <NotificationEventScreen code={decodedCode(code)} />
    </>
  )
}
