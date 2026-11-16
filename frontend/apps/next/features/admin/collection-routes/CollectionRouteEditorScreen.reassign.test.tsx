import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { beforeEach, describe, expect, test, vi } from 'vitest'
import { CollectionRouteEditorScreen } from './CollectionRouteEditorScreen'

const fetchRouteMock = vi.fn()
const fetchResourcesMock = vi.fn()
const fetchUnloadBranchesMock = vi.fn()
const fetchRoutesMock = vi.fn()
const reassignMock = vi.fn()
const transferMock = vi.fn()

vi.mock('app/features/admin/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/api')>()
  return {
    ...actual,
    fetchCollectionRoute: (...args: unknown[]) => fetchRouteMock(...args),
    fetchCollectionRouteResources: (...args: unknown[]) => fetchResourcesMock(...args),
    fetchCollectionRouteUnloadBranches: (...args: unknown[]) => fetchUnloadBranchesMock(...args),
    fetchCollectionRoutes: (...args: unknown[]) => fetchRoutesMock(...args),
    reassignCollectionRoute: (...args: unknown[]) => reassignMock(...args),
    transferCollectionRouteStops: (...args: unknown[]) => transferMock(...args),
  }
})

vi.mock('next/navigation', () => ({ useRouter: () => ({ push: vi.fn(), replace: vi.fn() }) }))
vi.mock('signature_pad', () => ({
  default: class {
    clear() {}
    isEmpty() {
      return true
    }
    toDataURL() {
      return ''
    }
    off() {}
    addEventListener() {}
    removeEventListener() {}
  },
}))
vi.mock('./PendingCollectionsPanel', () => ({ PendingCollectionsPanel: () => null }))

const LOGISTICS = ['transport_schedules.read', 'transport_schedules.update', 'transport_schedules.cancel', 'transport_routes.execute']
const CREW = ['transport_routes.read_assigned', 'transport_routes.execute', 'manifest_loads.read', 'manifest_loads.sign']

let currentUser = { id: 1, is_platform_staff: false, tenant_organization_id: 31, permissions: LOGISTICS }

vi.mock('app/provider/auth', () => ({
  useAuth: () => ({ user: currentUser, isLoading: false, refresh: vi.fn(), logout: vi.fn() }),
  useRequireAuth: () => ({ isAuthorized: true, user: currentUser, isLoading: false }),
}))

async function pick(option: HTMLElement) {
  await act(async () => {
    fireEvent.pointerDown(option)
    fireEvent.click(option)
  })
}

const people = [
  { id: 8, person: { id: 1, full_name: 'Luis Pérez' } },
  { id: 14, person: { id: 3, full_name: 'Pedro Ruiz' } },
]
const resources = () => ({
  data: {
    vehicles: [
      { id: 4, plate_number: 'TSX123', vehicle_type: null, operational_status: 'ACTIVE', max_load_capacity: '1000', capacity_unit: 'KG', max_volume_m3: null, capacity_kg: 1000, capacity_m3: null, branch_id: 20, is_assignable: true },
      { id: 7, plate_number: 'WPN456', vehicle_type: null, operational_status: 'ACTIVE', max_load_capacity: '1000', capacity_unit: 'KG', max_volume_m3: null, capacity_kg: 1000, capacity_m3: null, branch_id: 20, is_assignable: true },
    ],
    drivers: people,
    assistants: people,
    start_branches: [{ id: 20, name: 'Base Fontibón', address: null, organization_id: 31 }],
  },
})

const noMarks = { arrival: null, departure: null, dwell_seconds: null, voided: [] }
const perms = (overrides: Record<string, boolean> = {}) => ({ can_arrive: false, can_depart: false, can_add_additional_waste: false, ...overrides })

function pickupStop(overrides: Record<string, unknown> = {}) {
  return {
    id: 901,
    stop_sequence: 1,
    stop_type: 'PICKUP',
    execution_status: 'PENDING',
    leg_km: null,
    cumulative_km: null,
    load_after: null,
    executed_at: null,
    transport_schedule_id: 3301,
    schedule_number: 'PRG-31-XYZ',
    service_request: { id: 812, request_code: 'SOL-2026-0812', flow_type: 'DIRECT', is_exclusive_service: false },
    generator: { id: 77, legal_name: 'Clínica Norte' },
    branch: { id: 140, name: 'Sede Calle 80', address: null, locality: null },
    pickup_window_start: null,
    pickup_window_end: null,
    unload_stop_id: 905,
    items: [],
    missing_weight: false,
    missing_volume: false,
    not_collected_reason: null,
    checkpoints: noMarks,
    permissions: perms({ can_arrive: true }),
    ...overrides,
  }
}

