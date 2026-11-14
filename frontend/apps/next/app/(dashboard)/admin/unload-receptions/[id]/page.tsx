import type { Metadata } from 'next'
import { SetPageTitle } from '@/components/page-title'
import { UnloadReceptionDetailScreen } from '@/features/admin/unload-receptions/UnloadReceptionDetailScreen'

// Spec 015 (T032, US2): pesaje de la planta, diferencia, tolerancia y corrección.
export const metadata: Metadata = { title: 'Recepción de descargue' }

export default async function AdminUnloadReceptionDetailPage({ params }: { params: Promise<{ id: string }> }) {
  const { id } = await params

  return (
    <>
      <SetPageTitle title="Recepción de descargue" />
      <UnloadReceptionDetailScreen receptionId={id} />
    </>
  )
}
