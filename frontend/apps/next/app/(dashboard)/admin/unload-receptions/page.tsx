import type { Metadata } from 'next'
import { SetPageTitle } from '@/components/page-title'
import { UnloadReceptionsListScreen } from '@/features/admin/unload-receptions/UnloadReceptionsListScreen'

// Spec 015 (T032, US2): recepciones de la planta que opera en EcoLink.
export const metadata: Metadata = { title: 'Recepciones por registrar' }

export default function AdminUnloadReceptionsPage() {
  return (
    <>
      <SetPageTitle title="Recepciones por registrar" />
      <UnloadReceptionsListScreen />
    </>
  )
}
