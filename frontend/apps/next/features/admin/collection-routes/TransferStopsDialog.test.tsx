import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { beforeEach, describe, expect, test, vi } from 'vitest'
import { ApiValidationError, ConflictError, type CollectionRouteStop } from 'app/features/admin/api'
import { TransferStopsDialog, transferableStops, type TransferRoute } from './TransferStopsDialog'

const fetchRoutesMock = vi.fn()
const transferMock = vi.fn()

vi.mock('app/features/admin/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/api')>()
  return {
    ...actual,
    fetchCollectionRoutes: (...args: unknown[]) => fetchRoutesMock(...args),
    transferCollectionRouteStops: (...args: unknown[]) => transferMock(...args),
  }
})

async function pick(option: HTMLElement) {
  await act(async () => {
    fireEvent.pointerDown(option)
    fireEvent.click(option)
  })
}

function pickup(id: number, sequence: number, overrides: Record<string, unknown> = {}) {
  return {
    id,
    stop_sequence: sequence,
    stop_type: 'PICKUP',
    execution_status: 'PENDING',
    leg_km: null,
    cumulative_km: null,
    load_after: null,
    executed_at: null,
    transport_schedule_id: id * 10,
    schedule_number: `PRG-${id}`,
    service_request: { id: id + 1000, request_code: `SOL-2026-0${id}`, flow_type: 'DIRECT', is_exclusive_service: false },
    generator: { id: 77, legal_name: `Generador ${id}` },
    branch: { id: 140, name: `Sede ${id}`, address: null, locality: null },
    pickup_window_start: null,
    pickup_window_end: null,
    unload_stop_id: 99,
    items: [],
    missing_weight: false,
    missing_volume: false,
    not_collected_reason: null,
    manifest_load: null,
    checkpoints: { arrival: null, departure: null, dwell_seconds: null, voided: [] },
    ...overrides,
  } as unknown as CollectionRouteStop
}

const unload = {
  id: 99,
  stop_sequence: 5,
  stop_type: 'UNLOAD',
  execution_status: 'PENDING',
  leg_km: null,
  cumulative_km: null,
  load_after: null,
  executed_at: null,
  unload_branch: { id: 55, name: 'Planta Mosquera', organization_id: 31 },
  planned_arrival_at: null,
  unload_request: null,
} as unknown as CollectionRouteStop

const source = (): TransferRoute => ({
  id: 51,
  version: 7,
  route_code: 'RUTA-31-ORIGEN',
  stops: [
    pickup(41, 1),
    pickup(42, 2, { pickup_window_start: '2026-11-15T13:00:00Z', pickup_window_end: '2026-11-15T15:00:00Z' }),
    pickup(43, 3, { execution_status: 'COLLECTED' }),
    pickup(44, 4, { checkpoints: { arrival: { id: 1, recorded_at: '2026-11-15T12:00:00Z', recorded_by: null, source: 'USER', can_void: false }, departure: null, dwell_seconds: null, voided: [] } }),
    unload,
  ],
})

const row = (id: number, code: string, status: { code: string; name: string }, overrides: Record<string, unknown> = {}) => ({
  id,
  route_code: code,
  status,
  departure_at: '2026-11-16T12:00:00Z',
  planned_end_at: null,
  pickup_count: 1,
  unload_count: 1,
  total_km: null,
  km_is_partial: false,
  max_load_kg: null,
  max_load_m3: null,
  has_missing_weight: false,
  has_missing_volume: false,
  is_exclusive: false,
  version: 3,
  vehicle: { id: 7, plate_number: 'WPN456' },
  route_date: '2026-11-16',
  read_only: false,
  view: 'full',
  ...overrides,
})

function mockTargets() {
  fetchRoutesMock.mockImplementation((params: { status: string }) => {
    const data =
      params.status === 'BOR'
        ? [row(15, 'RUTA-31-DESTINO', { code: 'BOR', name: 'Borrador' })]
        : params.status === 'CONF'
          ? [row(51, 'RUTA-31-ORIGEN', { code: 'CONF', name: 'Confirmado' }), { id: 70, route_code: 'RUTA-CADENA', read_only: true, view: 'chain', status: null, stops: [] }]
          : [row(16, 'RUTA-31-ENRUTA', { code: 'EJEC', name: 'En ruta' }, { version: 9, vehicle: { id: 8, plate_number: 'ZZZ999' }, route_date: '2026-11-15' })]
    return Promise.resolve({ data, meta: { current_page: 1, last_page: 1, total: data.length } })
  })
}

