import { fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { beforeEach, describe, expect, test, vi } from 'vitest'
import { ApiValidationError, ConflictError } from 'app/lib/api-client'
import { DeliveryActions } from './DeliveryActions'
import { NO_PERMISSIONS, issuedCertificate } from './certificateTestFixtures'

const enableMock = vi.fn()
const retainMock = vi.fn()
const requestMock = vi.fn()
const answerMock = vi.fn()

vi.mock('app/features/admin/certificateApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/certificateApi')>()
  return {
    ...actual,
    enableCertificate: (...args: unknown[]) => enableMock(...args),
    retainCertificate: (...args: unknown[]) => retainMock(...args),
    requestCertificateCorrection: (...args: unknown[]) => requestMock(...args),
    answerCertificateCorrection: (...args: unknown[]) => answerMock(...args),
  }
})

const pending = issuedCertificate({
  delivery_status: 'PENDING_ENABLEMENT',
  subgestor: { id: 30, name: 'Subgestor Caribe' },
  permissions: { ...NO_PERMISSIONS, download: true, enable: true, retain: true, request_correction: true },
})

// Spec 021 (T029, US2 escenarios 3–5, FR-012–FR-015, contracts §6).
describe('DeliveryActions (T029)', () => {
  beforeEach(() => {
    enableMock.mockReset()
    retainMock.mockReset()
    requestMock.mockReset()
    answerMock.mockReset()
  })

  test.each([
    ['PENDING_ENABLEMENT', 'Por habilitar'],
    ['RETAINED', 'Retenido'],
    ['CORRECTION_REQUESTED', 'Corrección pedida'],
    ['AVAILABLE', 'Disponible para el generador'],
  ] as const)('etiqueta del estado de entrega %s', (status, label) => {
    render(<DeliveryActions certificate={issuedCertificate({ delivery_status: status })} onUpdated={vi.fn()} onStale={vi.fn()} />)
    expect(within(screen.getByRole('region', { name: 'Entrega al generador' })).getByText(label)).toBeInTheDocument()
  })

  test('los botones salen de permissions; el generador sin permisos no ve acciones', () => {
    const { unmount } = render(<DeliveryActions certificate={pending} onUpdated={vi.fn()} onStale={vi.fn()} />)
    expect(screen.getByRole('button', { name: 'Habilitar para el generador' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Retener' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Pedir corrección' })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Responder corrección' })).not.toBeInTheDocument()
    unmount()
    render(<DeliveryActions certificate={issuedCertificate()} onUpdated={vi.fn()} onStale={vi.fn()} />)
    expect(screen.queryByRole('button')).not.toBeInTheDocument()
  })

  // Hallazgo de la prueba en navegador: "Retener" aparecía en un certificado
  // ya retenido (la política del backend calcula `retain` igual que `enable`,
  // que sí admite RETAINED; el servicio solo retiene desde PENDING_ENABLEMENT).
  test('retenido: no ofrece "Retener" aunque permissions.retain llegue en true', () => {
    render(
      <DeliveryActions
        certificate={{ ...pending, delivery_status: 'RETAINED' }}
        onUpdated={vi.fn()}
        onStale={vi.fn()}
      />
    )
    expect(screen.queryByRole('button', { name: 'Retener' })).not.toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Habilitar para el generador' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Pedir corrección' })).toBeInTheDocument()
  })

  test.each(['AVAILABLE', 'CORRECTION_REQUESTED'] as const)(
    '%s: sin habilitar, retener ni pedir corrección aunque los permisos lleguen en true',
    (status) => {
      render(<DeliveryActions certificate={{ ...pending, delivery_status: status }} onUpdated={vi.fn()} onStale={vi.fn()} />)
      expect(screen.queryByRole('button', { name: 'Habilitar para el generador' })).not.toBeInTheDocument()
      expect(screen.queryByRole('button', { name: 'Retener' })).not.toBeInTheDocument()
      expect(screen.queryByRole('button', { name: 'Pedir corrección' })).not.toBeInTheDocument()
    }
  )

  test('"Responder corrección" solo en CORRECTION_REQUESTED y con el permiso', () => {
    const answering = { ...pending, permissions: { ...NO_PERMISSIONS, answer_correction: true } }
    const { unmount } = render(
      <DeliveryActions certificate={{ ...answering, delivery_status: 'PENDING_ENABLEMENT' }} onUpdated={vi.fn()} onStale={vi.fn()} />
    )
    expect(screen.queryByRole('button', { name: 'Responder corrección' })).not.toBeInTheDocument()
    unmount()
    render(<DeliveryActions certificate={{ ...answering, delivery_status: 'CORRECTION_REQUESTED' }} onUpdated={vi.fn()} onStale={vi.fn()} />)
    expect(screen.getByRole('button', { name: 'Responder corrección' })).toBeInTheDocument()
  })

  test('Habilitar pide confirmación y envía expected_version', async () => {
    const enabled = issuedCertificate({ delivery_status: 'AVAILABLE', version: 5 })
    enableMock.mockResolvedValue(enabled)
    const onUpdated = vi.fn()
    render(<DeliveryActions certificate={pending} onUpdated={onUpdated} onStale={vi.fn()} />)
    fireEvent.click(screen.getByRole('button', { name: 'Habilitar para el generador' }))
    const dialog = await screen.findByRole('alertdialog', { name: 'Habilitar para el generador' })
    expect(within(dialog).getByText(/El generador podrá ver y descargar el certificado/)).toBeInTheDocument()
    fireEvent.click(within(dialog).getByRole('button', { name: 'Habilitar' }))
    await waitFor(() => expect(enableMock).toHaveBeenCalledWith('cer-1', { expected_version: 4 }))
    expect(onUpdated).toHaveBeenCalledWith(enabled, 'Certificado habilitado para el generador.')
  })

  test('Retener: nota obligatoria, contador, aviso de datos personales y envío recortado', async () => {
    const retained = issuedCertificate({ delivery_status: 'RETAINED' })
    retainMock.mockResolvedValue(retained)
    const onUpdated = vi.fn()
    render(<DeliveryActions certificate={pending} onUpdated={onUpdated} onStale={vi.fn()} />)
    fireEvent.click(screen.getByRole('button', { name: 'Retener' }))
    const dialog = await screen.findByRole('alertdialog', { name: 'Retener el certificado' })
    expect(within(dialog).getByText(/No incluya datos personales/)).toBeInTheDocument()
    expect(within(dialog).getByText('Nota', { selector: 'label' })).toHaveAttribute('data-required')
    fireEvent.click(within(dialog).getByRole('button', { name: 'Retener' }))
    expect(await within(dialog).findByText('Escriba la nota.')).toBeInTheDocument()
    expect(retainMock).not.toHaveBeenCalled()
    const note = within(dialog).getByRole('textbox', { name: 'Nota' })
    expect(note).toHaveAttribute('maxLength', '2000')
    fireEvent.change(note, { target: { value: '  Cartera pendiente  ' } })
    expect(within(dialog).getByText('21 / 2000')).toBeInTheDocument()
    fireEvent.click(within(dialog).getByRole('button', { name: 'Retener' }))
    await waitFor(() => expect(retainMock).toHaveBeenCalledWith('cer-1', { expected_version: 4, note: 'Cartera pendiente' }))
    expect(onUpdated).toHaveBeenCalledWith(retained, 'Certificado retenido.')
  })

  test('Pedir corrección usa su endpoint; un 422 de la nota queda en el diálogo', async () => {
    requestMock.mockRejectedValue(new ApiValidationError('Inválido', { note: ['La nota es obligatoria.'] }))
    render(<DeliveryActions certificate={pending} onUpdated={vi.fn()} onStale={vi.fn()} />)
    fireEvent.click(screen.getByRole('button', { name: 'Pedir corrección' }))
    const dialog = await screen.findByRole('alertdialog', { name: 'Pedir corrección al gestor' })
    fireEvent.change(within(dialog).getByRole('textbox', { name: 'Motivo de la corrección' }), { target: { value: 'Fecha errada' } })
    fireEvent.click(within(dialog).getByRole('button', { name: 'Pedir corrección' }))
    await waitFor(() => expect(requestMock).toHaveBeenCalledWith('cer-1', { expected_version: 4, note: 'Fecha errada' }))
    expect(await within(dialog).findByText('La nota es obligatoria.')).toBeInTheDocument()
  })

  test('el gestor responde la corrección y ve el motivo pedido', async () => {
    const correction = issuedCertificate({
      delivery_status: 'CORRECTION_REQUESTED',
      timeline: [
        { type: 'CORRECTION_REQUESTED', at: '2026-11-24T10:00:00Z', user: { name: 'Luis' }, organization: { name: 'Subgestor Caribe' }, detail: { note: 'Revisar la fecha del aceite' } },
      ],
      permissions: { ...NO_PERMISSIONS, download: true, answer_correction: true },
    })
    answerMock.mockResolvedValue(issuedCertificate({ delivery_status: 'PENDING_ENABLEMENT' }))
    const onUpdated = vi.fn()
    render(<DeliveryActions certificate={correction} onUpdated={onUpdated} onStale={vi.fn()} />)
    expect(screen.getByText('Revisar la fecha del aceite')).toBeInTheDocument()
    fireEvent.click(screen.getByRole('button', { name: 'Responder corrección' }))
    const dialog = await screen.findByRole('alertdialog', { name: 'Responder la corrección' })
    fireEvent.change(within(dialog).getByRole('textbox', { name: 'Respuesta' }), { target: { value: 'La fecha es correcta' } })
    fireEvent.click(within(dialog).getByRole('button', { name: 'Responder' }))
    await waitFor(() => expect(answerMock).toHaveBeenCalledWith('cer-1', { expected_version: 4, note: 'La fecha es correcta' }))
    expect(onUpdated).toHaveBeenCalledWith(expect.anything(), 'Corrección respondida. El certificado vuelve a quedar por habilitar.')
  })

  test('409 CERTIFICATE_CHANGED o 422 INVALID_DELIVERY_STATE avisan al padre para recargar', async () => {
    const onStale = vi.fn()
    enableMock.mockRejectedValueOnce(new ConflictError('Cambió', { code: 'CERTIFICATE_CHANGED', message: 'Cambió' }))
    retainMock.mockRejectedValueOnce(
      new ApiValidationError('Ya no está por habilitar.', { delivery_status: ['Ya no está por habilitar.'] }, { code: 'INVALID_DELIVERY_STATE', message: 'Ya no está por habilitar.' })
    )
    render(<DeliveryActions certificate={pending} onUpdated={vi.fn()} onStale={onStale} />)
    fireEvent.click(screen.getByRole('button', { name: 'Habilitar para el generador' }))
    fireEvent.click(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'Habilitar' }))
    await waitFor(() => expect(onStale).toHaveBeenCalledWith(expect.stringContaining('Otra persona cambió el certificado')))
    await waitFor(() => expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument())

    fireEvent.click(screen.getByRole('button', { name: 'Retener' }))
    const dialog = await screen.findByRole('alertdialog', { name: 'Retener el certificado' })
    fireEvent.change(within(dialog).getByRole('textbox', { name: 'Nota' }), { target: { value: 'x' } })
    fireEvent.click(within(dialog).getByRole('button', { name: 'Retener' }))
    await waitFor(() => expect(onStale).toHaveBeenLastCalledWith('Ya no está por habilitar.'))
  })
})
