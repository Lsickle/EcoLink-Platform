import { render, screen, waitFor, within } from '@testing-library/react'
import { beforeEach, describe, expect, test, vi } from 'vitest'
import { RateLimitError } from 'app/lib/api-client'
import { CertificateNotFoundError, type PublicCertificateVerification } from 'app/features/public/certificateVerificationApi'
import { CertificateVerificationScreen } from './CertificateVerificationScreen'

const verifyMock = vi.fn()

vi.mock('app/features/public/certificateVerificationApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/public/certificateVerificationApi')>()
  return { ...actual, verifyCertificate: (...args: unknown[]) => verifyMock(...args) }
})

// La pantalla es pública: no debe depender de la sesión.
vi.mock('app/provider/auth', () => ({
  useAuth: () => {
    throw new Error('La verificación pública no debe usar la sesión.')
  },
  useRequireAuth: () => {
    throw new Error('La verificación pública no debe usar la sesión.')
  },
}))

function verification(overrides: Partial<PublicCertificateVerification> = {}): PublicCertificateVerification {
  return {
    certificate_code: 'CER-2026-000001',
    status: 'VALID',
    issued_at: '2026-11-23T15:30:00Z',
    // Spec 029 (contracts §5, Clarification 10): emisión con hora de Bogotá; sin vencimiento.
    issued_at_label: '23/11/2026 10:30',
    generator_name: 'Generador Andes S.A.S.',
    gestor_name: 'Veolia',
    items: [
      { waste_name: 'Aceite usado', quantity_kg: '120.500', treated_from: '2026-11-21', treated_until: '2026-11-22' },
      { waste_name: 'Trapos contaminados', quantity_kg: '30.000', treated_from: '2026-11-21', treated_until: null },
    ],
    replaced_by_url: null,
    ...overrides,
  }
}

// Spec 021 (T037, US4, FR-023–FR-025, contracts §9).
describe('CertificateVerificationScreen (T037)', () => {
  beforeEach(() => {
    verifyMock.mockReset()
  })

  test('vigente: estado en verde, número, fechas, generador, gestor y tabla de residuos', async () => {
    verifyMock.mockResolvedValue(verification())
    render(<CertificateVerificationScreen token="tok-123" />)
    await waitFor(() => expect(verifyMock).toHaveBeenCalledWith('tok-123'))
    const status = await screen.findByRole('status', { name: /^Certificado / })
    expect(status).toHaveTextContent('Certificado vigente')
    expect(status).toHaveAttribute('data-state', 'VALID')
    expect(screen.getByRole('heading', { name: 'CER-2026-000001' })).toBeInTheDocument()
    expect(screen.getByText('Generador Andes S.A.S.')).toBeInTheDocument()
    expect(screen.getByText('Veolia')).toBeInTheDocument()
    expect(screen.getByText('23/11/2026 10:30')).toBeInTheDocument()
    expect(screen.queryByText('Vence el')).not.toBeInTheDocument()
    const table = screen.getByRole('table', { name: 'Residuos certificados' })
    expect(within(table).getAllByRole('columnheader').map((cell) => cell.textContent)).toEqual(['Residuo', 'Cantidad', 'Tratado desde', 'Tratado hasta'])
    const first = within(table).getByRole('row', { name: /Aceite usado/ })
    expect(first).toHaveTextContent('120,5 kg')
    expect(first).toHaveTextContent('21/11/2026')
    expect(first).toHaveTextContent('22/11/2026')
    expect(within(table).getByRole('row', { name: /Trapos/ })).toHaveTextContent('—')
  })

  test('revocado', async () => {
    verifyMock.mockResolvedValue(verification({ status: 'REVOKED' }))
    render(<CertificateVerificationScreen token="tok" />)
    const status = await screen.findByRole('status', { name: /^Certificado / })
    expect(status).toHaveTextContent('Certificado revocado')
    expect(status).toHaveTextContent('ya no es válido')
  })

  test('reemplazado: enlace a la versión vigente', async () => {
    verifyMock.mockResolvedValue(verification({ status: 'REPLACED', replaced_by_url: 'https://app.ecolink.co/verificar/tok-nuevo' }))
    render(<CertificateVerificationScreen token="tok" />)
    expect(await screen.findByRole('status', { name: /^Certificado / })).toHaveTextContent('Certificado reemplazado')
    expect(screen.getByRole('link', { name: 'Ver el certificado vigente' })).toHaveAttribute('href', 'https://app.ecolink.co/verificar/tok-nuevo')
  })

  test('reemplazado: una URL que no es http(s) no se enlaza', async () => {
    verifyMock.mockResolvedValue(verification({ status: 'REPLACED', replaced_by_url: 'javascript:alert(1)' }))
    render(<CertificateVerificationScreen token="tok" />)
    await screen.findByRole('status', { name: /^Certificado / })
    expect(screen.queryByRole('link', { name: 'Ver el certificado vigente' })).not.toBeInTheDocument()
  })

  test('spec 029 sin issued_at_label (respuesta anterior) usa la fecha de emisión', async () => {
    verifyMock.mockResolvedValue(verification({ issued_at_label: undefined }))
    render(<CertificateVerificationScreen token="tok" />)
    await screen.findByRole('status', { name: /^Certificado / })
    expect(screen.getByText('23/11/2026')).toBeInTheDocument()
  })

  test('no encontrado: mismo mensaje para cualquier token inválido, sin datos', async () => {
    verifyMock.mockRejectedValue(new CertificateNotFoundError())
    render(<CertificateVerificationScreen token="malo" />)
    const status = await screen.findByRole('status', { name: /^Certificado / })
    expect(status).toHaveTextContent('Certificado no encontrado')
    expect(status).toHaveTextContent('El código de verificación no corresponde a ningún certificado emitido')
    expect(screen.queryByRole('table')).not.toBeInTheDocument()
  })

  test('429: pide esperar', async () => {
    verifyMock.mockRejectedValue(new RateLimitError(45))
    render(<CertificateVerificationScreen token="tok" />)
    expect(await screen.findByRole('alert')).toHaveTextContent('Se hicieron demasiadas consultas. Espere unos 45 segundos y vuelva a intentarlo.')
  })

  test('otro error: mensaje genérico', async () => {
    verifyMock.mockRejectedValue(new Error('No pudimos verificar el certificado en este momento. Intenta de nuevo más tarde.'))
    render(<CertificateVerificationScreen token="tok" />)
    expect(await screen.findByRole('alert')).toHaveTextContent('No pudimos verificar el certificado en este momento')
  })
})
