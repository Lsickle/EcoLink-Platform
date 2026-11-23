import type { Metadata } from 'next'
import { SetPageTitle } from '@/components/page-title'
import { ConciliationDetailScreen } from '@/features/admin/conciliations/ConciliationDetailScreen'

// Spec 019 (T020, US1/US4, FR-021): detalle de una conciliación de pesos.
export const metadata: Metadata = { title: 'Conciliación de pesos' }

export default async function AdminConciliationDetailPage({ params }: { params: Promise<{ uuid: string }> }) {
  const { uuid } = await params

  return (
    <>
      <SetPageTitle title="Conciliación de pesos" />
      <ConciliationDetailScreen uuid={uuid} />
    </>
  )
}
