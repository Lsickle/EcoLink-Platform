import type { Metadata } from 'next'
import { SetPageTitle } from '@/components/page-title'
import { CarrierUnloadFollowUpScreen } from '@/features/admin/unload-receptions/CarrierUnloadFollowUpScreen'

// Spec 015 (T035, US4, FR-013, FR-014b): seguimiento de Logística del transportador.
export const metadata: Metadata = { title: 'Descargues por resolver' }

export default function AdminCarrierUnloadFollowUpPage() {
  return (
    <>
      <SetPageTitle title="Descargues por resolver" />
      <CarrierUnloadFollowUpScreen />
    </>
  )
}
