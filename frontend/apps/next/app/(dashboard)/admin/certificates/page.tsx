import type { Metadata } from 'next'
import { SetPageTitle } from '@/components/page-title'
import { CertificatesInboxScreen } from '@/features/admin/certificates/CertificatesInboxScreen'
import { certificateUrlTab } from '@/features/admin/certificates/certificateFormat'

// Spec 021 (T030, US2, FR-017, FR-018, contracts §1): bandeja de certificados.
export const metadata: Metadata = { title: 'Certificados' }

// `?tab=`: una pestaña desconocida se ignora; la pantalla usa la primera de la perspectiva.
export default async function AdminCertificatesPage({ searchParams }: { searchParams: Promise<{ tab?: string | string[] }> }) {
  const { tab } = await searchParams

  return (
    <>
      <SetPageTitle title="Certificados" />
      <CertificatesInboxScreen initialTab={certificateUrlTab(tab)} />
    </>
  )
}
