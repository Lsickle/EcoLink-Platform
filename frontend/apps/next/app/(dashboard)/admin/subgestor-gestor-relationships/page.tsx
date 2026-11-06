import type { Metadata } from 'next'
import { SetPageTitle } from '@/components/page-title'
import { SubgestorGestorRelationshipsListScreen } from '@/features/admin/SubgestorGestorRelationshipsListScreen'
import { StaffOnlyLinkListGate } from '@/features/admin/linked-organizations/StaffOnlyLinkListGate'

export const metadata: Metadata = { title: 'Gestores/Subgestores Vinculados' }

export default function AdminSubgestorGestorRelationshipsPage() {
  return (
    <>
      <SetPageTitle title="Gestores/Subgestores Vinculados" />
      {/* Solo staff; un no-staff va a su perspectiva (post spec 007). */}
      <StaffOnlyLinkListGate list="subgestor_gestor">
        <SubgestorGestorRelationshipsListScreen />
      </StaffOnlyLinkListGate>
    </>
  )
}
