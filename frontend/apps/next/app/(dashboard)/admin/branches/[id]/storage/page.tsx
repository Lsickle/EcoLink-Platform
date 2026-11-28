import type { Metadata } from 'next'
import { SetPageTitle } from '@/components/page-title'
import { StorageDesignerScreen } from '@/features/admin/storage/StorageDesignerScreen'

export const metadata: Metadata = { title: 'Áreas de almacenamiento' }

// Spec 026 (Clarification 9, FR-006): página aparte del detalle de la sede.
export default async function BranchStorageAreasPage({ params }: { params: Promise<{ id: string }> }) {
  const { id } = await params

  return (
    <>
      <SetPageTitle title="Áreas de almacenamiento" />
      <StorageDesignerScreen branchId={id} />
    </>
  )
}
