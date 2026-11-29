import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { beforeEach, describe, expect, test, vi } from 'vitest'
import { ApiValidationError, ForbiddenError } from 'app/lib/api-client'
import type { AdminServiceRequestItem } from 'app/features/admin/types'
import { ServiceRequestQuantitiesBlock } from './ServiceRequestQuantitiesBlock'

const historyMock = vi.fn()
const correctMock = vi.fn()

vi.mock('app/features/admin/receivedLotsApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/receivedLotsApi')>()
  return {
    ...actual,
    listItemQuantityHistory: (...args: unknown[]) => historyMock(...args),
    correctWasteQuantity: (...args: unknown[]) => correctMock(...args),
  }
})

const ALL_STAGES = {
  initial_kg: '50.000',
  loaded_kg: '48.000',
  unloaded_kg: '47.000',
  conciliated_kg: '47.000',
  distributed_kg: '47.000',
  treated_kg: null,
  certified_kg: null,
}

function item(overrides: Partial<AdminServiceRequestItem> = {}): AdminServiceRequestItem {
  return {
    id: 40,
    uuid: 'sri-40',
    service_request_id: 7,
    item_sequence: 1,
    waste_id: 20,
    waste_treatment_approval_id: 100,
    waste_name_snapshot: 'Aceite Lubricante Usado',
    waste_code_snapshot: 'RSI-001',
    treatment_snapshot: 'Coprocesamiento',
    estimated_quantity: '50.00',
    actual_quantity: null,
    estimated_weight: null,
    actual_weight: null,
    measurement_unit_id: 1,
    packaging_type: null,
    physical_state_id: null,
    is_stackable: false,
    requires_forklift: false,
    requires_isolation: false,
    height: null,
    width: null,
    length: null,
    calculated_volume: null,
    item_status_id: 1,
    observations: null,
    is_active: true,
    metadata: null,
    created_at: '2026-11-01T00:00:00Z',
    updated_at: '2026-11-01T00:00:00Z',
    treatment_status: 'PENDING',
    quantities: ALL_STAGES,
    can_correct: [],
    ...overrides,
  }
}

const onItemUpdated = vi.fn()

function renderBlock(items: AdminServiceRequestItem[]) {
  return render(<ServiceRequestQuantitiesBlock items={items} onItemUpdated={onItemUpdated} />)
}

function rowOf(name: string): HTMLElement {
  const table = screen.getByRole('table', { name: 'Cantidades por etapa' })
  const row = within(table).getByText(name).closest('tr')
  if (!row) throw new Error(`Sin fila para ${name}`)
  return row
}

