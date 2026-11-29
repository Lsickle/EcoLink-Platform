import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { beforeEach, describe, expect, test, vi } from 'vitest'
import { ApiValidationError, ForbiddenError } from 'app/lib/api-client'
import { LoadedCorrectionDialog } from './LoadedCorrectionDialog'
import type { EditorPickupStop } from './useCollectionRouteEditor'

const correctMock = vi.fn()
const historyMock = vi.fn()

vi.mock('app/features/admin/receivedLotsApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/receivedLotsApi')>()
  return {
    ...actual,
    correctLoadedQuantity: (...args: unknown[]) => correctMock(...args),
    listLoadedQuantityHistory: (...args: unknown[]) => historyMock(...args),
  }
})

function itemOf(id: number, name: string) {
  return {
    transport_schedule_item_id: id,
    waste_service_request_item_id: id + 100,
    waste: { id, name, code: null },
    scheduled_quantity: 50,
    container_quantity: null,
    measurement_unit: { code: 'KG' },
    estimated_weight_kg: 50,
    estimated_volume_m3: null,
    actual_quantity: 48,
    actual_weight_kg: 48,
    actual_volume_m3: null,
    can_correct_loaded: true,
  }
}

const stop = {
  key: 's-31',
  stop_type: 'PICKUP',
  stop_id: 31,
  transport_schedule_id: 5,
  service_request: { id: 7, request_code: 'SOL-2026-0007', flow_type: null, is_exclusive_service: false },
  gestor_organization_id: null,
  generator: { id: 1, legal_name: 'Hospital San José' },
  branch: null,
  pickup_window_start: null,
  pickup_window_end: null,
  leg_km: null,
  execution_status: 'COLLECTED',
  not_collected_reason: null,
  items: [itemOf(77, 'Aceite usado'), itemOf(78, 'Baterías'), { ...itemOf(79, 'Tóner'), can_correct_loaded: false }],
} as unknown as EditorPickupStop

const HISTORY = [
  { stage: 'LOADED', old_kg: null, new_kg: '48.000', source: 'COLLECTION', reason: null, user: { name: 'Juan Pérez' }, created_at: '2026-11-28T15:00:00Z' },
]

const onClose = vi.fn()
const onDone = vi.fn()

async function chooseWaste(name: string) {
  fireEvent.click(screen.getByRole('combobox', { name: 'Residuo' }))
  const listbox = await screen.findByRole('listbox')
  await act(async () => {
    const option = within(listbox).getByRole('option', { name })
    fireEvent.pointerDown(option)
    fireEvent.click(option)
  })
}

