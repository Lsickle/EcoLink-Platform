import type { Metadata } from 'next'
import { SetPageTitle } from '@/components/page-title'
import { MyRoutesScreen } from '@/features/admin/collection-routes/MyRoutesScreen'

export const metadata: Metadata = { title: 'Mis recorridos' }

// Spec 014 (US3, T055): recorridos asignados al Conductor/Auxiliar.
export default function AdminMyRoutesPage() {
  return (
    <>
      <SetPageTitle title="Mis recorridos" />
      <MyRoutesScreen />
    </>
  )
}
