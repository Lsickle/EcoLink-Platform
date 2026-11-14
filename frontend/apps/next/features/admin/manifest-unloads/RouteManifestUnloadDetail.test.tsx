import { fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { beforeEach, describe, expect, test, vi } from 'vitest'
import { ApiValidationError, ConflictError } from 'app/features/admin/api'
import { RouteManifestUnloadDetail } from './RouteManifestUnloadDetail'
import { routeManifest } from '../unload-receptions/receptionTestFixtures'

const signMock = vi.fn()
const pdfMock = vi.fn()

vi.mock('app/features/admin/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/api')>()
  return {
    ...actual,
    signRouteManifestUnload: (...args: unknown[]) => signMock(...args),
    downloadManifestUnloadPdf: (...args: unknown[]) => pdfMock(...args),
  }
})

// El lienzo real no existe en jsdom: un doble con "Guardar firma".
vi.mock('../manifest-loads/SignaturePad', () => ({
  SignaturePad: ({ roleLabel, onSave, error }: { roleLabel: string; onSave: (value: string) => void; error?: string | null }) => (
    <div>
      <button type="button" onClick={() => onSave('data:image/png;base64,FIRMA')}>{`Guardar firma de ${roleLabel}`}</button>
      {error && <p role="alert">{error}</p>}
    </div>
  ),
}))