function unloadStop(overrides: Record<string, unknown> = {}) {
  return {
    id: 905,
    stop_sequence: 2,
    stop_type: 'UNLOAD',
    execution_status: 'PENDING',
    leg_km: null,
    cumulative_km: null,
    load_after: null,
    executed_at: null,
    unload_branch: { id: 55, name: 'Planta Mosquera', organization_id: 31 },
    planned_arrival_at: null,
    unload_request: null,
    checkpoints: noMarks,
    permissions: perms(),
    ...overrides,
  }
}

const startDeparture = { id: 91, recorded_at: '2026-11-15T12:05:00Z', recorded_by: { id: 1, name: 'Luis Pérez' }, source: 'USER', can_void: false }

function detail(overrides: Record<string, unknown> = {}) {
  return {
    id: 51,
    route_code: 'RUTA-31-AB12CD34',
    version: 6,
    read_only: false,
    view: 'full',
    status: { code: 'CONF', name: 'Confirmado' },
    route_date: '2026-11-15',
    departure_at: '2026-11-15T12:00:00Z',
    planned_end_at: null,
    vehicle: { id: 4, plate_number: 'TSX123', capacity_kg: 1000, capacity_m3: null, is_assignable: true },
    driver: { id: 8, person: { full_name: 'Luis Pérez' } },
    assistant: null,
    missing_crew: [],
    start_branch: { id: 20, name: 'Base Fontibón' },
    observations: null,
    return_leg_km: null,
    total_km: null,
    km_is_partial: false,
    pickup_count: 1,
    unload_count: 1,
    max_load_kg: 120,
    max_load_m3: null,
    has_missing_weight: false,
    has_missing_volume: false,
    is_exclusive: false,
    cancellation_reason: null,
    confirmed_at: null,
    started_at: null,
    finished_at: null,
    cancelled_at: null,
    segments: [],
    stops: [pickupStop(), unloadStop()],
    warnings: [],
    ...overrides,
  }
}

const inRoute = (overrides: Record<string, unknown> = {}) => detail({ status: { code: 'EJEC', name: 'En ruta' }, start_departure: startDeparture, ...overrides })

async function renderEditor(route: Record<string, unknown>) {
  fetchRouteMock.mockResolvedValue({ collection_route: route })
  render(<CollectionRouteEditorScreen routeId="51" />)
  await screen.findByText('RUTA-31-AB12CD34')
}

