import { fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { beforeEach, describe, expect, test, vi } from 'vitest'
import { NotFoundError } from 'app/lib/api-client'
import { BalanceClosuresDialog } from './BalanceClosuresDialog'

const listMock = vi.fn()
const downloadMock = vi.fn()

vi.mock('app/features/admin/treatmentExecutionsApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/treatmentExecutionsApi')>()
  return {
    ...actual,
    listLotBalanceClosures: (...args: unknown[]) => listMock(...args),
    downloadBalanceClosureEvidence: (...args: unknown[]) => downloadMock(...args),
  }
})

const CLOSURES = [
  {
    uuid: 'clo-1',
    quantity_kg: '45.000',
    justification: 'Merma por humedad',
    closed_at: '2026-11-28T15:00:00Z',
    closed_by: { name: 'Ana Ruiz' },
    evidences: [{ uuid: 'f-1', name: 'acta.pdf', size: 1024, uploaded_at: '2026-11-28T15:00:00Z' }],
  },
  { uuid: 'clo-2', quantity_kg: '5.500', justification: 'Ajuste de báscula', closed_at: '2026-11-29T15:00:00Z', closed_by: null, evidences: [] },
]

const onClose = vi.fn()

// Spec 028 (Clarification 22): cierres de saldo del lote con sus evidencias.
describe('BalanceClosuresDialog (spec 028 Clarification 22)', () => {
  beforeEach(() => {
    listMock.mockReset().mockResolvedValue(CLOSURES)
    downloadMock.mockReset()
    onClose.mockReset()
    URL.createObjectURL = vi.fn(() => 'blob:x')
    URL.revokeObjectURL = vi.fn()
  })

  test('spec 028 lista cada cierre con cantidad, fecha, quién, justificación y evidencias descargables', async () => {
    downloadMock.mockResolvedValue({ blob: new Blob(['%PDF']), filename: 'acta.pdf' })
    render(<BalanceClosuresDialog lot={{ lot_uuid: 'lot-g1', name: 'Agrupado Incineración · MDE-1' }} onClose={onClose} />)
    const dialog = screen.getByRole('dialog', { name: 'Cierres de saldo · Agrupado Incineración · MDE-1' })
    expect(listMock).toHaveBeenCalledWith('lot-g1')
    const items = await within(dialog).findAllByRole('listitem', { name: /Cierre de/ })
    expect(items).toHaveLength(2)
    expect(items[0]).toHaveTextContent('45 kg')
    expect(items[0]).toHaveTextContent('28/11/2026, 10:00')
    expect(items[0]).toHaveTextContent('Ana Ruiz')
    expect(items[0]).toHaveTextContent('Merma por humedad')
    expect(items[1]).toHaveTextContent('Sin evidencias')

    const click = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {})
    fireEvent.click(within(items[0]!).getByRole('button', { name: 'Descargar acta.pdf' }))
    await waitFor(() => expect(downloadMock).toHaveBeenCalledWith('clo-1', { uuid: 'f-1', name: 'acta.pdf' }))
    await waitFor(() => expect(click).toHaveBeenCalled())
    click.mockRestore()
  })

  test('spec 028 sin cierres y con error de carga', async () => {
    listMock.mockResolvedValueOnce([])
    const { unmount } = render(<BalanceClosuresDialog lot={{ lot_uuid: 'lot-11', name: 'Aceite usado' }} onClose={onClose} />)
    expect(await screen.findByText('Este residuo no tiene cierres de saldo.')).toBeInTheDocument()
    unmount()

    listMock.mockRejectedValueOnce(new NotFoundError('No existe.'))
    render(<BalanceClosuresDialog lot={{ lot_uuid: 'lot-11', name: 'Aceite usado' }} onClose={onClose} />)
    expect(await screen.findByRole('alert')).toHaveTextContent('No se encontraron los cierres o no tiene acceso a ellos.')
  })
})