describe('RouteManifestUnloadDetail (spec 015, T033)', () => {
  beforeEach(() => {
    signMock.mockReset()
    pdfMock.mockReset()
  })

  test('muestra la instantánea: planta, transportador, vehículo, conductor, grupos y conciliación', () => {
    render(<RouteManifestUnloadDetail manifest={routeManifest()} onChange={vi.fn()} onReload={vi.fn()} />)
    expect(screen.getByText('MDE-2026-000001')).toBeInTheDocument()
    expect(screen.getByText('Planta Mosquera P1')).toBeInTheDocument()
    expect(screen.getByText('Transportes Andes')).toBeInTheDocument()
    expect(screen.getByText('ABC123')).toBeInTheDocument()
    expect(screen.getByText(/Juan Pérez/)).toBeInTheDocument()
    const row = screen.getByRole('row', { name: /Incineración · Veolia S\.A\./ })
    expect(within(row).getByText('350 kg')).toBeInTheDocument()
    expect(within(row).getByText('+10 kg')).toBeInTheDocument()
    expect(within(row).getByText('+2,94 %')).toBeInTheDocument()
    expect(screen.getAllByText('Pendiente de conciliación').length).toBeGreaterThan(0)
    expect(screen.queryByText(/Receptora = transportador/)).not.toBeInTheDocument()
  })

  test('firma primero el receptor; el transportador espera', async () => {
    const onChange = vi.fn()
    const signed = routeManifest({
      version: 2,
      status: { code: 'PARTIALLY_SIGNED', name: 'Parcialmente firmado' },
      signatures: [{ role: 'RECEIVER', signer_name: 'Ana Planta', signer_capacity: null, capture_mode: 'ON_SITE', signed_at: '2026-11-14T15:40:00Z' }],
      permissions: { can_sign_receiver: false, can_sign_carrier: false },
    })
    signMock.mockResolvedValue({ manifest_unload: signed })
    render(<RouteManifestUnloadDetail manifest={routeManifest({ permissions: { can_sign_receiver: true, can_sign_carrier: true } })} onChange={onChange} onReload={vi.fn()} />)

    const carrier = screen.getByRole('group', { name: 'Firma del transportador' })
    expect(within(carrier).getByText('Primero firma quien recibe en la planta.')).toBeInTheDocument()
    expect(within(carrier).queryByRole('button')).not.toBeInTheDocument()

    fireEvent.click(screen.getByRole('button', { name: 'Guardar firma de quien recibe en la planta' }))
    await waitFor(() => expect(signMock).toHaveBeenCalledWith(3, { role: 'RECEIVER', signaturePng: 'data:image/png;base64,FIRMA', expectedVersion: 1 }))
    expect(onChange).toHaveBeenCalledWith(signed)
  })

  test('SAME_SIGNER: avisa que debe firmar otra persona', async () => {
    const manifest = routeManifest({
      status: { code: 'PARTIALLY_SIGNED', name: 'Parcialmente firmado' },
      version: 2,
      signatures: [{ role: 'RECEIVER', signer_name: 'Ana', signer_capacity: null, capture_mode: 'ON_SITE', signed_at: '2026-11-14T15:40:00Z' }],
      permissions: { can_sign_receiver: false, can_sign_carrier: true },
    })
    signMock.mockRejectedValue(
      new ApiValidationError('x', { role: ['Quien firma como transportador no puede ser la misma persona que firmó como receptor.'] }, { code: 'SAME_SIGNER' })
    )
    render(<RouteManifestUnloadDetail manifest={manifest} onChange={vi.fn()} onReload={vi.fn()} />)
    fireEvent.click(screen.getByRole('button', { name: 'Guardar firma de la tripulación (conductor o auxiliar)' }))
    await waitFor(() => expect(signMock).toHaveBeenCalledWith(3, expect.objectContaining({ role: 'CARRIER', expectedVersion: 2 })))
    expect(await screen.findByText(/no puede ser la misma persona/)).toBeInTheDocument()
    expect(screen.getByText(/Debe firmar otra persona de la tripulación/)).toBeInTheDocument()
  })

  test('409 pide recargar', async () => {
    const onReload = vi.fn()
    signMock.mockRejectedValue(new ConflictError('cambió', { current_version: 2 }))
    render(<RouteManifestUnloadDetail manifest={routeManifest()} onChange={vi.fn()} onReload={onReload} />)
    fireEvent.click(screen.getByRole('button', { name: 'Guardar firma de quien recibe en la planta' }))
    expect(await screen.findByText(/El manifiesto cambió/)).toBeInTheDocument()
    expect(onReload).toHaveBeenCalled()
  })

  test('firmado: firmas con su calidad y PDF', async () => {
    render(
      <RouteManifestUnloadDetail
        manifest={routeManifest({
          status: { code: 'SIGNED', name: 'Firmado' },
          has_pdf: true,
          signatures: [
            { role: 'RECEIVER', signer_name: 'Ana Planta', signer_capacity: null, capture_mode: 'ON_SITE', signed_at: '2026-11-14T15:40:00Z' },
            { role: 'CARRIER', signer_name: 'Luis Ruta', signer_capacity: 'AUXILIAR', capture_mode: 'ON_SITE', signed_at: '2026-11-14T15:45:00Z' },
          ],
          permissions: { can_sign_receiver: false, can_sign_carrier: false },
        })}
        onChange={vi.fn()}
        onReload={vi.fn()}
      />
    )
    expect(screen.getByText('Ana Planta')).toBeInTheDocument()
    expect(screen.getByText('Luis Ruta · Auxiliar')).toBeInTheDocument()
    fireEvent.click(screen.getByRole('button', { name: 'Descargar PDF' }))
    await waitFor(() => expect(pdfMock).toHaveBeenCalledWith(3, 'MDE-2026-000001'))
  })

  test('aclaración 13: "Receptora = transportador"', () => {
    const base = routeManifest()
    render(<RouteManifestUnloadDetail manifest={{ ...base, content: { ...base.content!, receiver_is_carrier: true } }} onChange={vi.fn()} onReload={vi.fn()} />)
    expect(screen.getByText(/Receptora = transportador/)).toBeInTheDocument()
  })

  test('anulado: motivo, quién y enlace al reemplazo; no se firma', () => {
    render(
      <RouteManifestUnloadDetail
        manifest={routeManifest({
          status: { code: 'VOIDED', name: 'Anulado' },
          void: { reason: 'Báscula descalibrada', voided_at: '2026-11-14T15:50:00Z', voided_by: { id: 4, name: 'Ana Planta' } },
          replaced_by: { id: 4, manifest_number: 'MDE-2026-000002' },
          permissions: { can_sign_receiver: false, can_sign_carrier: false },
        })}
        onChange={vi.fn()}
        onReload={vi.fn()}
      />
    )
    const notice = screen.getByRole('note', { name: 'Manifiesto anulado' })
    expect(notice).toHaveTextContent('Báscula descalibrada')
    expect(notice).toHaveTextContent('Ana Planta')
    expect(within(notice).getByRole('link', { name: 'MDE-2026-000002' })).toHaveAttribute('href', '/admin/manifest-unloads/4')
    expect(screen.queryByRole('button', { name: /Guardar firma/ })).not.toBeInTheDocument()
  })

  test('reemplazo: enlaza al anulado', () => {
    render(<RouteManifestUnloadDetail manifest={routeManifest({ replaces: { id: 2, manifest_number: 'MDE-2026-000000' } })} onChange={vi.fn()} onReload={vi.fn()} />)
    expect(screen.getByRole('link', { name: 'MDE-2026-000000' })).toHaveAttribute('href', '/admin/manifest-unloads/2')
  })
})
