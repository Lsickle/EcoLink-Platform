import type { Metadata } from 'next'
import { SetPageTitle } from '@/components/page-title'
import { MyUnloadTolerancesScreen } from '@/features/admin/my-organization/MyUnloadTolerancesScreen'

// Spec 015 (US5, FR-009, contracts §3): tolerancia de descargue de la organización propia.
export const metadata: Metadata = { title: 'Tolerancia de descargue' }

export default function MyUnloadTolerancePage() {
  return (
    <>
      <SetPageTitle title="Tolerancia de descargue" />
      <MyUnloadTolerancesScreen />
    </>
  )
}
