import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { beforeEach, describe, expect, test, vi } from 'vitest'
import { NotFoundError } from 'app/lib/api-client'
import { MailHistoryDetailScreen } from './MailHistoryDetailScreen'
import { MAIL_HTML_CSP, mailHtmlDocument } from './mailHistoryFormat'
import { mailDetail } from './mailHistoryTestFixtures'

const getMock = vi.fn()
const htmlMock = vi.fn()
const resendMock = vi.fn()
vi.mock('app/features/admin/mailHistoryApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/mailHistoryApi')>()
  return {
    ...actual,
    getMailHistoryEntry: (...args: unknown[]) => getMock(...args),
    fetchMailHistoryHtml: (...args: unknown[]) => htmlMock(...args),
    resendMail: (...args: unknown[]) => resendMock(...args),
  }
})

const useRequireAuthMock = vi.fn()
vi.mock('app/provider/auth', () => ({
  useRequireAuth: (...args: unknown[]) => useRequireAuthMock(...args),
}))

async function renderScreen(uuid = 'mail-1') {
  render(<MailHistoryDetailScreen uuid={uuid} />)
  await waitFor(() => expect(getMock).toHaveBeenCalled())
  await act(async () => {})
}

async function click(element: HTMLElement) {
  await act(async () => {
    fireEvent.click(element)
  })
}

