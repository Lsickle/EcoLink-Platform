import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { beforeEach, describe, expect, test, vi } from 'vitest'
import { ApiValidationError, ConflictError } from 'app/features/admin/api'
import { ReassignResourcesDialog, type ReassignRoute } from './ReassignResourcesDialog'
import type { RouteResources } from './RouteHeaderFields'

const reassignMock = vi.fn()

vi.mock('app/features/admin/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/api')>()
  return { ...actual, reassignCollectionRoute: (...args: unknown[]) => reassignMock(...args) }
})

async function pick(option: HTMLElement) {
  await act(async () => {
    fireEvent.pointerDown(option)
    fireEvent.click(option)
  })
}

const vehicle = (id: number, plate: string, overrides: Record<string, unknown> = {}) => ({
  id,
  plate_number: plate,
  vehicle_type: { id: 2, name: 'Camión' },
  operational_status: 'ACTIVE',
  max_load_capacity: '1000.00',
  capacity_unit: 'KG',
  max_volume_m3: null,
  capacity_kg: 1000,
  capacity_m3: null,
  branch_id: 20,
  is_assignable: true,
  ...overrides,
})

const resources = (overrides: Partial<RouteResources> = {}): RouteResources => ({
  vehicles: [vehicle(4, 'TSX123'), vehicle(7, 'WPN456', { capacity_kg: 300 }), vehicle(6, 'OUT999', { is_assignable: false })],
  drivers: [
    { id: 8, person: { id: 1, full_name: 'Luis Pérez' } },
    { id: 12, person: { id: 2, full_name: 'Ana Gómez' } },
    { id: 14, person: { id: 3, full_name: 'Pedro Ruiz' } },
  ],
  assistants: [
    { id: 8, person: { id: 1, full_name: 'Luis Pérez' } },
    { id: 12, person: { id: 2, full_name: 'Ana Gómez' } },
    { id: 14, person: { id: 3, full_name: 'Pedro Ruiz' } },
  ],
  branches: [],
  isLoading: false,
  error: null,
  ...overrides,
})

const route = (overrides: Partial<ReassignRoute> = {}): ReassignRoute => ({
  id: 51,
  version: 7,
  status: { code: 'CONF', name: 'Confirmado' },
  vehicle: { id: 4, plate_number: 'TSX123', capacity_kg: 1000, capacity_m3: null, is_assignable: true },
  driver: { id: 8, person: { full_name: 'Luis Pérez' } },
  assistant: { id: 12, person: { full_name: 'Ana Gómez' } },
  max_load_kg: 450,
  ...overrides,
})

function renderDialog(routeOverrides: Partial<ReassignRoute> = {}, resourceOverrides: Partial<RouteResources> = {}) {
  const props = { route: route(routeOverrides), resources: resources(resourceOverrides), onClose: vi.fn(), onDone: vi.fn(), onConflict: vi.fn() }
  render(<ReassignResourcesDialog {...props} />)
  return props
}

const result = { collection_route: { id: 51, version: 8 }, warnings: [] }