function renderDialog(organizationId?: number) {
  const props = { route: source(), organizationId, onClose: vi.fn(), onDone: vi.fn(), onConflict: vi.fn() }
  render(<TransferStopsDialog {...props} />)
  return props
}

async function fillValid() {
  fireEvent.click(screen.getByRole('checkbox', { name: /Parada 1 · SOL-2026-041/ }))
  fireEvent.click(await screen.findByRole('combobox', { name: 'Recorrido destino' }))
  await pick(await screen.findByRole('option', { name: /RUTA-31-DESTINO/ }))
  fireEvent.change(screen.getByLabelText('Motivo'), { target: { value: 'Vehículo sin cupo' } })
}

// Spec 016 (T023, US2; contracts "transfer-stops").
describe('transferableStops', () => {
  test('solo recolecciones pendientes sin marcas, resultado ni manifiesto', () => {
    expect(transferableStops(source().stops).map((stop) => stop.id)).toEqual([41, 42])
  })

  test('excluye paradas con marcas anuladas o con hora de ejecución (el backend las rechaza)', () => {
    const voided = {
      id: 9,
      checkpoint_type: 'ARRIVAL',
      recorded_at: '2026-11-15T12:00:00Z',
      recorded_by: null,
      voided_at: '2026-11-15T12:05:00Z',
      voided_by: null,
      void_reason: 'Marca por error',
    }
    const stops = [
      pickup(41, 1),
      pickup(45, 2, { checkpoints: { arrival: null, departure: null, dwell_seconds: null, voided: [voided] } }),
      pickup(46, 3, { executed_at: '2026-11-15T12:10:00Z' }),
    ]
    expect(transferableStops(stops).map((stop) => stop.id)).toEqual([41])
  })

  // Spec 016 (contracts/api.md, "Cambios en respuestas existentes"): con
  // `transferable` en la respuesta, manda el servidor (cubre `executed_by` y
  // los manifiestos anulados, que el filtro local no ve).
  test('usa `transferable` del servidor cuando viene', () => {
    const stops = [
      pickup(41, 1, { transferable: false }),
      pickup(42, 2, { transferable: true }),
      pickup(43, 3, { transferable: true, executed_at: '2026-11-15T12:10:00Z' }),
    ]
    expect(transferableStops(stops).map((stop) => stop.id)).toEqual([42, 43])
  })

  test('un descargue nunca es elegible, aunque venga `transferable`', () => {
    const stops = [...source().stops.map((stop) => ({ ...stop, transferable: stop.stop_type === 'UNLOAD' }))]
    expect(transferableStops(stops)).toEqual([])
  })
})