// Spec 016 (T022 a T025) en el detalle del recorrido.
describe('CollectionRouteEditorScreen: reasignación (spec 016)', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    currentUser = { id: 1, is_platform_staff: false, tenant_organization_id: 31, permissions: LOGISTICS }
    fetchResourcesMock.mockResolvedValue(resources())
    fetchUnloadBranchesMock.mockResolvedValue({ data: [] })
    fetchRoutesMock.mockResolvedValue({ data: [], meta: { current_page: 1, last_page: 1, total: 0 } })
  })

  test.each([
    ['CONF', 'Confirmado'],
    ['EJEC', 'En ruta'],
  ])('Logística ve "Reasignar" y "Traspasar recolecciones" en %s', async (code, name) => {
    await renderEditor(detail({ status: { code, name }, ...(code === 'EJEC' ? { start_departure: startDeparture } : {}) }))
    expect(screen.getByRole('button', { name: 'Reasignar' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Traspasar recolecciones' })).toBeInTheDocument()
  })

  test.each([
    ['BOR', 'Borrador'],
    ['FIN', 'Finalizado'],
    ['CANC', 'Cancelado'],
  ])('sin acciones rápidas en %s', async (code, name) => {
    await renderEditor(detail({ status: { code, name } }))
    expect(screen.queryByRole('button', { name: 'Reasignar' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Traspasar recolecciones' })).not.toBeInTheDocument()
  })

  test('la tripulación no ve "Reasignar" ni "Traspasar recolecciones"', async () => {
    currentUser = { id: 2, is_platform_staff: false, tenant_organization_id: 31, permissions: CREW }
    await renderEditor(inRoute({ missing_crew: null }))
    expect(screen.getByRole('button', { name: 'Registrar llegada' })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Reasignar' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Traspasar recolecciones' })).not.toBeInTheDocument()
  })

  test('"Reasignar" abre el diálogo con las opciones del editor y aplica el resultado con sus advertencias', async () => {
    reassignMock.mockResolvedValue({
      collection_route: inRoute({ version: 7, vehicle: { id: 7, plate_number: 'WPN456', capacity_kg: 1000, capacity_m3: null, is_assignable: true } }),
      warnings: [{ code: 'CAPACITY_EXCEEDED_KG', message: 'La carga supera la capacidad del vehículo (kg).' }],
    })
    await renderEditor(inRoute())
    fireEvent.click(screen.getByRole('button', { name: 'Reasignar' }))
    const dialog = await screen.findByRole('dialog', { name: 'Reasignar recursos' })
    fireEvent.click(within(dialog).getByRole('combobox', { name: 'Vehículo' }))
    await pick(await screen.findByRole('option', { name: 'WPN456' }))
    fireEvent.change(within(dialog).getByLabelText('Motivo'), { target: { value: 'Falla mecánica' } })
    fireEvent.click(within(dialog).getByRole('button', { name: 'Reasignar' }))
    await waitFor(() => expect(reassignMock).toHaveBeenCalledWith(51, { expectedVersion: 6, vehicleId: 7, reason: 'Falla mecánica' }))
    const notice = await screen.findByRole('status', { name: 'Resultado de la reasignación' })
    expect(notice).toHaveTextContent('Transbordo registrado.')
    expect(notice).toHaveTextContent('La carga supera la capacidad del vehículo (kg).')
    expect(screen.queryByRole('dialog', { name: 'Reasignar recursos' })).not.toBeInTheDocument()
  })

  test('409 al reasignar: cierra el diálogo y ofrece recargar', async () => {
    const { ConflictError } = await import('app/features/admin/api')
    reassignMock.mockRejectedValue(new ConflictError('Conflicto.'))
    await renderEditor(detail())
    fireEvent.click(screen.getByRole('button', { name: 'Reasignar' }))
    const dialog = await screen.findByRole('dialog', { name: 'Reasignar recursos' })
    fireEvent.click(within(dialog).getByRole('combobox', { name: 'Conductor' }))
    await pick(await screen.findByRole('option', { name: 'Pedro Ruiz' }))
    fireEvent.click(within(dialog).getByRole('button', { name: 'Reasignar' }))
    expect(await screen.findByRole('button', { name: 'Recargar' })).toBeInTheDocument()
  })

  test('traspaso: aplica el origen y avisa con enlace al destino', async () => {
    fetchRoutesMock.mockImplementation((params: { status: string }) =>
      Promise.resolve({
        data:
          params.status === 'BOR'
            ? [{ id: 15, route_code: 'RUTA-31-DESTINO', status: { code: 'BOR', name: 'Borrador' }, departure_at: null, planned_end_at: null, pickup_count: 0, unload_count: 0, total_km: null, km_is_partial: false, max_load_kg: null, max_load_m3: null, has_missing_weight: false, has_missing_volume: false, is_exclusive: false, version: 3, vehicle: { id: 7, plate_number: 'WPN456' }, route_date: '2026-11-16', read_only: false, view: 'full' }]
            : [],
        meta: { current_page: 1, last_page: 1, total: 0 },
      })
    )
    transferMock.mockResolvedValue({
      source_route: detail({ version: 7, stops: [unloadStop()], pickup_count: 0 }),
      target_route: detail({ id: 15, route_code: 'RUTA-31-DESTINO' }),
      warnings: [],
    })
    await renderEditor(detail())
    fireEvent.click(screen.getByRole('button', { name: 'Traspasar recolecciones' }))
    const dialog = await screen.findByRole('dialog', { name: 'Traspasar recolecciones' })
    fireEvent.click(within(dialog).getByRole('checkbox', { name: /Parada 1 · SOL-2026-0812/ }))
    fireEvent.click(within(dialog).getByRole('combobox', { name: 'Recorrido destino' }))
    await pick(await screen.findByRole('option', { name: /RUTA-31-DESTINO/ }))
    fireEvent.change(within(dialog).getByLabelText('Motivo'), { target: { value: 'Vehículo sin cupo' } })
    fireEvent.click(within(dialog).getByRole('button', { name: 'Traspasar' }))
    await waitFor(() => expect(transferMock).toHaveBeenCalled())
    const notice = await screen.findByRole('status', { name: 'Resultado de la reasignación' })
    expect(notice).toHaveTextContent('Se traspasó 1 recolección a RUTA-31-DESTINO.')
    expect(within(notice).getByRole('link', { name: 'RUTA-31-DESTINO' })).toHaveAttribute('href', '/admin/collection-routes/15')
  })

  test('muestra la historia de tramos cuando el recorrido la trae', async () => {
    await renderEditor(
      inRoute({
        segments: [
          { sequence: 1, kind: 'START', vehicle: { id: 4, plate_number: 'TSX123' }, driver: { id: 8, name: 'Luis Pérez' }, assistant: null, started_at: '2026-11-15T12:05:00Z', recorded_by: { name: 'Luis Pérez' }, reason: null, source: 'USER' },
        ],
      })
    )
    expect(screen.getByRole('table', { name: 'Historia de tramos' })).toBeInTheDocument()
  })
})

// Spec 016 (T025, aclaraciones 7 y 20): quien salió ve el recorrido en solo lectura.
describe('CollectionRouteEditorScreen: solo lectura de quien salió (spec 016)', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    currentUser = { id: 2, is_platform_staff: false, tenant_organization_id: 31, permissions: CREW }
    fetchUnloadBranchesMock.mockResolvedValue({ data: [] })
  })

  test('distintivo y sin acciones de ejecución (llegada, salida, recogido, firma)', async () => {
    await renderEditor(
      inRoute({
        read_only: true,
        view: 'past_crew',
        missing_crew: null,
        stops: [
          pickupStop({ execution_status: 'COLLECTED', checkpoints: { ...noMarks, arrival: { id: 93, recorded_at: '2026-11-15T13:00:00Z', recorded_by: { id: 2, name: 'Pedro Ruiz' }, source: 'USER', can_void: false } }, permissions: perms({ can_depart: true }), manifest_load: { id: 300, manifest_number: 'MAN-1', status: { code: 'GENERATED', name: 'Generado' }, signatures_done: 1 } }),
          pickupStop({ id: 902, stop_sequence: 2, permissions: perms({ can_arrive: true }) }),
        ],
      })
    )
    expect(screen.getByRole('status', { name: 'Solo lectura' })).toHaveTextContent('Solo lectura: ya no estás asignado a este recorrido')
    expect(screen.queryByRole('button', { name: 'Registrar llegada' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Registrar salida' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Marcar recogido' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /Firmar/ })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Reasignar' })).not.toBeInTheDocument()
    // Es la vista completa (con paradas del editor), no la del Gestor de la cadena.
    expect(screen.getAllByText('SOL-2026-0812').length).toBeGreaterThan(0)
  })

  // Spec 016 (aclaración 7, contracts/api.md): a quien salió le llegan en
  // `null` los totales y las observaciones; el total de km no se arma con
  // solo sus paradas (sería un total falso) ni muestra "0", "NaN" ni "null".
  test('totales en null: el total de km se muestra como "—"', async () => {
    await renderEditor(
      inRoute({
        read_only: true,
        view: 'past_crew',
        missing_crew: null,
        total_km: null,
        km_is_partial: false,
        max_load_kg: null,
        max_load_m3: null,
        observations: null,
        return_leg_km: null,
        total_duration_seconds: null,
        stops: [pickupStop({ execution_status: 'COLLECTED', leg_km: 12.5, permissions: perms() })],
      })
    )
    expect(screen.getByText('Total: —')).toBeInTheDocument()
    expect(screen.queryByText(/Total: 12/)).not.toBeInTheDocument()
    expect(document.body.textContent).not.toMatch(/NaN|\bnull\b|undefined/)
  })

  // Spec 016 (aclaración 7): el backend manda `leg_km` y `cumulative_km` en
  // null a quien salió; sumarlos con solo sus paradas daría un acumulado
  // falso, así que por parada no se muestran ni el km del tramo ni el acumulado.
  test('sin km del tramo ni acumulado por parada', async () => {
    await renderEditor(
      inRoute({
        read_only: true,
        view: 'past_crew',
        missing_crew: null,
        total_km: null,
        stops: [
          pickupStop({ execution_status: 'COLLECTED', leg_km: null, cumulative_km: null, permissions: perms() }),
          pickupStop({ id: 902, stop_sequence: 2, leg_km: null, cumulative_km: null, permissions: perms() }),
        ],
      })
    )
    expect(screen.getAllByText('SOL-2026-0812').length).toBeGreaterThan(0)
    expect(screen.queryByText(/Acumulado/)).not.toBeInTheDocument()
    expect(screen.queryByLabelText(/Km del tramo/)).not.toBeInTheDocument()
  })
})