// Spec 016 (T022, US1, US3, US4; contracts "reassign").
describe('ReassignResourcesDialog', () => {
  beforeEach(() => vi.clearAllMocks())

  test('los Selects muestran los recursos actuales y sus opciones (prop `items`)', async () => {
    renderDialog()
    const vehicleSelect = screen.getByRole('combobox', { name: 'Vehículo' })
    expect(vehicleSelect).toHaveTextContent('TSX123 · Camión')
    expect(screen.getByRole('combobox', { name: 'Conductor' })).toHaveTextContent('Luis Pérez')
    expect(screen.getByRole('combobox', { name: 'Auxiliar' })).toHaveTextContent('Ana Gómez')

    fireEvent.click(vehicleSelect)
    expect(await screen.findByRole('option', { name: 'WPN456 · Camión' })).toBeInTheDocument()
    expect(screen.getByRole('option', { name: 'OUT999 (no disponible)' })).toHaveAttribute('aria-disabled', 'true')
    await pick(screen.getByRole('option', { name: 'WPN456 · Camión' }))
    expect(vehicleSelect).toHaveTextContent('WPN456 · Camión')

    fireEvent.click(screen.getByRole('combobox', { name: 'Conductor' }))
    expect(await screen.findByRole('option', { name: 'Pedro Ruiz' })).toBeInTheDocument()
    await pick(screen.getByRole('option', { name: 'Pedro Ruiz' }))
    expect(screen.getByRole('combobox', { name: 'Conductor' })).toHaveTextContent('Pedro Ruiz')

    fireEvent.click(screen.getByRole('combobox', { name: 'Auxiliar' }))
    expect(await screen.findByRole('option', { name: 'Sin auxiliar' })).toBeInTheDocument()
    // El conductor elegido no se ofrece como auxiliar.
    expect(screen.queryByRole('option', { name: 'Pedro Ruiz' })).not.toBeInTheDocument()
  })

  test('Confirmado: motivo opcional; manda solo lo que cambió', async () => {
    reassignMock.mockResolvedValue(result)
    const props = renderDialog()
    expect(screen.getByLabelText('Motivo')).not.toHaveAttribute('aria-required', 'true')
    expect(screen.getByText('No incluyas datos de salud ni información personal sensible.')).toBeInTheDocument()

    fireEvent.click(screen.getByRole('combobox', { name: 'Conductor' }))
    await pick(await screen.findByRole('option', { name: 'Pedro Ruiz' }))
    fireEvent.click(screen.getByRole('button', { name: 'Reasignar' }))
    await waitFor(() => expect(reassignMock).toHaveBeenCalledWith(51, { expectedVersion: 7, transportPersonnelId: 14, reason: null }))
    expect(props.onDone).toHaveBeenCalledWith(result)
  })

  test('quita el auxiliar con "Sin auxiliar" (`null`)', async () => {
    reassignMock.mockResolvedValue(result)
    renderDialog()
    fireEvent.click(screen.getByRole('combobox', { name: 'Auxiliar' }))
    await pick(await screen.findByRole('option', { name: 'Sin auxiliar' }))
    fireEvent.click(screen.getByRole('button', { name: 'Reasignar' }))
    await waitFor(() => expect(reassignMock).toHaveBeenCalledWith(51, { expectedVersion: 7, assistantPersonnelId: null, reason: null }))
  })

  test('En ruta: el motivo es obligatorio y se explica el tramo', async () => {
    renderDialog({ status: { code: 'EJEC', name: 'En ruta' } })
    const reason = screen.getByLabelText('Motivo')
    expect(reason).toHaveAttribute('aria-required', 'true')
    expect(screen.getByText(/se registra un transbordo/)).toBeInTheDocument()
    fireEvent.click(screen.getByRole('combobox', { name: 'Vehículo' }))
    await pick(await screen.findByRole('option', { name: 'WPN456 · Camión' }))
    fireEvent.click(screen.getByRole('button', { name: 'Reasignar' }))
    expect(await screen.findByText('Indique el motivo (mínimo 3 caracteres): el recorrido está En ruta.')).toBeInTheDocument()
    expect(reassignMock).not.toHaveBeenCalled()

    reassignMock.mockResolvedValue(result)
    fireEvent.change(reason, { target: { value: 'Falla mecánica' } })
    fireEvent.click(screen.getByRole('button', { name: 'Reasignar' }))
    await waitFor(() => expect(reassignMock).toHaveBeenCalledWith(51, { expectedVersion: 7, vehicleId: 7, reason: 'Falla mecánica' }))
  })

  test('sin cambios no llama al servidor', async () => {
    renderDialog()
    fireEvent.click(screen.getByRole('button', { name: 'Reasignar' }))
    expect(await screen.findByRole('alert')).toHaveTextContent('No hay cambios')
    expect(reassignMock).not.toHaveBeenCalled()
  })

  test('advierte (sin bloquear) si la carga supera la capacidad del vehículo elegido', async () => {
    renderDialog()
    fireEvent.click(screen.getByRole('combobox', { name: 'Vehículo' }))
    await pick(await screen.findByRole('option', { name: 'WPN456 · Camión' }))
    expect(screen.getByRole('status', { name: 'Advertencia de capacidad' })).toHaveTextContent('450 kg')
    expect(screen.getByRole('button', { name: 'Reasignar' })).toBeEnabled()
  })

  test('422 CREW_ACCOUNT_REQUIRED lista quién no tiene cuenta', async () => {
    reassignMock.mockRejectedValue(
      new ApiValidationError('Datos inválidos.', { crew: ['La tripulación no tiene cuenta activa.'] }, {
        code: 'CREW_ACCOUNT_REQUIRED',
        missing_crew: [{ role: 'AUXILIAR', transport_personnel_id: 12, name: 'Ana Gómez' }],
      })
    )
    renderDialog()
    fireEvent.click(screen.getByRole('combobox', { name: 'Conductor' }))
    await pick(await screen.findByRole('option', { name: 'Pedro Ruiz' }))
    fireEvent.click(screen.getByRole('button', { name: 'Reasignar' }))
    const block = await screen.findByRole('alert', { name: 'Tripulación sin cuenta activa' })
    expect(within(block).getByText('Auxiliar:')).toBeInTheDocument()
    expect(within(block).getByRole('link', { name: 'Ana Gómez' })).toHaveAttribute('href', '/admin/transport-personnel/12')
  })

  test.each([
    ['NOTHING_TO_CHANGE', 'No hay cambios: el vehículo, el conductor y el auxiliar son los mismos.'],
    ['ROUTE_NOT_REASSIGNABLE', 'Solo se reasignan recorridos Confirmados o En ruta.'],
  ])('422 %s muestra el mensaje del servidor', async (code, message) => {
    reassignMock.mockRejectedValue(new ApiValidationError('Datos inválidos.', { status: [message] }, { code }))
    renderDialog()
    fireEvent.click(screen.getByRole('combobox', { name: 'Conductor' }))
    await pick(await screen.findByRole('option', { name: 'Pedro Ruiz' }))
    fireEvent.click(screen.getByRole('button', { name: 'Reasignar' }))
    expect(await screen.findByRole('alert')).toHaveTextContent(message)
  })

  test('422 de validación por campo se muestra junto al campo', async () => {
    reassignMock.mockRejectedValue(new ApiValidationError('Datos inválidos.', { vehicle_id: ['El vehículo no está disponible.'] }))
    renderDialog()
    fireEvent.click(screen.getByRole('combobox', { name: 'Vehículo' }))
    await pick(await screen.findByRole('option', { name: 'WPN456 · Camión' }))
    fireEvent.click(screen.getByRole('button', { name: 'Reasignar' }))
    expect(await screen.findByText('El vehículo no está disponible.')).toBeInTheDocument()
  })

  test('409 avisa al padre (recarga)', async () => {
    reassignMock.mockRejectedValue(new ConflictError('Conflicto.'))
    const props = renderDialog()
    fireEvent.click(screen.getByRole('combobox', { name: 'Conductor' }))
    await pick(await screen.findByRole('option', { name: 'Pedro Ruiz' }))
    fireEvent.click(screen.getByRole('button', { name: 'Reasignar' }))
    await waitFor(() => expect(props.onConflict).toHaveBeenCalled())
  })
})
