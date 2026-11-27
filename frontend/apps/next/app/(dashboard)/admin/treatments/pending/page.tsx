import type { Metadata } from 'next'
import { SetPageTitle } from '@/components/page-title'
import { TreatmentPendingScreen } from '@/features/admin/treatments/TreatmentPendingScreen'
import { treatmentPendingUrlState } from '@/features/admin/treatments/treatmentFormat'

// Spec 025 (T012, US1, FR-001, FR-002, contracts §1): residuos pendientes de
// tratar del gestor. Filtros en
// `?branch_id=&treatment_id=&generator_organization_id=&received_from=&received_to=&page=`.
export const metadata: Metadata = { title: 'Pendientes de tratar' }

export default async function TreatmentPendingPage({ searchParams }: { searchParams: Promise<Record<string, string | string[] | undefined>> }) {
  const { filters, page } = treatmentPendingUrlState(await searchParams)

  return (
    <>
      <SetPageTitle title="Pendientes de tratar" />
      <TreatmentPendingScreen initialFilters={filters} initialPage={page} />
    </>
  )
}