describe('TransferStopsDialog', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    mockTargets()
  })

  test('lista las paradas elegibles y los destinos (BOR, CONF, EJEC, otros, con fecha y placa)', async () => {
    renderDialog()
    await waitFor(() => expect(fetchRoutesMock).toHaveBeenCalledTimes(3))
    for (const status of ['BOR', 'CONF', 'EJEC']) expect(fetchRoutesMock).toHaveBeenCalledWith(expect.objectContaining({ status, perPage: 50 }))

    expect(screen.getByRole('checkbox', { name: /Parada 1 · SOL-2026-041/ })).toBeInTheDocument()
    expect(screen.getByRole('checkbox', { name: /Parada 2 · SOL-2026-042/ })).toBeInTheDocument()
    expect(screen.queryByRole('checkbox', { name: /SOL-2026-043/ })).not.toBeInTheDocument()
    expect(screen.queryByRole('checkbox', { name: /SOL-2026-044/ })).not.toBeInTheDocument()
    // La franja propia se avisa: solo va a un recorrido del mismo día (aclaración 14).
    expect(screen.getByText(/Franja propia/)).toBeInTheDocument()

    fireEvent.click(screen.getByRole('combobox', { name: 'Recorrido destino' }))
    expect(await screen.findByRole('option', { name: 'RUTA-31-DESTINO · 16/11/2026 · WPN456 · Borrador' })).toBeInTheDocument()
    expect(screen.getByRole('option', { name: 'RUTA-31-ENRUTA · 15/11/2026 · ZZZ999 · En ruta' })).toBeInTheDocument()
    expect(screen.queryByRole('option', { name: /RUTA-31-ORIGEN/ })).not.toBeInTheDocument()
    expect(screen.queryByRole('option', { name: /RUTA-CADENA/ })).not.toBeInTheDocument()
  })

  test('el personal de EcoLink pide los destinos de la organización del recorrido', async () => {
    renderDialog(31)
    await waitFor(() => expect(fetchRoutesMock).toHaveBeenCalledWith(expect.objectContaining({ organizationId: 31 })))
  })

  test('motivo obligatorio y al menos una parada', async () => {
    renderDialog()
    expect(screen.getByLabelText('Motivo')).toHaveAttribute('aria-required', 'true')
    fireEvent.click(screen.getByRole('button', { name: 'Traspasar' }))
    expect(await screen.findByText('Elija al menos una recolección.')).toBeInTheDocument()
    expect(screen.getByText('Elija el recorrido destino.')).toBeInTheDocument()
    expect(screen.getByText('Indique el motivo (mínimo 3 caracteres).')).toBeInTheDocument()
    expect(transferMock).not.toHaveBeenCalled()
  })

  test('traspasa con las dos versiones y entrega el resultado', async () => {
    const result = { source_route: { id: 51 }, target_route: { id: 15, route_code: 'RUTA-31-DESTINO' }, warnings: [] }
    transferMock.mockResolvedValue(result)
    const props = renderDialog()
    await fillValid()
    fireEvent.click(screen.getByRole('button', { name: 'Traspasar' }))
    await waitFor(() =>
      expect(transferMock).toHaveBeenCalledWith(51, { expectedVersion: 7, targetRouteId: 15, targetExpectedVersion: 3, stopIds: [41], reason: 'Vehículo sin cupo' })
    )
    expect(props.onDone).toHaveBeenCalledWith(result, [41])
  })

  test.each([
    'STOP_NOT_TRANSFERABLE',
    'NO_PENDING_COMPATIBLE_UNLOAD',
    'PLANT_NOT_TREATMENT_BRANCH',
    'PICKUP_WINDOW_DATE_MISMATCH',
  ])('422 %s muestra el mensaje y las paradas afectadas', async (code) => {
    transferMock.mockRejectedValue(new ApiValidationError('Datos inválidos.', { stop_ids: [`Mensaje ${code}`] }, { code, stop_ids: [41] }))
    renderDialog()
    await fillValid()
    fireEvent.click(screen.getByRole('button', { name: 'Traspasar' }))
    const alert = await screen.findByRole('alert', { name: 'Error del traspaso' })
    expect(alert).toHaveTextContent(`Mensaje ${code}`)
    expect(within(alert).getByText('Parada 1 · SOL-2026-041 · Generador 41')).toBeInTheDocument()
  })

  test('422 TARGET_NOT_AVAILABLE y el de servicio exclusivo (sin `code`)', async () => {
    transferMock.mockRejectedValueOnce(
      new ApiValidationError('Datos inválidos.', { target_route_id: ['El recorrido destino no está disponible.'] }, { code: 'TARGET_NOT_AVAILABLE' })
    )
    renderDialog()
    await fillValid()
    fireEvent.click(screen.getByRole('button', { name: 'Traspasar' }))
    expect(await screen.findByRole('alert', { name: 'Error del traspaso' })).toHaveTextContent('El recorrido destino no está disponible.')

    transferMock.mockRejectedValueOnce(new ApiValidationError('Datos inválidos.', { stop_ids: ['Un servicio exclusivo va solo en el recorrido.'] }))
    fireEvent.click(screen.getByRole('button', { name: 'Traspasar' }))
    expect(await screen.findByText('Un servicio exclusivo va solo en el recorrido.')).toBeInTheDocument()
  })

  test('409 avisa al padre (recarga)', async () => {
    transferMock.mockRejectedValue(new ConflictError('Conflicto.'))
    const props = renderDialog()
    await fillValid()
    fireEvent.click(screen.getByRole('button', { name: 'Traspasar' }))
    await waitFor(() => expect(props.onConflict).toHaveBeenCalled())
  })

  test('sin recolecciones elegibles lo dice', async () => {
    const props = { route: { ...source(), stops: [unload] }, onClose: vi.fn(), onDone: vi.fn() }
    render(<TransferStopsDialog {...props} />)
    expect(screen.getByText(/No hay recolecciones pendientes para traspasar/)).toBeInTheDocument()
  })
})
