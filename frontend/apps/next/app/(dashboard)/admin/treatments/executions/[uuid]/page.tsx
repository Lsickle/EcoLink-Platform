import type { Metadata } from 'next'
import { SetPageTitle } from '@/components/page-title'
import { TreatmentExecutionScreen } from '@/features/admin/treatments/TreatmentExecutionScreen'

// Spec 025 (T013, US2, US4, FR-003–FR-010, FR-015, contracts §4–§8): detalle
// de un tratamiento (registro, finalización, anulación e historial).
export const metadata: Metadata = { title: 'Tratamiento' }

export default async function TreatmentExecutionPage({ params }: { params: Promise<{ uuid: string }> }) {
  const { uuid } = await params

  return (
    <>
      <SetPageTitle title="Tratamiento" />
      <TreatmentExecutionScreen uuid={uuid} />
    </>
  )
}
