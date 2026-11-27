import type { Metadata } from 'next'
import { SetPageTitle } from '@/components/page-title'
import { TreatmentExecutionsListScreen } from '@/features/admin/treatments/TreatmentExecutionsListScreen'
import { treatmentExecutionsUrlState } from '@/features/admin/treatments/treatmentFormat'

// Spec 025 (T019, US4, FR-015, contracts §2): tratamientos del gestor.
// Filtros en `?status=&branch_id=&treatment_id=&from=&to=&page=`.
export const metadata: Metadata = { title: 'Tratamientos' }

export default async function TreatmentExecutionsPage({ searchParams }: { searchParams: Promise<Record<string, string | string[] | undefined>> }) {
  const { filters, page } = treatmentExecutionsUrlState(await searchParams)

  return (
    <>
      <SetPageTitle title="Tratamientos" />
      <TreatmentExecutionsListScreen initialFilters={filters} initialPage={page} />
    </>
  )
}
