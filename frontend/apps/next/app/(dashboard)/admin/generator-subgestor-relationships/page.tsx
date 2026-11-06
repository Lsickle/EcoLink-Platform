import type { Metadata } from 'next'
import { SetPageTitle } from '@/components/page-title'
import { GeneratorSubgestorRelationshipsListScreen } from '@/features/admin/GeneratorSubgestorRelationshipsListScreen'
import { StaffOnlyLinkListGate } from '@/features/admin/linked-organizations/StaffOnlyLinkListGate'

export const metadata: Metadata = { title: 'Generadores por Subgestor' }

export default function AdminGeneratorSubgestorRelationshipsPage() {
  return (
    <>
      <SetPageTitle title="Generadores por Subgestor" />
      {/* Solo staff; un no-staff va a su perspectiva (post spec 007). */}
      <StaffOnlyLinkListGate list="generator_subgestor">
        <GeneratorSubgestorRelationshipsListScreen />
      </StaffOnlyLinkListGate>
    </>
  )
}