// Spec 024 (T013, US2, FR-002, FR-003, FR-008, contracts §2–§3; T016, US3).
describe('MailHistoryDetailScreen', () => {
  beforeEach(() => {
    getMock.mockReset().mockResolvedValue(mailDetail())
    htmlMock.mockReset().mockResolvedValue('<p>Hola <b>Ana</b></p>')
    resendMock.mockReset()
    useRequireAuthMock.mockReset().mockReturnValue({ isAuthorized: true, user: { id: 1, is_platform_staff: true, permissions: [] }, isLoading: false })
  })

  test('spec 024 FR-013 exige notifications.history.read y ser staff; pide el correo por uuid', async () => {
    await renderScreen('mail-1')
    expect(useRequireAuthMock).toHaveBeenCalledWith('notifications.history.read', { requirePlatformStaff: true })
    expect(getMock).toHaveBeenCalledWith('mail-1')
  })

  test('spec 024 FR-008 muestra asunto, destinatario, organización, estado, tipo y el texto del correo', async () => {
    await renderScreen()

    expect(screen.getByRole('heading', { level: 2, name: 'Solicitud SC-2026-000001 enviada' })).toBeInTheDocument()
    const summary = screen.getByRole('region', { name: 'Datos del correo' })
    expect(within(summary).getByText('Ana Pérez')).toBeInTheDocument()
    expect(within(summary).getByText('ana@generador.co')).toBeInTheDocument()
    expect(within(summary).getByText('Generador Andes')).toBeInTheDocument()
    expect(within(summary).getByText('Solicitud de Cargue enviada')).toBeInTheDocument()
    expect(within(summary).getByText('Avisos de negocio')).toBeInTheDocument()
    expect(screen.getAllByText('Enviado').length).toBeGreaterThan(0)
    expect(screen.getByRole('region', { name: 'Texto del correo' })).toHaveTextContent('La solicitud SC-2026-000001 fue enviada.')
    expect(screen.getByRole('link', { name: 'Volver al historial' })).toHaveAttribute('href', '/admin/mail-history')
    expect(screen.queryByRole('note')).not.toBeInTheDocument()
  })

  test('spec 024 FR-008 el HTML se ve a pedido en un iframe sandbox sin scripts', async () => {
    await renderScreen()

    expect(screen.queryByTitle('Correo tal como salió')).not.toBeInTheDocument()
    await click(screen.getByRole('button', { name: 'Ver el correo tal como salió' }))

    expect(htmlMock).toHaveBeenCalledWith('mail-1')
    const frame = await screen.findByTitle('Correo tal como salió')
    expect(frame.tagName).toBe('IFRAME')
    expect(frame).toHaveAttribute('sandbox', '')
    expect(frame.getAttribute('srcdoc')).toContain('<p>Hola <b>Ana</b></p>')
    expect(frame.getAttribute('srcdoc')).toContain(MAIL_HTML_CSP)

    await click(screen.getByRole('button', { name: 'Ocultar el correo' }))
    expect(screen.queryByTitle('Correo tal como salió')).not.toBeInTheDocument()
  })

  test('spec 024 Clarification 13 un aviso de negocio sin HTML explica que la copia con formato se conserva 90 días', async () => {
    getMock.mockResolvedValue(mailDetail({ html_available: false }))
    await renderScreen()
    expect(screen.queryByRole('button', { name: 'Ver el correo tal como salió' })).not.toBeInTheDocument()
    expect(screen.getByRole('region', { name: 'Texto del correo' })).toHaveTextContent('La copia con formato se conserva 90 días.')
  })

  test('spec 024 FR-003 un correo de cuenta y seguridad avisa que se ocultan enlaces y códigos y no ofrece HTML', async () => {
    getMock.mockResolvedValue(
      mailDetail({
        category: 'ACCOUNT',
        mail_type: 'account.password_recovery_code',
        mail_type_label: 'Código de recuperación de contraseña',
        text_body: 'Tu código es ••••',
        html_available: true,
        can_resend: false,
        resend_blocked_reason: 'NOT_RESENDABLE',
      })
    )
    await renderScreen()

    expect(screen.getByRole('note')).toHaveTextContent('Los enlaces y códigos de este correo se ocultan por seguridad.')
    expect(screen.queryByRole('button', { name: 'Ver el correo tal como salió' })).not.toBeInTheDocument()
    expect(screen.queryByText('La copia con formato se conserva 90 días.')).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Reenviar' })).not.toBeInTheDocument()
    expect(screen.getByText('Los correos de cuenta y seguridad no se reenvían; el usuario debe pedir uno nuevo.')).toBeInTheDocument()
  })

  test('spec 024 FR-001 lista los adjuntos con nombre, tipo, tamaño legible y huella abreviada', async () => {
    getMock.mockResolvedValue(
      mailDetail({
        attachments: [{ name: 'MC-2026-000004.pdf', mime: 'application/pdf', size: 1572864, sha256: 'a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6e7f8a9b0c1d2e3f4a5b6c7d8e9f0a1b2' }],
      })
    )
    await renderScreen()

    const attachments = screen.getByRole('region', { name: 'Adjuntos' })
    const row = within(attachments).getByRole('cell', { name: 'MC-2026-000004.pdf' }).closest('tr') as HTMLElement
    expect(row).toHaveTextContent('application/pdf')
    expect(row).toHaveTextContent('1,5 MB')
    const hash = within(row).getByText('a1b2c3d4e5f6…')
    expect(hash).toHaveAttribute('title', 'a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6e7f8a9b0c1d2e3f4a5b6c7d8e9f0a1b2')
  })

  test('sin adjuntos lo dice', async () => {
    await renderScreen()
    expect(screen.getByRole('region', { name: 'Adjuntos' })).toHaveTextContent('Este correo no llevó adjuntos.')
  })

  test('spec 024 FR-002 muestra la línea de tiempo y el último error', async () => {
    getMock.mockResolvedValue(
      mailDetail({
        status: 'FAILED',
        last_error: 'Connection refused',
        deliveries: [
          { event_type: 'ATTEMPT', attempt: 1, occurred_at: '2026-11-26T10:00:05-05:00', external_message_id: null, error_message: null, unconfirmed: false },
          { event_type: 'FAILED', attempt: 1, occurred_at: '2026-11-26T10:00:10-05:00', external_message_id: null, error_message: 'Connection refused', unconfirmed: false },
        ],
      })
    )
    await renderScreen()

    expect(within(screen.getByRole('list', { name: 'Línea de tiempo de envío' })).getAllByRole('listitem')).toHaveLength(2)
    expect(within(screen.getByRole('region', { name: 'Datos del correo' })).getByText('Connection refused')).toBeInTheDocument()
  })

  test('spec 024 FR-008 enlaza al envío original y a los reenvíos', async () => {
    getMock.mockResolvedValue(
      mailDetail({
        is_resend: true,
        parent: { uuid: 'mail-0', created_at: '2026-11-25T09:00:00-05:00' },
        resends: [{ uuid: 'mail-5', created_at: '2026-11-26T11:00:00-05:00', status: 'QUEUED' }],
      })
    )
    await renderScreen()

    const links = screen.getByRole('region', { name: 'Envíos relacionados' })
    expect(within(links).getByRole('link', { name: /Envío original/ })).toHaveAttribute('href', '/admin/mail-history/mail-0')
    const resend = within(links).getByRole('link', { name: /Reenvío del/ })
    expect(resend).toHaveAttribute('href', '/admin/mail-history/mail-5')
    expect(within(links).getByText('En cola')).toBeInTheDocument()
  })

  test('spec 024 FR-009 tras reenviar avisa, enlaza a la entrada nueva y recarga el detalle', async () => {
    resendMock.mockResolvedValue({ uuid: 'mail-9' })
    await renderScreen()
    getMock.mockResolvedValue(mailDetail({ resends: [{ uuid: 'mail-9', created_at: '2026-11-26T11:00:00-05:00', status: 'QUEUED' }] }))

    await click(screen.getByRole('button', { name: 'Reenviar' }))
    await click(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'Reenviar' }))

    const status = await screen.findByRole('status')
    expect(status).toHaveTextContent('El reenvío quedó en cola.')
    expect(within(status).getByRole('link', { name: 'Ver el envío nuevo' })).toHaveAttribute('href', '/admin/mail-history/mail-9')
    await waitFor(() => expect(getMock).toHaveBeenCalledTimes(2))
  })

  test('spec 024 FR-013 un 404 se muestra como correo inexistente', async () => {
    getMock.mockRejectedValue(new NotFoundError('No encontrado.'))
    await renderScreen()
    expect(await screen.findByRole('alert')).toHaveTextContent('Este correo no existe.')
  })
})

// Spec 024 (contracts §3): el HTML va en `srcDoc` con la misma CSP que manda la API.
describe('mailHtmlDocument', () => {
  test('spec 024 revisión de seguridad: CSP sin imágenes remotas, sin formularios ni <base>', () => {
    expect(MAIL_HTML_CSP).toBe("default-src 'none'; img-src data:; style-src 'unsafe-inline'; form-action 'none'; base-uri 'none'")
  })

  test('antepone la CSP restrictiva', () => {
    const doc = mailHtmlDocument('<html><body>x</body></html>')
    expect(doc.startsWith(`<meta http-equiv="Content-Security-Policy" content="${MAIL_HTML_CSP}">`)).toBe(true)
    expect(doc).toContain('<body>x</body>')
  })
})
