import type { Metadata } from 'next'
import { SetPageTitle } from '@/components/page-title'
import { StorageBranchesScreen } from '@/features/admin/storage/StorageBranchesScreen'

export const metadata: Metadata = { title: 'Inventario de almacenamiento' }

// Spec 027 (T018): entrada del menú; lista las sedes con enlace a su inventario.
export default function StorageInventoryBranchesPage() {
  return (
    <>
      <SetPageTitle title="Inventario de almacenamiento" />
      <StorageBranchesScreen target="inventory" />
    </>
  )
}
