import type { Metadata } from 'next'
import { SetPageTitle } from '@/components/page-title'
import { ConciliationGroupScreen } from '@/features/admin/conciliations/ConciliationGroupScreen'

// Spec 019 (T019, US1, research R11): comparativo y apertura de la conciliación de un grupo.
export const metadata: Metadata = { title: 'Conciliación de pesos' }

export default async function AdminConciliationGroupPage({ params }: { params: Promise<{ groupId: string }> }) {
  const { groupId } = await params

  return (
    <>
      <SetPageTitle title="Conciliación de pesos" />
      <ConciliationGroupScreen groupId={groupId} />
    </>
  )
}
