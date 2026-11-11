import { fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { beforeEach, describe, expect, test, vi } from 'vitest'
import { RateLimitError, type ManifestLoadDelivery } from 'app/features/admin/api'
import { ManifestDeliveriesCard } from './ManifestDeliveriesCard'

const resendMock = vi.fn()

vi.mock('app/features/admin/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/api')>()
  return { ...actual, resendManifestLoadDelivery: (...args: unknown[]) => resendMock(...args) }
})

const deliveries: ManifestLoadDelivery[] = [
  {
    id: 5,
    kind: 'INITIAL',
    requested_at: '2026-11-12T15:25:03Z',
    requested_by: null,
    recipients: [
      { id: 41, display_name: 'Ana Ruiz (encargado)', email: null, source: 'SIGNER', status: 'NO_EMAIL', sent_at: null },
      { id: 42, display_name: 'María López', email: 'm***@clinica.co', source: 'GENERATOR_LOGISTICA', status: 'SENT', sent_at: '2026-11-12T15:25:40Z' },
      { id: 43, display_name: 'Jorge Díaz', email: 'j***@clinica.co', source: 'GENERATOR_ADMIN', status: 'FAILED', sent_at: null, failed_at: '2026-11-12T15:30:00Z' },
      { id: 44, display_name: 'Rosa Peña', email: 'r***@clinica.co', source: 'GENERATOR_ADMIN', status: 'QUEUED', sent_at: null },
    ],
  },
]

describe('ManifestDeliveriesCard (T078, FR-016, FR-017)', () => {
  beforeEach(() => vi.clearAllMocks())

  test('etiquetas de estado en español con fecha, y el correo tal como llega (enmascarado)', () => {
    render(<ManifestDeliveriesCard manifestId={77} deliveries={deliveries} canResend={false} onResent={vi.fn()} />)
    const card = screen.getByRole('region', { name: 'Envíos del PDF' })
    const sent = within(card).getByText('María López').closest('li') as HTMLElement
    expect(within(sent).getByText('Enviado')).toBeInTheDocument()
    expect(within(sent).getByText(/12\/11\/2026/)).toBeInTheDocument()
    expect(within(sent).getByText('m***@clinica.co')).toBeInTheDocument()
    expect(within(within(card).getByText('Ana Ruiz (encargado)').closest('li') as HTMLElement).getByText('Sin correo')).toBeInTheDocument()
    expect(within(within(card).getByText('Jorge Díaz').closest('li') as HTMLElement).getByText('Fallido')).toBeInTheDocument()
    expect(within(within(card).getByText('Rosa Peña').closest('li') as HTMLElement).getByText('En cola')).toBeInTheDocument()
    expect(within(card).queryByText('SENT')).not.toBeInTheDocument()
    expect(within(card).getByText(/Envío inicial/)).toBeInTheDocument()
  })

  test('sin permissions.can_resend no hay botones de reenvío', () => {
    render(<ManifestDeliveriesCard manifestId={77} deliveries={deliveries} canResend={false} onResent={vi.fn()} />)
    expect(screen.queryByRole('button', { name: /Reenviar/ })).not.toBeInTheDocument()
  })

  test('reenvía a todos o a un destinatario con correo', async () => {
    const onResent = vi.fn()
    resendMock.mockResolvedValue({ delivery: { id: 6 } })
    render(<ManifestDeliveriesCard manifestId={77} deliveries={deliveries} canResend onResent={onResent} />)

    fireEvent.click(screen.getByRole('button', { name: 'Reenviar a todos' }))
    await waitFor(() => expect(resendMock).toHaveBeenCalledWith(77, undefined))
    expect(onResent).toHaveBeenCalled()

    // El encargado sin correo no se puede reenviar.
    expect(screen.queryByRole('button', { name: 'Reenviar a Ana Ruiz (encargado)' })).not.toBeInTheDocument()
    fireEvent.click(screen.getByRole('button', { name: 'Reenviar a María López' }))
    await waitFor(() => expect(resendMock).toHaveBeenCalledWith(77, 42))
  })

  test('429 → "Espere un momento antes de reenviar"', async () => {
    resendMock.mockRejectedValue(new RateLimitError(60))
    render(<ManifestDeliveriesCard manifestId={77} deliveries={deliveries} canResend onResent={vi.fn()} />)
    fireEvent.click(screen.getByRole('button', { name: 'Reenviar a todos' }))
    expect(await screen.findByText('Espere un momento antes de reenviar.')).toBeInTheDocument()
  })

  test('sin envíos todavía', () => {
    render(<ManifestDeliveriesCard manifestId={77} deliveries={[]} canResend={false} onResent={vi.fn()} />)
    expect(screen.getByText('Todavía no se ha enviado el PDF.')).toBeInTheDocument()
  })
})
