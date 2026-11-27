import { act, fireEvent, render, screen, within } from '@testing-library/react'
import { beforeEach, describe, expect, test, vi } from 'vitest'
import { ApiValidationError, RateLimitError } from 'app/lib/api-client'
import { ResendMailButton } from './ResendMailButton'
import { mailDetail } from './mailHistoryTestFixtures'

const resendMock = vi.fn()
vi.mock('app/features/admin/mailHistoryApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/mailHistoryApi')>()
  return { ...actual, resendMail: (...args: unknown[]) => resendMock(...args) }
})

async function click(element: HTMLElement) {
  await act(async () => {
    fireEvent.click(element)
  })
}

// Spec 024 (T016, US3, FR-009–FR-011, contracts §4).
describe('ResendMailButton', () => {
  beforeEach(() => {
    resendMock.mockReset()
  })

  test('spec 024 FR-011 pide confirmación y reenvía; 202 avisa al padre con la entrada nueva', async () => {
    resendMock.mockResolvedValue({ uuid: 'mail-9' })
    const onResent = vi.fn()
    render(<ResendMailButton mail={mailDetail()} onResent={onResent} />)

    await click(screen.getByRole('button', { name: 'Reenviar' }))
    const dialog = await screen.findByRole('alertdialog')
    expect(dialog).toHaveTextContent('Se enviará de nuevo a ana@generador.co con el mismo contenido')
    expect(resendMock).not.toHaveBeenCalled()

    await click(within(dialog).getByRole('button', { name: 'Reenviar' }))

    expect(resendMock).toHaveBeenCalledWith('mail-1')
    expect(onResent).toHaveBeenCalledWith('mail-9')
    expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument()
  })

  test('spec 024 revisión de seguridad: el diálogo muestra la dirección efectiva y avisa si el usuario cambió su correo', async () => {
    render(<ResendMailButton mail={mailDetail({ resend_address: 'ana.nueva@generador.co' })} onResent={vi.fn()} />)

    await click(screen.getByRole('button', { name: 'Reenviar' }))
    const dialog = await screen.findByRole('alertdialog')
    expect(dialog).toHaveTextContent('Se enviará de nuevo a ana.nueva@generador.co con el mismo contenido')
    expect(dialog).toHaveTextContent('El usuario cambió su correo; se enviará a la dirección actual (antes: ana@generador.co).')
  })

  test('sin cambio de correo no muestra el aviso', async () => {
    render(<ResendMailButton mail={mailDetail({ resend_address: 'ana@generador.co' })} onResent={vi.fn()} />)
    await click(screen.getByRole('button', { name: 'Reenviar' }))
    expect(await screen.findByRole('alertdialog')).not.toHaveTextContent('El usuario cambió su correo')
  })

  test('spec 024 FR-010 el motivo del servidor (`resend_blocked_message`) gana sobre el texto fijo', () => {
    render(
      <ResendMailButton
        mail={mailDetail({ can_resend: false, resend_blocked_reason: 'NOT_RESENDABLE', resend_blocked_message: 'Solo se pueden reenviar correos de los últimos 90 días.' })}
        onResent={vi.fn()}
      />
    )
    expect(screen.queryByRole('button', { name: 'Reenviar' })).not.toBeInTheDocument()
    expect(screen.getByText('Solo se pueden reenviar correos de los últimos 90 días.')).toBeInTheDocument()
  })

  test('spec 024 FR-010 RECIPIENT_UNAVAILABLE con mensaje del servidor lo usa como descripción', () => {
    render(
      <ResendMailButton
        mail={mailDetail({ can_resend: false, resend_blocked_reason: 'RECIPIENT_UNAVAILABLE', resend_blocked_message: 'El destinatario ya no pertenece a la organización.' })}
        onResent={vi.fn()}
      />
    )
    expect(screen.getByRole('button', { name: 'Reenviar' })).toHaveAccessibleDescription('El destinatario ya no pertenece a la organización.')
  })

  test('cancelar no reenvía', async () => {
    render(<ResendMailButton mail={mailDetail()} onResent={vi.fn()} />)
    await click(screen.getByRole('button', { name: 'Reenviar' }))
    await click(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'Cancelar' }))
    expect(resendMock).not.toHaveBeenCalled()
  })

  test('spec 024 FR-009 un correo de cuenta y seguridad no muestra el botón y explica por qué', () => {
    render(<ResendMailButton mail={mailDetail({ category: 'ACCOUNT', can_resend: false, resend_blocked_reason: 'NOT_RESENDABLE' })} onResent={vi.fn()} />)
    expect(screen.queryByRole('button', { name: 'Reenviar' })).not.toBeInTheDocument()
    expect(screen.getByText('Los correos de cuenta y seguridad no se reenvían; el usuario debe pedir uno nuevo.')).toBeInTheDocument()
  })

  test.each([
    ['RECIPIENT_UNAVAILABLE', 'No se puede reenviar: el destinatario ya no tiene un correo válido, su usuario está desactivado o ya no pertenece a la organización.'],
    ['ATTACHMENT_UNAVAILABLE', 'No se puede reenviar: el archivo adjunto ya no está disponible o cambió desde el envío original.'],
  ] as const)('spec 024 FR-010 con %s el botón queda deshabilitado con el motivo', (reason, message) => {
    render(<ResendMailButton mail={mailDetail({ can_resend: false, resend_blocked_reason: reason })} onResent={vi.fn()} />)
    const button = screen.getByRole('button', { name: 'Reenviar' })
    expect(button).toBeDisabled()
    expect(button).toHaveAccessibleDescription(message)
  })

  test('sin permiso de reenviar no muestra nada', () => {
    const { container } = render(<ResendMailButton mail={mailDetail({ permissions: { resend: false, export: false } })} onResent={vi.fn()} />)
    expect(container).toBeEmptyDOMElement()
  })

  test('spec 024 FR-010 un 422 deja el diálogo abierto con el motivo', async () => {
    resendMock.mockRejectedValue(new ApiValidationError('No.', { mail: ['Servidor: destinatario desactivado.'] }, { code: 'RECIPIENT_UNAVAILABLE' }))
    const onResent = vi.fn()
    render(<ResendMailButton mail={mailDetail()} onResent={onResent} />)

    await click(screen.getByRole('button', { name: 'Reenviar' }))
    const dialog = await screen.findByRole('alertdialog')
    await click(within(dialog).getByRole('button', { name: 'Reenviar' }))

    expect(await within(dialog).findByRole('alert')).toHaveTextContent('Servidor: destinatario desactivado.')
    expect(onResent).not.toHaveBeenCalled()
  })

  test('un 429 muestra cuánto esperar', async () => {
    resendMock.mockRejectedValue(new RateLimitError(25))
    render(<ResendMailButton mail={mailDetail()} onResent={vi.fn()} />)

    await click(screen.getByRole('button', { name: 'Reenviar' }))
    const dialog = await screen.findByRole('alertdialog')
    await click(within(dialog).getByRole('button', { name: 'Reenviar' }))

    expect(await within(dialog).findByRole('alert')).toHaveTextContent('Demasiados intentos. Intenta de nuevo en 25 segundos.')
  })
})
