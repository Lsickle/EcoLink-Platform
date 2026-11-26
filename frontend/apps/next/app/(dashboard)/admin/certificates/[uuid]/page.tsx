import type { Metadata } from 'next'
import { SetPageTitle } from '@/components/page-title'
import { CertificateScreen } from '@/features/admin/certificates/CertificateScreen'

// Spec 021 (T021/T029, US1/US2): detalle del certificado (borrador, emitido o
// revocado). Enlace de los correos de entrega (FR-016).
export const metadata: Metadata = { title: 'Certificado' }

export default async function AdminCertificatePage({ params }: { params: Promise<{ uuid: string }> }) {
  const { uuid } = await params

  return (
    <>
      <SetPageTitle title="Certificado" />
      <CertificateScreen uuid={uuid} />
    </>
  )
}
