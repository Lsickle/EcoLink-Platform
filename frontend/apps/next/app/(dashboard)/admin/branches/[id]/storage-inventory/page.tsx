import type { Metadata } from 'next'
import { SetPageTitle } from '@/components/page-title'
import { StorageInventoryScreen } from '@/features/admin/storage-inventory/StorageInventoryScreen'

export const metadata: Metadata = { title: 'Inventario de almacenamiento' }

// Spec 027 (T018, FR-016): mapa del inventario de la sede, a pantalla completa.
export default async function BranchStorageInventoryPage({ params }: { params: Promise<{ id: string }> }) {
  const { id } = await params

  return (
    <>
      <SetPageTitle title="Inventario de almacenamiento" />
      <StorageInventoryScreen branchId={id} />
    </>
  )
}
