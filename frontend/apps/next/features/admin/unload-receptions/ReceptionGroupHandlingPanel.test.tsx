import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { beforeEach, describe, expect, test, vi } from 'vitest'
import { ApiValidationError, ConflictError } from 'app/lib/api-client'
import type { ReceptionGroupHandling } from 'app/features/admin/receivedLotsTypes'
import type { UnloadReceptionGroupBase } from 'app/features/admin/unloadReceptionTypes'
import { ReceptionGroupHandlingPanel } from './ReceptionGroupHandlingPanel'
import { plantReception } from './receptionTestFixtures'

const updateMock = vi.fn()

vi.mock('app/features/admin/receivedLotsApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/receivedLotsApi')>()
  return { ...actual, updateReceptionGroupHandling: (...args: unknown[]) => updateMock(...args) }
})

function handling(overrides: Partial<ReceptionGroupHandling> = {}): ReceptionGroupHandling {
  return {
    id: 9,
    mode: 'GROUPED',
    suggested_mode: 'GROUPED',
    grouped_name: 'Agrupado Incineración · MDE-2026-000001',
    proposed_name: 'Agrupado Incineración · MDE-2026-000001',
    version: 2,
    can_change: true,
    can_rename: true,
    locked_reason: null,
    lots: [
      {
        uuid: 'lot-a',
        kind: 'GROUPED',
        name: 'Agrupado Incineración · MDE-2026-000001',
        unloaded_kg: '1500.000',
        conciliated_kg: '1545.000',
        treated_kg: '500.000',
        certified_kg: '320.000',
      },
    ],
    ...overrides,
  }
}

function group(overrides: Partial<ReceptionGroupHandling> = {}): UnloadReceptionGroupBase {
  return { ...plantReception().groups[0]!, received_weight_kg: '1500.000', handling: handling(overrides) }
}

async function choose(label: string, optionName: string) {
  fireEvent.click(screen.getByRole('combobox', { name: label }))
  const listbox = await screen.findByRole('listbox')
  await act(async () => {
    const option = within(listbox).getByRole('option', { name: optionName })
    fireEvent.pointerDown(option)
    fireEvent.click(option)
  })
}

const onSaved = vi.fn()
const onReload = vi.fn()

function renderPanel(target: UnloadReceptionGroupBase) {
  return render(<ReceptionGroupHandlingPanel group={target} onSaved={onSaved} onReload={onReload} />)
}

