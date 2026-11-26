import type { Metadata } from 'next'
import { SetPageTitle } from '@/components/page-title'
import { NotificationsScreen } from '@/features/notifications/NotificationsScreen'
import { notificationUrlStatus } from '@/features/notifications/notificationFormat'

// Spec 022 (T019, US3, FR-010–FR-012, contracts §2): bandeja de notificaciones
// del usuario. Sin ítem en el menú lateral (decisión del usuario): se llega
// desde "Ver todas" de la campana.
export const metadata: Metadata = { title: 'Notificaciones' }

// `?status=`: uno desconocido se ignora y queda "Activas".
export default async function AdminNotificationsPage({ searchParams }: { searchParams: Promise<{ status?: string | string[] }> }) {
  const { status } = await searchParams

  return (
    <>
      <SetPageTitle title="Notificaciones" />
      <NotificationsScreen initialStatus={notificationUrlStatus(status)} />
    </>
  )
}