// Spec 028 (T021, Clarification 21, FR-024, contracts "Decisiones del 2026-11-28").
describe('LoadedCorrectionDialog (spec 028 Clarification 21)', () => {
  beforeEach(() => {
    correctMock.mockReset()
    historyMock.mockReset().mockResolvedValue(HISTORY)
    onClose.mockReset()
    onDone.mockReset()
  })

  test('spec 028 Clarification 21 elige el residuo de la parada, ve su historial de la cargada y precarga el valor vigente', async () => {
    render(<LoadedCorrectionDialog routeId={9} stop={stop} onClose={onClose} onDone={onDone} />)
    const dialog = screen.getByRole('dialog', { name: 'Corregir cargada · SOL-2026-0007' })
    fireEvent.click(within(dialog).getByRole('combobox', { name: 'Residuo' }))
    const listbox = await screen.findByRole('listbox')
    expect(within(listbox).getAllByRole('option').map((option) => option.textContent)).toEqual(['Aceite usado', 'Baterías'])
    await act(async () => {
      const option = within(listbox).getByRole('option', { name: 'Aceite usado' })
      fireEvent.pointerDown(option)
      fireEvent.click(option)
    })
    await waitFor(() => expect(historyMock).toHaveBeenCalledWith(9, 31, 77))
    const history = await within(dialog).findByRole('table', { name: 'Cambios de cantidades' })
    expect(history).toHaveTextContent('Recolección')
    expect(history).toHaveTextContent('Juan Pérez')
    expect(within(dialog).getByRole('textbox', { name: /Cargada corregida/ })).toHaveValue('48')
    expect(within(dialog).getByRole('textbox', { name: /Motivo/ })).toHaveAccessibleDescription(/No incluya datos personales/)
  })

  test('spec 028 FR-024 manda valor y motivo (obligatorio) y avisa al terminar', async () => {
    correctMock.mockResolvedValue({ transport_schedule_item_id: 78, loaded_kg: '30.000' })
    render(<LoadedCorrectionDialog routeId={9} stop={stop} onClose={onClose} onDone={onDone} />)
    const dialog = screen.getByRole('dialog')
    await chooseWaste('Baterías')
    fireEvent.change(within(dialog).getByRole('textbox', { name: /Cargada corregida/ }), { target: { value: '30' } })
    fireEvent.click(within(dialog).getByRole('button', { name: 'Guardar corrección' }))
    expect(within(dialog).getByText('Escriba el motivo de la corrección.')).toBeInTheDocument()
    expect(correctMock).not.toHaveBeenCalled()

    fireEvent.change(within(dialog).getByRole('textbox', { name: /Motivo/ }), { target: { value: ' Se pesó con la estiba ' } })
    fireEvent.click(within(dialog).getByRole('button', { name: 'Guardar corrección' }))
    await waitFor(() => expect(correctMock).toHaveBeenCalledWith(9, 31, 78, { value_kg: 30, reason: 'Se pesó con la estiba' }))
    await waitFor(() => expect(onDone).toHaveBeenCalledWith('Cargada corregida: Baterías, 30 kg.'))
  })

  test('spec 028 Clarification 21 403 (sin rol o fuera del recorrido) y 422 REASON_REQUIRED se muestran en el diálogo', async () => {
    correctMock
      .mockRejectedValueOnce(new ForbiddenError('Solo el Administrador del transportador corrige la cargada.'))
      .mockRejectedValueOnce(new ApiValidationError('x', { reason: ['Escriba el motivo de la corrección.'] }, { code: 'REASON_REQUIRED' }))
    render(<LoadedCorrectionDialog routeId={9} stop={stop} onClose={onClose} onDone={onDone} />)
    const dialog = screen.getByRole('dialog')
    await chooseWaste('Aceite usado')
    fireEvent.change(within(dialog).getByRole('textbox', { name: /Motivo/ }), { target: { value: 'x' } })
    fireEvent.click(within(dialog).getByRole('button', { name: 'Guardar corrección' }))
    expect(await within(dialog).findByRole('alert')).toHaveTextContent('Solo el Administrador del transportador corrige la cargada.')
    fireEvent.click(within(dialog).getByRole('button', { name: 'Guardar corrección' }))
    await waitFor(() => expect(within(dialog).getByRole('alert')).toHaveTextContent('Escriba el motivo de la corrección.'))
    expect(onDone).not.toHaveBeenCalled()
  })

  test('spec 028 Clarification 21 422 STOP_NOT_COLLECTED explica que la parada debe estar recogida', async () => {
    correctMock.mockRejectedValue(new ApiValidationError('x', { stop: ['La parada no está recogida.'] }, { code: 'STOP_NOT_COLLECTED' }))
    render(<LoadedCorrectionDialog routeId={9} stop={stop} onClose={onClose} onDone={onDone} />)
    const dialog = screen.getByRole('dialog')
    await chooseWaste('Aceite usado')
    fireEvent.change(within(dialog).getByRole('textbox', { name: /Motivo/ }), { target: { value: 'x' } })
    fireEvent.click(within(dialog).getByRole('button', { name: 'Guardar corrección' }))
    expect(await within(dialog).findByRole('alert')).toHaveTextContent('Solo se corrige la cargada de una parada Recogida o Descargada.')
  })
})