// Spec 028 (T018, US1, FR-001–FR-003, FR-016, contracts §1).
describe('ReceptionGroupHandlingPanel (spec 028 T018)', () => {
  beforeEach(() => {
    updateMock.mockReset()
    onSaved.mockReset()
    onReload.mockReset()
  })

  test('spec 028 FR-001 muestra el grupo, el modo con sus dos opciones, la sugerencia y los lotes con sus cantidades', async () => {
    renderPanel(group())

    expect(screen.getByText('Incineración · Veolia')).toBeInTheDocument()
    expect(screen.getByRole('combobox', { name: 'Manejo · Incineración · Veolia' })).toHaveTextContent('Agrupado')
    expect(screen.getByText('Sugerido: Agrupado')).toBeInTheDocument()
    expect(screen.getByLabelText(/Nombre del agrupado/)).toHaveValue('Agrupado Incineración · MDE-2026-000001')

    const lots = screen.getByRole('table', { name: 'Residuos recibidos · Incineración · Veolia' })
    expect(within(lots).getByText('1.500 kg')).toBeInTheDocument()
    expect(within(lots).getByText('1.545 kg')).toBeInTheDocument()

    fireEvent.click(screen.getByRole('combobox', { name: 'Manejo · Incineración · Veolia' }))
    const listbox = await screen.findByRole('listbox')
    expect(within(listbox).getAllByRole('option').map((option) => option.textContent)).toEqual(['Agrupado', 'Por residuo'])
  })

  test('spec 028 FR-002 al elegir Agrupado precarga el nombre propuesto y guarda con la versión', async () => {
    const saved = handling({ mode: 'GROUPED', grouped_name: 'Agrupado Incineración · MDE-2026-000001', version: 3 })
    updateMock.mockResolvedValue(saved)
    renderPanel(group({ mode: 'PER_WASTE', grouped_name: null, suggested_mode: 'PER_WASTE' }))

    expect(screen.queryByLabelText(/Nombre del agrupado/)).not.toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Guardar manejo · Incineración · Veolia' })).toBeDisabled()

    await choose('Manejo · Incineración · Veolia', 'Agrupado')
    expect(screen.getByLabelText(/Nombre del agrupado/)).toHaveValue('Agrupado Incineración · MDE-2026-000001')
    fireEvent.change(screen.getByLabelText(/Nombre del agrupado/), { target: { value: '  Hospitalarios lote 1  ' } })
    fireEvent.click(screen.getByRole('button', { name: 'Guardar manejo · Incineración · Veolia' }))

    await waitFor(() => expect(updateMock).toHaveBeenCalledWith(9, { expected_version: 2, mode: 'GROUPED', grouped_name: 'Hospitalarios lote 1' }))
    await waitFor(() => expect(onSaved).toHaveBeenCalledWith(11, saved))
    expect(await screen.findByRole('status')).toHaveTextContent('Manejo guardado.')
  })

  test('spec 028 FR-002 el nombre del agrupado es obligatorio en el cliente', async () => {
    renderPanel(group())
    fireEvent.change(screen.getByLabelText(/Nombre del agrupado/), { target: { value: '   ' } })
    fireEvent.click(screen.getByRole('button', { name: 'Guardar manejo · Incineración · Veolia' }))
    expect(await screen.findByText('Escriba el nombre del residuo agrupado.')).toBeInTheDocument()
    expect(updateMock).not.toHaveBeenCalled()
  })

  test('spec 028 FR-001 cambiar a Por residuo no manda nombre', async () => {
    updateMock.mockResolvedValue(handling({ mode: 'PER_WASTE', grouped_name: null, version: 3 }))
    renderPanel(group())
    await choose('Manejo · Incineración · Veolia', 'Por residuo')
    fireEvent.click(screen.getByRole('button', { name: 'Guardar manejo · Incineración · Veolia' }))
    await waitFor(() => expect(updateMock).toHaveBeenCalledWith(9, { expected_version: 2, mode: 'PER_WASTE' }))
  })

  test('spec 028 FR-003 bloqueado: controles deshabilitados y la explicación del backend', () => {
    renderPanel(
      group({ can_change: false, can_rename: false, locked_reason: 'El grupo ya tiene tratamientos registrados; ya no se puede cambiar entre Agrupado y Por residuo.' })
    )
    expect(screen.getByRole('combobox', { name: 'Manejo · Incineración · Veolia' })).toBeDisabled()
    expect(screen.getByLabelText(/Nombre del agrupado/)).toBeDisabled()
    expect(screen.queryByRole('button', { name: /Guardar manejo/ })).not.toBeInTheDocument()
    expect(screen.getByRole('note')).toHaveTextContent('El grupo ya tiene tratamientos registrados')
  })

  test('spec 028 FR-016 sin permiso para elegir (sin locked_reason) dice quién puede hacerlo', () => {
    renderPanel(group({ can_change: false, can_rename: false, locked_reason: null }))
    expect(screen.getByRole('combobox', { name: 'Manejo · Incineración · Veolia' })).toBeDisabled()
    expect(screen.getByRole('note')).toHaveTextContent('Solo Operaciones o el Administrador del gestor receptor')
  })

  test('spec 028 FR-003 con movimiento (can_rename sin can_change) el modo queda fijo pero el agrupado se puede renombrar', async () => {
    const saved = handling({ can_change: false, can_rename: true, grouped_name: 'Hospitalarios lote 1', version: 3 })
    updateMock.mockResolvedValue(saved)
    renderPanel(group({ can_change: false, can_rename: true, locked_reason: 'El grupo ya tiene tratamientos registrados; ya no se puede cambiar entre Agrupado y Por residuo.' }))
    expect(screen.getByRole('combobox', { name: 'Manejo · Incineración · Veolia' })).toBeDisabled()
    expect(screen.getByRole('note')).toHaveTextContent('El grupo ya tiene tratamientos registrados')
    expect(screen.getByRole('note')).toHaveTextContent('Todavía puede cambiar el nombre del agrupado.')
    const name = screen.getByLabelText(/Nombre del agrupado/)
    expect(name).toBeEnabled()
    fireEvent.change(name, { target: { value: 'Hospitalarios lote 1' } })
    fireEvent.click(screen.getByRole('button', { name: 'Guardar manejo · Incineración · Veolia' }))
    await waitFor(() => expect(updateMock).toHaveBeenCalledWith(9, { expected_version: 2, mode: 'GROUPED', grouped_name: 'Hospitalarios lote 1' }))
  })

  test('spec 028 §1 409 HANDLING_CHANGED avisa y recarga la recepción', async () => {
    updateMock.mockRejectedValue(new ConflictError('El manejo del grupo cambió.', { code: 'HANDLING_CHANGED' }))
    renderPanel(group())
    await choose('Manejo · Incineración · Veolia', 'Por residuo')
    fireEvent.click(screen.getByRole('button', { name: 'Guardar manejo · Incineración · Veolia' }))
    expect(await screen.findByRole('alert')).toHaveTextContent('Otra persona cambió el manejo de este grupo mientras lo editaba')
    expect(onReload).toHaveBeenCalled()
  })

  test('spec 028 §1 422 NAME_REQUIRED queda junto al nombre y precarga el propuesto del servidor', async () => {
    updateMock.mockRejectedValue(
      new ApiValidationError('x', { grouped_name: ['Escriba el nombre del residuo agrupado.'] }, { code: 'NAME_REQUIRED', proposed_name: 'Agrupado Incineración · MDE-9' })
    )
    renderPanel(group({ mode: 'PER_WASTE', grouped_name: null, proposed_name: null }))
    await choose('Manejo · Incineración · Veolia', 'Agrupado')
    fireEvent.change(screen.getByLabelText(/Nombre del agrupado/), { target: { value: 'x' } })
    fireEvent.click(screen.getByRole('button', { name: 'Guardar manejo · Incineración · Veolia' }))
    expect(await screen.findByText('Escriba el nombre del residuo agrupado.')).toBeInTheDocument()
    expect(screen.getByLabelText(/Nombre del agrupado/)).toHaveValue('x')
  })

  test('spec 028 FR-003 422 HANDLING_LOCKED muestra el motivo y recarga', async () => {
    updateMock.mockRejectedValue(new ApiValidationError('x', { mode: ['El grupo ya tiene saldo cerrado.'] }, { code: 'HANDLING_LOCKED' }))
    renderPanel(group())
    await choose('Manejo · Incineración · Veolia', 'Por residuo')
    fireEvent.click(screen.getByRole('button', { name: 'Guardar manejo · Incineración · Veolia' }))
    expect(await screen.findByRole('alert')).toHaveTextContent('El grupo ya tiene saldo cerrado.')
    expect(onReload).toHaveBeenCalled()
  })
})