// Spec 028 (T021, US7, FR-019–FR-025, contracts §5).
describe('ServiceRequestQuantitiesBlock (spec 028 T021)', () => {
  beforeEach(() => {
    historyMock.mockReset()
    correctMock.mockReset()
    onItemUpdated.mockReset()
  })

  test('spec 028 FR-019 generador: las 7 etapas en orden; lo que aún no ocurre queda vacío', () => {
    renderBlock([item()])
    const table = screen.getByRole('table', { name: 'Cantidades por etapa' })
    expect(within(table).getAllByRole('columnheader').map((header) => header.textContent)).toEqual([
      'Residuo',
      'Inicial',
      'Cargada',
      'Descargada',
      'Conciliada',
      'Distribuida',
      'Tratada',
      'Certificada',
      'Acciones',
    ])
    const cells = within(rowOf('Aceite Lubricante Usado')).getAllByRole('cell')
    expect(cells.slice(1, 8).map((cell) => cell.textContent)).toEqual(['50 kg', '48 kg', '47 kg', '47 kg', '47 kg', '—', '—'])
  })

  test('spec 028 FR-025 gestor: solo las claves que vienen (desde descargada)', () => {
    renderBlock([item({ quantities: { unloaded_kg: '66.000', conciliated_kg: '66.000', distributed_kg: null, treated_kg: null, certified_kg: null } })])
    const headers = within(screen.getByRole('table', { name: 'Cantidades por etapa' })).getAllByRole('columnheader').map((header) => header.textContent)
    expect(headers).toEqual(['Residuo', 'Descargada', 'Conciliada', 'Distribuida', 'Tratada', 'Certificada', 'Acciones'])
  })

  test('spec 028 FR-025 sin claves visibles (otro actor) no se muestra la tabla', () => {
    const { container } = renderBlock([item({ quantities: {} })])
    expect(container).toBeEmptyDOMElement()
  })

  test('spec 028 Clarification 13 en un ítem GROUPED (lot_kind) la tratada en null se muestra como 0, aun pendiente', () => {
    renderBlock([item({ lot_kind: 'GROUPED', treatment_status: 'PENDING' })])
    const cells = within(rowOf('Aceite Lubricante Usado')).getAllByRole('cell')
    expect(cells[6]).toHaveTextContent('0 kg')
    expect(cells[7]).toHaveTextContent('—')
  })

  test('spec 028 Clarification 13 Por residuo (o sin lote) la tratada en null queda vacía', () => {
    renderBlock([item({ lot_kind: 'PER_WASTE', treatment_status: 'IN_PROGRESS' })])
    expect(within(rowOf('Aceite Lubricante Usado')).getAllByRole('cell')[6]).toHaveTextContent('—')
  })

  test('spec 028 FR-023 el historial se abre en un diálogo con etapa, antes, después, origen, motivo, quién y cuándo', async () => {
    historyMock.mockResolvedValue([
      { stage: 'INITIAL', old_kg: null, new_kg: '50.000', source: 'SERVICE_REQUEST', reason: null, user: { name: 'Ana Ruiz' }, user_hidden: false, created_at: '2026-11-28T13:00:00Z' },
      { stage: 'LOADED', old_kg: '48.000', new_kg: '47.500', source: 'MANUAL', reason: 'Báscula descalibrada', user: null, user_hidden: true, created_at: '2026-11-28T15:00:00Z' },
      { stage: 'UNLOADED', old_kg: null, new_kg: '47.000', source: 'BACKFILL', reason: null, user: null, user_hidden: false, created_at: '2026-11-28T16:00:00Z' },
    ])
    renderBlock([item()])
    fireEvent.click(within(rowOf('Aceite Lubricante Usado')).getByRole('button', { name: 'Historial de cantidades · Aceite Lubricante Usado' }))
    const dialog = await screen.findByRole('dialog', { name: 'Historial de cantidades · Aceite Lubricante Usado' })
    expect(historyMock).toHaveBeenCalledWith(40)
    const table = await within(dialog).findByRole('table', { name: 'Cambios de cantidades' })
    const rows = within(table).getAllByRole('row').slice(1)
    expect(within(rows[0]!).getAllByRole('cell').map((cell) => cell.textContent)).toEqual(['Inicial', '—', '50 kg', 'Solicitud', '—', 'Ana Ruiz', '28/11/2026, 08:00'])
    expect(within(rows[1]!).getAllByRole('cell').map((cell) => cell.textContent)).toEqual([
      'Cargada',
      '48 kg',
      '47,5 kg',
      'Corrección manual',
      'Báscula descalibrada',
      'Otra organización',
      '28/11/2026, 10:00',
    ])
    expect(within(rows[2]!).getAllByRole('cell').map((cell) => cell.textContent)).toEqual(['Descargada', '—', '47 kg', 'Carga inicial', '—', 'Sistema', '28/11/2026, 11:00'])
  })

  test('spec 028 FR-024 sin can_correct no se ofrece "Corregir"', () => {
    renderBlock([item({ can_correct: [] })])
    expect(screen.queryByRole('button', { name: /Corregir cantidad/ })).not.toBeInTheDocument()
  })

  test('spec 028 FR-024 corrige con etapa (solo las de can_correct), valor y motivo obligatorios; actualiza el resumen', async () => {
    const updated = { id: 40, quantities: { ...ALL_STAGES, loaded_kg: '47.500' }, can_correct: ['INITIAL', 'LOADED'] }
    correctMock.mockResolvedValue(updated)
    renderBlock([item({ can_correct: ['INITIAL', 'LOADED'] })])
    fireEvent.click(within(rowOf('Aceite Lubricante Usado')).getByRole('button', { name: 'Corregir cantidad · Aceite Lubricante Usado' }))
    const dialog = await screen.findByRole('dialog', { name: 'Corregir cantidad · Aceite Lubricante Usado' })

    fireEvent.click(within(dialog).getByRole('combobox', { name: 'Etapa' }))
    const listbox = await screen.findByRole('listbox')
    expect(within(listbox).getAllByRole('option').map((option) => option.textContent)).toEqual(['Inicial', 'Cargada'])
    await act(async () => {
      const option = within(listbox).getByRole('option', { name: 'Cargada' })
      fireEvent.pointerDown(option)
      fireEvent.click(option)
    })
    const value = within(dialog).getByRole('textbox', { name: /Nuevo valor/ })
    expect(value).toHaveValue('48')

    fireEvent.change(value, { target: { value: '47,5' } })
    fireEvent.click(within(dialog).getByRole('button', { name: 'Guardar corrección' }))
    expect(within(dialog).getByText('Escriba el motivo de la corrección.')).toBeInTheDocument()
    expect(correctMock).not.toHaveBeenCalled()

    fireEvent.change(within(dialog).getByRole('textbox', { name: /Motivo/ }), { target: { value: '  Báscula descalibrada ' } })
    fireEvent.click(within(dialog).getByRole('button', { name: 'Guardar corrección' }))
    await waitFor(() => expect(correctMock).toHaveBeenCalledWith(40, { stage: 'LOADED', value_kg: 47.5, reason: 'Báscula descalibrada' }))
    await waitFor(() => expect(onItemUpdated).toHaveBeenCalledWith(40, updated))
    expect(await screen.findByRole('status')).toHaveTextContent('Cantidad corregida: Cargada de Aceite Lubricante Usado.')
  })

  test('spec 028 FR-024 422 STAGE_NOT_CORRECTABLE y 403 se muestran en el diálogo', async () => {
    correctMock.mockRejectedValueOnce(
      new ApiValidationError('x', { stage: ['Esta cantidad no se corrige a mano: la cambia la distribución.'] }, { code: 'STAGE_NOT_CORRECTABLE', process: 'DISTRIBUTED' })
    )
    renderBlock([item({ can_correct: ['INITIAL'] })])
    fireEvent.click(within(rowOf('Aceite Lubricante Usado')).getByRole('button', { name: 'Corregir cantidad · Aceite Lubricante Usado' }))
    const dialog = await screen.findByRole('dialog', { name: 'Corregir cantidad · Aceite Lubricante Usado' })
    // Una sola etapa corregible: queda elegida.
    expect(within(dialog).getByRole('combobox', { name: 'Etapa' })).toHaveTextContent('Inicial')
    fireEvent.change(within(dialog).getByRole('textbox', { name: /Motivo/ }), { target: { value: 'Error de digitación' } })
    fireEvent.click(within(dialog).getByRole('button', { name: 'Guardar corrección' }))
    expect(await within(dialog).findByRole('alert')).toHaveTextContent('Esta cantidad no se corrige a mano: la cambia la distribución.')

    correctMock.mockRejectedValueOnce(new ForbiddenError('Solo el Administrador de la organización responsable de la etapa puede corregirla.'))
    fireEvent.click(within(dialog).getByRole('button', { name: 'Guardar corrección' }))
    await waitFor(() => expect(within(dialog).getByRole('alert')).toHaveTextContent('Solo el Administrador de la organización responsable'))
  })
})
