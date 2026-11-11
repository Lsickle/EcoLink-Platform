import type { Metadata } from 'next'
import { SetPageTitle } from '@/components/page-title'
import { RetentionExpiredListScreen } from '@/features/admin/manifest-loads/RetentionExpiredListScreen'

export const metadata: Metadata = { title: 'Manifiestos con conservación vencida' }

// Spec 013 (FR-022, US6): solo personal de EcoLink.
export default function AdminManifestLoadsRetentionExpiredPage() {
  return (
    <>
      <SetPageTitle title="Manifiestos con conservación vencida" />
      <RetentionExpiredListScreen />
    </>
  )
}
