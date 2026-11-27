import type { Metadata } from 'next'
import { SetPageTitle } from '@/components/page-title'
import { NotificationEventsListScreen } from '@/features/admin/notification-events/NotificationEventsListScreen'
import { notificationEventUrlFilters } from '@/features/admin/notification-events/notificationEventFormat'

// Spec 023 (T021, US5, FR-001, contracts §1): avisos de la bandeja agrupados
// por módulo, solo staff. Filtros en `?category=&active=1|0&criticality=`.
export const metadata: Metadata = { title: 'Notificaciones' }

export default async function AdminNotificationEventsPage({
  searchParams,
}: {
  searchParams: Promise<{ category?: string | string[]; active?: string | string[]; criticality?: string | string[] }>
}) {
  const filters = notificationEventUrlFilters(await searchParams)

  return (
    <>
      <SetPageTitle title="Notificaciones" />
      <NotificationEventsListScreen initialFilters={filters} />
    </>
  )
}
