import type { Metadata } from 'next'
import { SetPageTitle } from '@/components/page-title'
import { GeneratorGestorRelationshipsListScreen } from '@/features/admin/GeneratorGestorRelationshipsListScreen'
import { StaffOnlyLinkListGate } from '@/features/admin/linked-organizations/StaffOnlyLinkListGate'

export const metadata: Metadata = { title: 'Generadores por Gestor' }

export default function AdminGeneratorGestorRelationshipsPage() {
  return (
    <>
      <SetPageTitle title="Generadores por Gestor" />
      {/* Solo staff; un no-staff va a su perspectiva (post spec 007). */}
      <StaffOnlyLinkListGate list="generator_gestor">
        <GeneratorGestorRelationshipsListScreen />
      </StaffOnlyLinkListGate>
    </>
  )
}
