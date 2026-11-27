import type { Metadata } from 'next'
import { SetPageTitle } from '@/components/page-title'
import { MailHistoryDetailScreen } from '@/features/admin/mail-history/MailHistoryDetailScreen'

// Spec 024 (T013/T016, US2–US3, contracts §2–§4): detalle de un correo con su
// evidencia de envío y el reenvío, solo staff.
export const metadata: Metadata = { title: 'Correo enviado' }

export default async function AdminMailHistoryDetailPage({ params }: { params: Promise<{ uuid: string }> }) {
  const { uuid } = await params

  return (
    <>
      <SetPageTitle title="Historial de correos" />
      <MailHistoryDetailScreen key={uuid} uuid={uuid} />
    </>
  )
}
