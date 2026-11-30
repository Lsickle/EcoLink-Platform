import { render, screen, waitFor } from '@testing-library/react'
import { describe, expect, test, vi } from 'vitest'
import { AuthProvider } from 'app/provider/auth'
import VerifyCertificatePage from '@/app/verificar/[token]/page'

const meMock = vi.fn()
const verifyMock = vi.fn()

vi.mock('app/features/auth/api', () => ({
  me: (...args: unknown[]) => meMock(...args),
  logout: vi.fn(),
}))

vi.mock('solito/navigation', () => ({
  useRouter: () => ({ replace: vi.fn(), push: vi.fn() }),
  usePathname: () => '/verificar/tok-123',
}))

vi.mock('app/features/public/certificateVerificationApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/public/certificateVerificationApi')>()
  return { ...actual, verifyCertificate: (...args: unknown[]) => verifyMock(...args) }
})

// Spec 021 (privacidad, FR-023–FR-025): la página pública se monta dentro del
// AuthProvider del layout raíz, pero no debe consultar la sesión (GET
// /api/user): el visitante es anónimo y no debe recibir cookies de sesión.
describe('/verificar/[token]: sin consulta de sesión', () => {
  test('cargar la página no llama a GET /api/user', async () => {
    verifyMock.mockResolvedValue({
      certificate_code: 'CER-2026-000001',
      status: 'VALID',
      issued_at: '2026-11-23T15:30:00Z',
      issued_at_label: '23/11/2026 10:30',
      generator_name: 'Generador Andes S.A.S.',
      gestor_name: 'Veolia',
      items: [],
      replaced_by_url: null,
    })
    const page = await VerifyCertificatePage({ params: Promise.resolve({ token: 'tok-123' }) })
    render(<AuthProvider>{page}</AuthProvider>)
    await waitFor(() => expect(verifyMock).toHaveBeenCalledWith('tok-123'))
    expect(await screen.findByText('CER-2026-000001')).toBeInTheDocument()
    expect(meMock).not.toHaveBeenCalled()
  })
})
