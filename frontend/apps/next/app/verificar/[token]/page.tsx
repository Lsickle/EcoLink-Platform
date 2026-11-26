import type { Metadata } from 'next'
import { AuthLayout } from '@/features/auth/AuthLayout'
import { CertificateVerificationScreen } from '@/features/public/CertificateVerificationScreen'

// Spec 021 (T037, US4, FR-023–FR-025, contracts §9): verificación pública del
// QR del certificado. Fuera de `(dashboard)`: sin sesión ni menú. No se indexa
// (el backend además manda `X-Robots-Tag: noindex`).
export const metadata: Metadata = {
  title: 'Verificación de certificado',
  robots: { index: false, follow: false },
  referrer: 'no-referrer',
}

/** Un `%` suelto no debe romper la página: se usa tal cual y el backend responde 404. */
function safeDecode(value: string): string {
  try {
    return decodeURIComponent(value)
  } catch {
    return value
  }
}

export default async function VerifyCertificatePage({ params }: { params: Promise<{ token: string }> }) {
  const { token } = await params

  return (
    <AuthLayout>
      <CertificateVerificationScreen token={safeDecode(token)} />
    </AuthLayout>
  )
}
