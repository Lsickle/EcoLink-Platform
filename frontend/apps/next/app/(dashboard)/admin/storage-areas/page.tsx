import type { Metadata } from 'next'
import { SetPageTitle } from '@/components/page-title'
import { StorageBranchesScreen } from '@/features/admin/storage/StorageBranchesScreen'

export const metadata: Metadata = { title: 'Áreas de almacenamiento' }

// Spec 026 (FR-013): entrada del menú; lista las sedes con enlace a su editor.
export default function StorageAreasPage() {
  return (
    <>
      <SetPageTitle title="Áreas de almacenamiento" />
      <StorageBranchesScreen />
    </>
  )
}
