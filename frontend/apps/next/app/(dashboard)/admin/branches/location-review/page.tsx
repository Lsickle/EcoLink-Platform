import type { Metadata } from 'next'
import { SetPageTitle } from '@/components/page-title'
import { LocationReviewScreen } from '@/features/admin/branch-geolocation/LocationReviewScreen'

export const metadata: Metadata = { title: 'Sedes por confirmar' }

// Spec 012b (US6-2, T114): sedes sin ubicación confirmada, propias y de clientes.
export default function AdminBranchLocationReviewPage() {
  return (
    <>
      <SetPageTitle title="Sedes por confirmar" />
      <LocationReviewScreen />
    </>
  )
}
