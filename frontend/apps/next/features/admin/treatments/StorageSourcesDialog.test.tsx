import { fireEvent, render, screen, within } from '@testing-library/react'
import { describe, expect, test, vi } from 'vitest'
import { StorageSourcesDialog, storageReturnsText, type StorageSourcesLot } from './StorageSourcesDialog'

const lots: StorageSourcesLot[] = [
  {
    lot_uuid: 'lot-a',
    label: 'Incineración agrupada',
    maxKg: 120,
    placements: [
      { placement_uuid: 'p-1', space: { id: 5, name: 'Bodega A' }, quantity_kg: '100.000', quantity_l: null },
      { placement_uuid: 'p-2', space: { id: 6, name: 'Tanque' }, quantity_kg: '50.000', quantity_l: '45.000' },
    ],
  },
  { lot_uuid: 'lot-b', label: 'Aceite usado', placements: null },
]

function renderDialog(props: Partial<React.ComponentProps<typeof StorageSourcesDialog>> = {}) {
  const onConfirm = vi.fn()
  render(<StorageSourcesDialog lots={lots} isWorking={false} error={null} onCancel={vi.fn()} onConfirm={onConfirm} {...props} />)
  return { onConfirm, dialog: screen.getByRole('dialog', { name: '¿De qué espacio sale?' }) }
}

// Spec 027 (T021, FR-011, US6, Clarification 11 y 22): fuentes de almacenamiento al tratar desde Tratamientos.
describe('StorageSourcesDialog (spec 027 T021)', () => {
  test('spec 027 Clarification 22 precarga lo almacenado sin pasar de la cantidad a tratar', () => {
    const { dialog } = renderDialog()
    expect(within(dialog).getByLabelText('Sale de Bodega A (kg)')).toHaveValue('100')
    // Quedan 20 kg de los 120 a tratar para el tanque.
    expect(within(dialog).getByLabelText('Sale de Tanque (kg)')).toHaveValue('20')
    expect(within(dialog).getByLabelText('Litros que salen de Tanque')).toHaveValue('')
    expect(dialog).toHaveTextContent('Buscando ubicaciones…')
    expect(dialog).toHaveTextContent('Lo que no salga de un espacio se toma de lo que está por ubicar.')
    // Mientras un residuo busca sus ubicaciones no se confirma.
    expect(within(dialog).getByRole('button', { name: 'Confirmar' })).toBeDisabled()
  })

  test('spec 027 FR-011 US6-3 valida contra lo almacenado y contra la cantidad a tratar', () => {
    const { dialog, onConfirm } = renderDialog({ lots: [lots[0]] })
    fireEvent.change(within(dialog).getByLabelText('Sale de Bodega A (kg)'), { target: { value: '150' } })
    fireEvent.click(within(dialog).getByRole('button', { name: 'Confirmar' }))
    expect(within(dialog).getByText('Supera lo almacenado en Bodega A (100 kg).')).toBeInTheDocument()

    fireEvent.change(within(dialog).getByLabelText('Sale de Bodega A (kg)'), { target: { value: '100' } })
    fireEvent.change(within(dialog).getByLabelText('Sale de Tanque (kg)'), { target: { value: '40' } })
    fireEvent.click(within(dialog).getByRole('button', { name: 'Confirmar' }))
    expect(within(dialog).getByText('Lo que sale de los espacios (140 kg) supera la cantidad a tratar (120 kg).')).toBeInTheDocument()
    expect(within(dialog).getByText('Indique los litros que salen de Tanque.')).toBeInTheDocument()
    expect(onConfirm).not.toHaveBeenCalled()
  })

  test('spec 027 FR-011 confirma una lista plana; lo que queda en 0 no viaja', () => {
    const { dialog, onConfirm } = renderDialog({ lots: [lots[0]] })
    fireEvent.change(within(dialog).getByLabelText('Sale de Bodega A (kg)'), { target: { value: '80,5' } })
    fireEvent.change(within(dialog).getByLabelText('Sale de Tanque (kg)'), { target: { value: '0' } })
    fireEvent.click(within(dialog).getByRole('button', { name: 'Confirmar' }))
    expect(onConfirm).toHaveBeenCalledWith([{ placement_uuid: 'p-1', quantity_kg: 80.5 }])

    fireEvent.change(within(dialog).getByLabelText('Sale de Tanque (kg)'), { target: { value: '20' } })
    fireEvent.change(within(dialog).getByLabelText('Litros que salen de Tanque'), { target: { value: '18' } })
    fireEvent.click(within(dialog).getByRole('button', { name: 'Confirmar' }))
    expect(onConfirm).toHaveBeenLastCalledWith([
      { placement_uuid: 'p-1', quantity_kg: 80.5 },
      { placement_uuid: 'p-2', quantity_kg: 20, quantity_l: 18 },
    ])
  })

  test('hallazgo del /code-review: al reabrir gana la precarga nueva, no lo escrito antes', () => {
    const props = { isWorking: false, error: null, onCancel: vi.fn(), onConfirm: vi.fn() }
    const { rerender } = render(<StorageSourcesDialog lots={[lots[0]]} {...props} />)
    fireEvent.change(screen.getByLabelText('Sale de Bodega A (kg)'), { target: { value: '5' } })
    rerender(<StorageSourcesDialog lots={null} {...props} />)
    rerender(<StorageSourcesDialog lots={[lots[0]]} {...props} />)
    expect(screen.getByLabelText('Sale de Bodega A (kg)')).toHaveValue('100')
  })

  test('hallazgo del /code-review: un residuo cuyas ubicaciones no cargaron bloquea Confirmar', () => {
    renderDialog({ lots: [{ lot_uuid: 'lot-x', label: 'Lodos', placements: [], loadError: 'No se pudieron cargar las ubicaciones. Cierre e intente de nuevo.' }] })
    const dialog = screen.getByRole('dialog', { name: '¿De qué espacio sale?' })
    expect(within(dialog).getByText('No se pudieron cargar las ubicaciones. Cierre e intente de nuevo.')).toBeInTheDocument()
    expect(within(dialog).getByRole('button', { name: 'Confirmar' })).toBeDisabled()
  })

  test('spec 027 FR-012a storageReturnsText resume lo que regresó', () => {
    expect(storageReturnsText(undefined)).toBe('')
    expect(storageReturnsText([])).toBe('')
    expect(
      storageReturnsText([
        { space: { id: 5, name: 'Bodega A' }, quantity_kg: '200.000', quantity_l: null, to_unplaced: false },
        { space: { id: 6, name: 'Tanque' }, quantity_kg: '50.000', quantity_l: '45.000', to_unplaced: true },
      ])
    ).toBe('Regresó al almacenamiento: 200 kg a Bodega A; 50 kg a Por ubicar (no cabía en Tanque).')
  })
})
