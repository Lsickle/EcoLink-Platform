import type { Metadata } from 'next'
import { SetPageTitle } from '@/components/page-title'
import { CollectionRouteEditorScreen } from '@/features/admin/collection-routes/CollectionRouteEditorScreen'

export const metadata: Metadata = { title: 'Recorrido de recolección' }

// Spec 012 (US1, research R10): editor del recorrido; al Gestor de la cadena
// le llega la vista de solo lectura (FR-016).
export default async function AdminCollectionRouteDetailPage({ params }: { params: Promise<{ id: string }> }) {
  const { id } = await params

  return (
    <>
      <SetPageTitle title="Recorrido de recolección" />
      <CollectionRouteEditorScreen routeId={id} />
    </>
  )
}
