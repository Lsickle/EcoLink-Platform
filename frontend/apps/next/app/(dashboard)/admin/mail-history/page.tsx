import type { Metadata } from 'next'
import { SetPageTitle } from '@/components/page-title'
import { MailHistoryListScreen } from '@/features/admin/mail-history/MailHistoryListScreen'
import { mailHistoryUrlState } from '@/features/admin/mail-history/mailHistoryFormat'

// Spec 024 (T012, US1, FR-007, contracts §1): historial de correos, solo staff.
// Filtros en `?status=&category=&mail_type=&organization_id=&recipient=&from=&to=&q=&page=`.
export const metadata: Metadata = { title: 'Historial de correos' }

export default async function AdminMailHistoryPage({ searchParams }: { searchParams: Promise<Record<string, string | string[] | undefined>> }) {
  const { filters, page } = mailHistoryUrlState(await searchParams)

  return (
    <>
      <SetPageTitle title="Historial de correos" />
      <MailHistoryListScreen initialFilters={filters} initialPage={page} />
    </>
  )
}
