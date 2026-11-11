import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { beforeEach, describe, expect, test, vi } from 'vitest'
import { ApiValidationError, ConflictError } from 'app/features/admin/api'
import { CollectionRouteEditorScreen } from './CollectionRouteEditorScreen'

const fetchRouteMock = vi.fn()
const updateRouteMock = vi.fn()
const confirmRouteMock = vi.fn()
const cancelRouteMock = vi.fn()
const startRouteMock = vi.fn()
const finishRouteMock = vi.fn()
const unloadStopMock = vi.fn()
const fetchResourcesMock = vi.fn()
const fetchUnloadBranchesMock = vi.fn()
const pendingPanelPropsMock = vi.fn()
const collectStopMock = vi.fn()
const fetchManifestLoadMock = vi.fn()
const correctQuantitiesMock = vi.fn()
const issueManifestMock = vi.fn()
const routerPushMock = vi.fn()

vi.mock('app/features/admin/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/api')>()
  return {
    ...actual,
    fetchCollectionRoute: (...args: unknown[]) => fetchRouteMock(...args),
    updateCollectionRoute: (...args: unknown[]) => updateRouteMock(...args),
    confirmCollectionRoute: (...args: unknown[]) => confirmRouteMock(...args),
    cancelCollectionRoute: (...args: unknown[]) => cancelRouteMock(...args),
    startCollectionRoute: (...args: unknown[]) => startRouteMock(...args),
    finishCollectionRoute: (...args: unknown[]) => finishRouteMock(...args),
    unloadCollectionRouteStop: (...args: unknown[]) => unloadStopMock(...args),
    collectCollectionRouteStop: (...args: unknown[]) => collectStopMock(...args),
    fetchManifestLoad: (...args: unknown[]) => fetchManifestLoadMock(...args),
    correctCollectionRouteStopQuantities: (...args: unknown[]) => correctQuantitiesMock(...args),
    issueCollectionRouteStopManifest: (...args: unknown[]) => issueManifestMock(...args),
    fetchCollectionRouteResources: (...args: unknown[]) => fetchResourcesMock(...args),
    fetchCollectionRouteUnloadBranches: (...args: unknown[]) => fetchUnloadBranchesMock(...args),
  }
})

vi.mock('next/navigation', () => ({ useRouter: () => ({ push: routerPushMock, replace: vi.fn() }) }))

// Spec 013: jsdom no tiene canvas (research R10).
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

// Panel de pendientes probado aparte: aquí solo su callback `onAdd`.
vi.mock('./PendingCollectionsPanel', () => ({
  PendingCollectionsPanel: (props: { onAdd?: (requests: unknown[], ids: number[]) => void; organizationId?: number | null }) => {
    pendingPanelPropsMock(props)
    const { onAdd } = props
    return (
    <button
      type="button"
      onClick={() =>
        onAdd?.(
          [
            {
              id: 830,
              request_code: 'SOL-2026-0830',
              flow_type: 'DIRECT',
              is_exclusive_service: false,
              requested_collection_date: null,
              scheduling_status: 'UNSCHEDULED',
              generator: { id: 80, legal_name: 'Laboratorio Sur' },
              branch: { id: 150, name: 'Sede Sur', address: null, municipality: null, locality: null },
              gestor_organization_id: null,
              items: [{ id: 3050, waste: { id: 11, name: 'Químicos', code: null }, estimated_quantity: 900, measurement_unit: { code: 'KG' }, estimated_weight_kg: 900, estimated_volume_m3: 1 }],
            },
          ],
          [3050]
        )
      }
    >
      Agregar pendiente de prueba
    </button>
    )
  },
}))

let currentUser = {
  id: 1,
  is_platform_staff: false,
  tenant_organization_id: 31,
  permissions: ['transport_schedules.read', 'transport_schedules.create', 'transport_schedules.update', 'transport_schedules.cancel'],
}

vi.mock('app/provider/auth', () => ({
  useAuth: () => ({ user: currentUser, isLoading: false, refresh: vi.fn(), logout: vi.fn() }),
  useRequireAuth: () => ({ isAuthorized: true, user: currentUser, isLoading: false }),
}))

const people = [
  { id: 8, person: { id: 1, full_name: 'Luis Pérez' } },
  { id: 12, person: { id: 2, full_name: 'Ana Gómez' } },
]
// GET /collection-routes/resources (spec 012, contracts/api.md).
const resources = (overrides: Record<string, unknown> = {}) => ({
  data: {
    vehicles: [
      { id: 4, plate_number: 'TSX123', vehicle_type: { id: 2, name: 'Camión' }, operational_status: 'ACTIVE', max_load_capacity: '1000.00', capacity_unit: 'KG', max_volume_m3: null, capacity_kg: 1000, capacity_m3: null, branch_id: 20, is_assignable: true },
      { id: 6, plate_number: 'OUT999', vehicle_type: { id: 2, name: 'Camión' }, operational_status: 'OUT_OF_SERVICE', max_load_capacity: '500.00', capacity_unit: 'KG', max_volume_m3: null, capacity_kg: 500, capacity_m3: null, branch_id: 20, is_assignable: false },
    ],
    drivers: people,
    assistants: people,
    start_branches: [
      { id: 20, name: 'Base Fontibón', address: null, organization_id: 31 },
      { id: 55, name: 'Planta Mosquera', address: null, organization_id: 31 },
      { id: 56, name: 'Planta Funza', address: null, organization_id: 31 },
    ],
    ...overrides,
  },
})

function pickupStop(overrides: Record<string, unknown> = {}) {
  return {
    id: 901,
    stop_sequence: 1,
    stop_type: 'PICKUP',
    execution_status: 'PENDING',
    leg_km: 12.5,
    cumulative_km: 12.5,
    load_after: null,
    executed_at: null,
    transport_schedule_id: 3301,
    schedule_number: 'PRG-31-XYZ',
    service_request: { id: 812, request_code: 'SOL-2026-0812', flow_type: 'DIRECT', is_exclusive_service: false },
    generator: { id: 77, legal_name: 'Clínica Norte' },
    branch: { id: 140, name: 'Sede Calle 80', address: 'Cra 80', locality: { id: 11, name: 'Suba' } },
    pickup_window_start: null,
    pickup_window_end: null,
    unload_stop_id: 905,
    items: [
      { id: 7001, waste_service_request_item_id: 3001, waste: { id: 9, name: 'Biosanitarios', code: 'A4020' }, scheduled_quantity: 120, container_quantity: null, measurement_unit: { code: 'KG' }, estimated_weight_kg: 120, estimated_volume_m3: null, actual_quantity: null, actual_weight_kg: null, actual_volume_m3: null },
    ],
    missing_weight: false,
    missing_volume: true,
    not_collected_reason: null,
    ...overrides,
  }
}

function unloadStop(overrides: Record<string, unknown> = {}) {
  return {
    id: 905,
    stop_sequence: 2,
    stop_type: 'UNLOAD',
    execution_status: 'PENDING',
    leg_km: 17.5,
    cumulative_km: 30,
    load_after: null,
    executed_at: null,
    unload_branch: { id: 55, name: 'Planta Mosquera', organization_id: 31 },
    planned_arrival_at: null,
    unload_request: null,
    ...overrides,
  }
}

function detail(overrides: Record<string, unknown> = {}) {
  return {
    id: 51,
    route_code: 'RUTA-31-AB12CD34',
    version: 3,
    read_only: false,
    status: { code: 'BOR', name: 'Borrador' },
    route_date: '2026-11-12',
    departure_at: '2026-11-12T12:00:00Z',
    planned_end_at: null,
    vehicle: { id: 4, plate_number: 'TSX123', capacity_kg: 1000, capacity_m3: 10, is_assignable: true },
    driver: { id: 8, person: { full_name: 'Luis Pérez', document_type: 'CC', document_number: '1' } },
    assistant: null,
    start_branch: { id: 20, name: 'Base Fontibón' },
    observations: null,
    return_leg_km: null,
    total_km: 30,
    km_is_partial: true,
    pickup_count: 1,
    unload_count: 1,
    max_load_kg: 120,
    max_load_m3: 0,
    has_missing_weight: false,
    has_missing_volume: true,
    is_exclusive: false,
    cancellation_reason: null,
    confirmed_at: null,
    started_at: null,
    finished_at: null,
    cancelled_at: null,
    stops: [pickupStop(), unloadStop()],
    warnings: [{ code: 'MISSING_VOLUME', stop_id: 901, message: 'Sin dato de volumen.' }],
    ...overrides,
  }
}

function unloadBranch(overrides: Record<string, unknown> = {}) {
  return {
    id: 55,
    name: 'Planta Mosquera',
    address: null,
    municipality: null,
    organization: { id: 31, legal_name: 'Transportes Andinos' },
    is_own: true,
    ...overrides,
  }
}

function stopRows() {
  return screen.getAllByRole('listitem').filter((item) => item.hasAttribute('data-stop-key'))
}

async function renderEditor(route = detail()) {
  fetchRouteMock.mockResolvedValue({ collection_route: route })
  render(<CollectionRouteEditorScreen routeId="51" />)
  await screen.findByText('RUTA-31-AB12CD34')
}

describe('CollectionRouteEditorScreen (US1, D7)', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    currentUser = {
      id: 1,
      is_platform_staff: false,
      tenant_organization_id: 31,
      permissions: ['transport_schedules.read', 'transport_schedules.create', 'transport_schedules.update', 'transport_schedules.cancel'],
    }
    fetchResourcesMock.mockResolvedValue(resources())
    fetchUnloadBranchesMock.mockResolvedValue({
      data: [
        unloadBranch({ id: 55, name: 'Planta Mosquera' }),
        unloadBranch({ id: 56, name: 'Planta Funza' }),
      ],
    })
  })

  test('cabecera con vehículo, conductor, auxiliar, base, salida y fin; Selects con opciones reales', async () => {
    await renderEditor()

    expect(screen.getByRole('combobox', { name: 'Vehículo' })).toHaveTextContent('TSX123')
    expect(screen.getByRole('combobox', { name: 'Conductor' })).toHaveTextContent('Luis Pérez')
    expect(screen.getByRole('combobox', { name: 'Auxiliar' })).toHaveTextContent('Sin auxiliar')
    expect(screen.getByRole('combobox', { name: 'Punto de partida' })).toHaveTextContent('Base Fontibón')
    expect(screen.getByLabelText(/^Salida/)).toHaveValue('2026-11-12T07:00')
    expect(screen.getByLabelText('Fin estimado')).toHaveValue('')
    expect(screen.getByText('Borrador')).toBeInTheDocument()

    fireEvent.click(screen.getByRole('combobox', { name: 'Auxiliar' }))
    expect(await screen.findByRole('option', { name: 'Ana Gómez' })).toBeInTheDocument()
    // El conductor no se ofrece como auxiliar.
    expect(screen.queryByRole('option', { name: 'Luis Pérez' })).not.toBeInTheDocument()
  })

  test('lista de paradas con número de posición, descargue asignado, km y advertencias', async () => {
    await renderEditor()

    const rows = stopRows()
    expect(rows).toHaveLength(2)
    expect(within(rows[0]!).getByText('SOL-2026-0812')).toBeInTheDocument()
    expect(within(rows[0]!).getByText('Descarga en: Planta Mosquera')).toBeInTheDocument()
    expect(within(rows[0]!).getByLabelText('Posición de la parada 1')).toHaveValue(1)
    expect(within(rows[1]!).getByText('Planta Mosquera')).toBeInTheDocument()
    expect(within(rows[1]!).getByText('Acumulado: 30 km')).toBeInTheDocument()
    expect(screen.getByText('Total: 30 km')).toBeInTheDocument()
    expect(screen.getByRole('region', { name: 'Advertencias' })).toHaveTextContent('Sin dato de volumen.')
  })

  test('subir, bajar y número de posición reordenan y el guardado envía el nuevo orden', async () => {
    updateRouteMock.mockResolvedValue({ collection_route: detail({ version: 4 }), notified_generators: [], unload_requests_reset: [], unload_requests_cancelled: [] })
    await renderEditor()

    fireEvent.click(screen.getByRole('button', { name: 'Bajar parada 1' }))
    expect(within(stopRows()[0]!).getByText('Planta Mosquera')).toBeInTheDocument()
    expect(within(stopRows()[1]!).getByText('Sin descargue asignado')).toBeInTheDocument()

    const position = within(stopRows()[1]!).getByLabelText('Posición de la parada 2')
    fireEvent.change(position, { target: { value: '1' } })
    fireEvent.blur(position)
    expect(within(stopRows()[0]!).getByText('SOL-2026-0812')).toBeInTheDocument()

    fireEvent.click(screen.getByRole('button', { name: 'Subir parada 2' }))
    fireEvent.click(screen.getByRole('button', { name: 'Guardar' }))

    await waitFor(() => expect(updateRouteMock).toHaveBeenCalledTimes(1))
    const [id, payload] = updateRouteMock.mock.calls[0]!
    expect(id).toBe(51)
    expect(payload.expected_version).toBe(3)
    expect(payload.stops.map((stop: { stop_type: string }) => stop.stop_type)).toEqual(['UNLOAD', 'PICKUP'])
    expect(payload).toMatchObject({ vehicle_id: 4, transport_personnel_id: 8, assistant_personnel_id: null, start_branch_id: 20 })
  })

  test('arrastre con @dnd-kit: instrucciones para lector de pantalla en español', async () => {
    await renderEditor()
    expect(screen.getAllByText(/Para tomar una parada, presione espacio o Enter/).length).toBeGreaterThan(0)
    expect(screen.getByRole('button', { name: 'Arrastrar parada 1' })).toBeInTheDocument()
  })

  test('agregar recolecciones desde pendientes recalcula la carga y avisa el exceso en rojo', async () => {
    await renderEditor()
    fireEvent.click(screen.getByRole('button', { name: 'Agregar recolecciones' }))
    fireEvent.click(screen.getByRole('button', { name: 'Agregar pendiente de prueba' }))

    const rows = stopRows()
    expect(rows).toHaveLength(3)
    expect(within(rows[2]!).getByText('SOL-2026-0830')).toBeInTheDocument()
    // La nueva va al final sin descargue posterior: 120 + 900 a bordo.
    expect(within(rows[2]!).getByText('Sin descargue asignado')).toBeInTheDocument()
    expect(within(rows[2]!).getByRole('meter', { name: 'Carga en kg' })).toHaveAttribute('aria-valuenow', '900')
    expect(screen.getByText('Hay cambios sin guardar.')).toBeInTheDocument()
  })

  test('pendientes: un tenant no manda organization_id (pending-items lo prohíbe y daría 422)', async () => {
    await renderEditor(detail({ organization_id: 31 }))
    fireEvent.click(screen.getByRole('button', { name: 'Agregar recolecciones' }))
    await screen.findByRole('button', { name: 'Agregar pendiente de prueba' })
    expect(pendingPanelPropsMock).toHaveBeenLastCalledWith(expect.objectContaining({ organizationId: undefined }))
  })

  test('pendientes: el personal de EcoLink manda el organization_id del recorrido', async () => {
    currentUser = { ...currentUser, is_platform_staff: true, tenant_organization_id: null as unknown as number }
    await renderEditor(detail({ organization_id: 31 }))
    fireEvent.click(screen.getByRole('button', { name: 'Agregar recolecciones' }))
    await screen.findByRole('button', { name: 'Agregar pendiente de prueba' })
    expect(pendingPanelPropsMock).toHaveBeenLastCalledWith(expect.objectContaining({ organizationId: 31 }))
  })

  test('recursos de la cabecera: un tenant no manda organization_id', async () => {
    await renderEditor()
    await waitFor(() => expect(fetchResourcesMock).toHaveBeenCalledTimes(1))
    expect(fetchResourcesMock.mock.calls[0]![0]?.organizationId).toBeUndefined()
  })

  // Hallazgo 2026-11-09: un fallo no deja los Selects en "Cargando…".
  test('recursos de la cabecera: si fallan, muestra el error y deja de decir "Cargando…"', async () => {
    fetchResourcesMock.mockRejectedValue(new Error('No tiene permiso.'))
    await renderEditor()
    expect(await screen.findByText(/No se pudieron cargar vehículos, conductores y sedes/)).toBeInTheDocument()
    expect(screen.queryByText('Cargando…')).not.toBeInTheDocument()
  })

  // Spec 012, hallazgo 2026-11-09: mientras cargan los recursos no se marca
  // como "(no disponible)" lo que ya estaba guardado en el recorrido.
  test('recursos de la cabecera: mientras cargan, muestra el valor guardado sin "(no disponible)"', async () => {
    fetchResourcesMock.mockReturnValue(new Promise(() => {}))
    await renderEditor(detail({ assistant: { id: 12, person: { full_name: 'Ana Gómez' } } }))
    expect(screen.getByRole('combobox', { name: 'Vehículo' })).toHaveTextContent('TSX123')
    expect(screen.getByRole('combobox', { name: 'Conductor' })).toHaveTextContent('Luis Pérez')
    expect(screen.getByRole('combobox', { name: 'Auxiliar' })).toHaveTextContent('Ana Gómez')
    expect(screen.queryByText(/\(no disponible\)/)).not.toBeInTheDocument()
  })

  test('recursos de la cabecera: ya cargados, "(no disponible)" solo para el guardado que no está en la lista', async () => {
    fetchResourcesMock.mockResolvedValue(resources({ vehicles: [], drivers: people, assistants: people }))
    await renderEditor()
    await waitFor(() =>
      expect(screen.getByRole('combobox', { name: 'Vehículo' })).toHaveTextContent('TSX123 (no disponible)')
    )
    expect(screen.getByRole('combobox', { name: 'Conductor' })).not.toHaveTextContent('(no disponible)')
  })

  test('recursos de la cabecera: un vehículo con is_assignable=false aparece deshabilitado', async () => {
    await renderEditor()
    await waitFor(() => expect(fetchResourcesMock).toHaveBeenCalled())
    fireEvent.click(screen.getByRole('combobox', { name: 'Vehículo' }))
    const unavailable = await screen.findByRole('option', { name: /OUT999 \(no disponible\)/ })
    expect(unavailable).toHaveAttribute('aria-disabled', 'true')
    expect(screen.getByRole('option', { name: /TSX123/ })).not.toHaveAttribute('aria-disabled', 'true')
  })

  test('advertencias: con stop_id o stop_index muestran "Parada N"; sin ellos, solo el mensaje', async () => {
    await renderEditor(
      detail({
        warnings: [
          { code: 'MISSING_VOLUME', stop_id: 905, message: 'Sin dato de volumen.' },
          { code: 'CAPACITY_EXCEEDED_KG', stop_index: 0, message: 'La carga supera la capacidad en kg.' },
          { code: 'RESOURCE_OVERLAP', stop_id: null, stop_index: null, message: 'El conductor ya tiene otro recorrido.' },
        ],
      })
    )
    const region = screen.getByRole('region', { name: 'Advertencias' })
    const items = within(region).getAllByRole('listitem')
    expect(items[0]).toHaveTextContent('Parada 2: Sin dato de volumen.')
    expect(items[1]).toHaveTextContent('Parada 1: La carga supera la capacidad en kg.')
    expect(items[2]).toHaveTextContent(/^El conductor ya tiene otro recorrido\.$/)
  })

  test('agregar un descargue con planta elegida de las sedes reales', async () => {
    await renderEditor()
    await waitFor(() => expect(fetchUnloadBranchesMock).toHaveBeenCalled())
    fireEvent.click(screen.getByRole('combobox', { name: 'Planta de descargue' }))
    const option = await screen.findByRole('option', { name: 'Planta Funza' })
    await act(async () => {
      fireEvent.pointerDown(option)
      fireEvent.click(option)
    })
    fireEvent.click(screen.getByRole('button', { name: 'Agregar descargue' }))
    expect(within(stopRows()[2]!).getByText('Planta Funza')).toBeInTheDocument()
  })

  test('sedes de descargue: pide con los service_request_id del recorrido, sin organization_id (tenant)', async () => {
    await renderEditor()
    await waitFor(() => expect(fetchUnloadBranchesMock).toHaveBeenCalledWith({ serviceRequestIds: [812] }))
  })

  test('sedes de descargue: el personal de EcoLink pide con el organization_id del recorrido', async () => {
    currentUser = { ...currentUser, is_platform_staff: true, tenant_organization_id: null as unknown as number }
    await renderEditor(detail({ organization_id: 31 }))
    await waitFor(() =>
      expect(fetchUnloadBranchesMock).toHaveBeenCalledWith({ serviceRequestIds: [812], organizationId: 31 })
    )
  })

  test('sedes de descargue: EcoLink sin organization_id en el detalle no llama al endpoint', async () => {
    currentUser = { ...currentUser, is_platform_staff: true, tenant_organization_id: null as unknown as number }
    await renderEditor()
    expect(fetchUnloadBranchesMock).not.toHaveBeenCalled()
  })

  test('sedes de descargue: agrupa en "Propias" y "Del Gestor: {legal_name}"', async () => {
    fetchUnloadBranchesMock.mockResolvedValue({
      data: [
        unloadBranch({ id: 55, name: 'Planta Mosquera' }),
        unloadBranch({ id: 70, name: 'Planta Gestor', is_own: false, organization: { id: 40, legal_name: 'Gestor SAS' } }),
      ],
    })
    await renderEditor()
    await waitFor(() => expect(fetchUnloadBranchesMock).toHaveBeenCalled())
    fireEvent.click(screen.getByRole('combobox', { name: 'Planta de descargue' }))
    const own = await screen.findByRole('group', { name: 'Propias' })
    expect(within(own).getByRole('option', { name: 'Planta Mosquera' })).toBeInTheDocument()
    const gestor = screen.getByRole('group', { name: 'Del Gestor: Gestor SAS' })
    expect(within(gestor).getByRole('option', { name: 'Planta Gestor' })).toBeInTheDocument()
  })

  test('sedes de descargue: vuelve a pedir el listado al agregar recolecciones', async () => {
    await renderEditor()
    await waitFor(() => expect(fetchUnloadBranchesMock).toHaveBeenCalledTimes(1))
    fireEvent.click(screen.getByRole('button', { name: 'Agregar recolecciones' }))
    fireEvent.click(screen.getByRole('button', { name: 'Agregar pendiente de prueba' }))
    await waitFor(() => expect(fetchUnloadBranchesMock).toHaveBeenLastCalledWith({ serviceRequestIds: [812, 830] }))
    // Reordenar no cambia las recolecciones: no repite la petición.
    fireEvent.click(screen.getByRole('button', { name: 'Bajar parada 1' }))
    expect(fetchUnloadBranchesMock).toHaveBeenCalledTimes(2)
  })

  test('sedes de descargue: la planta guardada que no llega en la lista sigue como opción', async () => {
    fetchUnloadBranchesMock.mockResolvedValue({ data: [unloadBranch({ id: 56, name: 'Planta Funza' })] })
    await renderEditor()
    await waitFor(() => expect(fetchUnloadBranchesMock).toHaveBeenCalled())
    fireEvent.click(screen.getByRole('combobox', { name: 'Planta de descargue' }))
    const saved = await screen.findByRole('group', { name: 'Ya en el recorrido' })
    expect(within(saved).getByRole('option', { name: 'Planta Mosquera' })).toBeInTheDocument()
  })

  test('409 de versión: aviso de recarga y botón para recargar (FR-026)', async () => {
    updateRouteMock.mockRejectedValue(new ConflictError('El recorrido cambió.'))
    await renderEditor()
    fireEvent.click(screen.getByRole('button', { name: 'Bajar parada 1' }))
    fireEvent.click(screen.getByRole('button', { name: 'Guardar' }))

    expect(await screen.findByText(/Otra persona modificó este recorrido/)).toBeInTheDocument()
    fetchRouteMock.mockResolvedValue({ collection_route: detail({ version: 4 }) })
    fireEvent.click(screen.getByRole('button', { name: 'Recargar' }))
    await waitFor(() => expect(fetchRouteMock).toHaveBeenCalledTimes(2))
  })

  test('errores 422 por parada y por campo', async () => {
    updateRouteMock.mockRejectedValue(
      new ApiValidationError('Datos inválidos.', {
        'stops.0.items.0.waste_service_request_item_id': ['El residuo ya está programado en otro recorrido.'],
        transport_personnel_id: ['El conductor no está disponible.'],
      })
    )
    await renderEditor()
    fireEvent.click(screen.getByRole('button', { name: 'Guardar' }))

    expect(await within(stopRows()[0]!).findByText('El residuo ya está programado en otro recorrido.')).toBeInTheDocument()
    expect(screen.getByText('El conductor no está disponible.')).toBeInTheDocument()
  })

  test('km por tramo y regreso: total deja de ser parcial al completar (US8)', async () => {
    await renderEditor(detail({ stops: [pickupStop({ leg_km: 12.5 }), unloadStop({ leg_km: null })] }))
    expect(screen.getByText('Total: 12,5 km (parcial)')).toBeInTheDocument()
    fireEvent.change(screen.getByLabelText('Km del tramo, parada 2'), { target: { value: '17.5' } })
    fireEvent.change(screen.getByLabelText('Km de regreso'), { target: { value: '8' } })
    expect(screen.getByText('Total: 38 km')).toBeInTheDocument()
  })
})

describe('CollectionRouteEditorScreen: acciones (US5)', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    fetchResourcesMock.mockResolvedValue(resources({ vehicles: [], drivers: [], assistants: [], start_branches: [] }))
    fetchUnloadBranchesMock.mockResolvedValue({ data: [] })
  })

  test('confirmar con recolecciones sin descargue muestra la lista y no llama al servidor', async () => {
    await renderEditor(detail({ stops: [pickupStop({ unload_stop_id: null })] }))
    fireEvent.click(screen.getByRole('button', { name: 'Confirmar recorrido' }))
    expect(await screen.findByText('Estas recolecciones no tienen descargue: SOL-2026-0812')).toBeInTheDocument()
    expect(confirmRouteMock).not.toHaveBeenCalled()
  })

  test('el aviso de recolecciones sin descargue se recalcula con lo guardado', async () => {
    updateRouteMock.mockResolvedValue({ collection_route: detail({ version: 4 }), notified_generators: [], unload_requests_reset: [], unload_requests_cancelled: [] })
    await renderEditor(detail({ stops: [pickupStop({ unload_stop_id: null })] }))
    fireEvent.click(screen.getByRole('button', { name: 'Confirmar recorrido' }))
    expect(await screen.findByText('Estas recolecciones no tienen descargue: SOL-2026-0812')).toBeInTheDocument()

    fireEvent.click(screen.getByRole('button', { name: 'Guardar' }))
    await waitFor(() => expect(updateRouteMock).toHaveBeenCalled())
    expect(await screen.findByText('Cambios guardados.')).toBeInTheDocument()
    expect(screen.queryByText(/Estas recolecciones no tienen descargue/)).not.toBeInTheDocument()
  })

  test('confirmar crea las Solicitudes de Descargue por planta', async () => {
    confirmRouteMock.mockResolvedValue({
      collection_route: detail({ version: 4, status: { code: 'CONF', name: 'Confirmada' } }),
      unload_requests: [{ id: 300, request_number: 'SD-0300', receiving_branch_id: 55 }],
      warnings: [],
    })
    await renderEditor()
    fireEvent.click(screen.getByRole('button', { name: 'Confirmar recorrido' }))
    fireEvent.click(await screen.findByRole('button', { name: 'Sí, confirmar' }))

    await waitFor(() => expect(confirmRouteMock).toHaveBeenCalledWith(51, { expectedVersion: 3 }))
    expect(await screen.findByText(/Solicitudes de Descargue creadas: SD-0300/)).toBeInTheDocument()
    expect(screen.getByText('Confirmado')).toBeInTheDocument()
  })

  test('confirmar exige guardar antes los cambios', async () => {
    await renderEditor()
    fireEvent.click(screen.getByRole('button', { name: 'Bajar parada 1' }))
    expect(screen.getByRole('button', { name: 'Confirmar recorrido' })).toBeDisabled()
  })

  test('cancelar exige motivo', async () => {
    cancelRouteMock.mockResolvedValue({ collection_route: detail({ status: { code: 'CANC', name: 'Cancelada' }, cancellation_reason: 'Vehículo varado.' }) })
    await renderEditor()
    fireEvent.click(screen.getByRole('button', { name: 'Cancelar recorrido' }))
    const dialog = await screen.findByRole('dialog')
    fireEvent.click(within(dialog).getByRole('button', { name: 'Cancelar el recorrido' }))
    expect(await within(dialog).findByText('Indique el motivo (mínimo 3 caracteres).')).toBeInTheDocument()
    expect(cancelRouteMock).not.toHaveBeenCalled()

    fireEvent.change(within(dialog).getByLabelText(/Motivo/), { target: { value: 'Vehículo varado.' } })
    fireEvent.click(within(dialog).getByRole('button', { name: 'Cancelar el recorrido' }))
    await waitFor(() => expect(cancelRouteMock).toHaveBeenCalledWith(51, { expectedVersion: 3, reason: 'Vehículo varado.' }))
    expect(await screen.findByText('Motivo de cancelación: Vehículo varado.')).toBeInTheDocument()
  })

  test('reprogramar un Confirmado avisa a los Generadores y lista las Solicitudes de Descargue que vuelven a revisión', async () => {
    updateRouteMock.mockResolvedValue({
      collection_route: detail({ version: 5, status: { code: 'CONF', name: 'Confirmada' } }),
      notified_generators: [77],
      unload_requests_reset: [{ id: 300, request_number: 'SD-0300' }],
      unload_requests_cancelled: [],
    })
    await renderEditor(detail({ status: { code: 'CONF', name: 'Confirmada' } }))
    fireEvent.change(screen.getByLabelText('Km de regreso'), { target: { value: '8' } })
    fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }))
    const dialog = await screen.findByRole('dialog')
    expect(dialog).toHaveTextContent('Se avisará a los Generadores afectados')
    fireEvent.click(within(dialog).getByRole('button', { name: 'Sí, reprogramar' }))

    await waitFor(() => expect(updateRouteMock).toHaveBeenCalled())
    expect(await screen.findByText(/Se avisó a 1 Generador/)).toBeInTheDocument()
    expect(screen.getByText(/vuelven a revisión de la planta: SD-0300/)).toBeInTheDocument()
  })

  test('servicio exclusivo: indicador y sin agregar más recolecciones ni descargues (US7)', async () => {
    await renderEditor(
      detail({
        is_exclusive: true,
        stops: [pickupStop({ service_request: { id: 812, request_code: 'SOL-2026-0812', flow_type: 'DIRECT', is_exclusive_service: true } }), unloadStop()],
      })
    )
    expect(screen.getByText(/Servicio exclusivo: una sola recolección seguida de su descargue/)).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Agregar recolecciones' })).toBeDisabled()
    expect(screen.getByRole('button', { name: 'Agregar descargue' })).toBeDisabled()
  })

  test('en ruta no se edita la cabecera y cada parada ofrece sus acciones de ejecución (US6)', async () => {
    unloadStopMock.mockResolvedValue({ collection_route: detail({ version: 7, status: { code: 'EJEC', name: 'En ejecución' } }) })
    await renderEditor(
      detail({
        version: 6,
        status: { code: 'EJEC', name: 'En ejecución' },
        stops: [pickupStop({ execution_status: 'COLLECTED' }), unloadStop()],
      })
    )
    expect(screen.getByText('En ruta')).toBeInTheDocument()
    expect(screen.getByLabelText(/^Salida/)).toBeDisabled()
    expect(screen.queryByRole('button', { name: 'Guardar' })).not.toBeInTheDocument()
    expect(within(stopRows()[0]!).getByText('Recogido')).toBeInTheDocument()

    fireEvent.click(within(stopRows()[1]!).getByRole('button', { name: 'Marcar descargado' }))
    await waitFor(() => expect(unloadStopMock).toHaveBeenCalledWith(51, 905, { expectedVersion: 6 }))
    expect(screen.getByRole('button', { name: 'Finalizar recorrido' })).toBeInTheDocument()
  })

  test('Confirmado: poner En ruta', async () => {
    startRouteMock.mockResolvedValue({ collection_route: detail({ version: 5, status: { code: 'EJEC', name: 'En ejecución' } }) })
    await renderEditor(detail({ status: { code: 'CONF', name: 'Confirmada' } }))
    fireEvent.click(screen.getByRole('button', { name: 'Poner en ruta' }))
    await waitFor(() => expect(startRouteMock).toHaveBeenCalledWith(51, { expectedVersion: 3 }))
    expect(await screen.findByText('En ruta')).toBeInTheDocument()
  })
})

// Spec 013 (T075, T077, T084): manifiesto de cargue en la ejecución del recorrido.
describe('CollectionRouteEditorScreen: manifiesto de cargue (spec 013)', () => {
  const generated = { id: 77, manifest_number: 'MAN-2026-000123', status: { code: 'GENERATED', name: 'Generado' }, signatures_done: 0 }
  const executing = (stops: unknown[], overrides: Record<string, unknown> = {}) =>
    detail({ version: 6, status: { code: 'EJEC', name: 'En ejecución' }, stops, ...overrides })
  const manifest = {
    id: 77,
    manifest_number: 'MAN-2026-000123',
    version: 1,
    status: { code: 'GENERATED', name: 'Generado' },
    flow: { plant_masked: false },
    transport_schedule: { id: 3301, schedule_number: 'PRG-31-XYZ' },
    transport_route_stop_id: 901,
    generator: { id: 77, legal_name: 'Clínica Norte', tax_id: null },
    branch: { id: 140, name: 'Sede Calle 80', address: null, municipality: null },
    carrier: { id: 31, legal_name: 'Transportes Andinos', tax_id: null },
    vehicle: { plate_number: 'TSX123' },
    driver: { full_name: 'Luis Pérez', document_type: 'CC', document_number: '1' },
    destination_plant: null,
    collected_at: '2026-11-12T15:20:00Z',
    items: [],
    signatures: [],
    next_signer: 'GENERATOR_REPRESENTATIVE',
    preview: null,
    content_hash: null,
    document: { document_hash: null, file_sha256: null, file_size_bytes: null, template_version: 'v1', pdf_available: false },
    retention: { until: null, expired: false },
    void: null,
    replaced_by: null,
    replaces: null,
    deliveries: [],
    signer_defaults: null,
    permissions: { can_sign: true, signable_roles: ['GENERATOR_REPRESENTATIVE', 'DRIVER'], can_resend: false, can_download: false },
  }

  beforeEach(() => {
    vi.clearAllMocks()
    currentUser = {
      id: 1,
      is_platform_staff: false,
      tenant_organization_id: 31,
      permissions: ['transport_schedules.read', 'transport_schedules.update', 'manifest_loads.read', 'manifest_loads.sign'],
    }
    fetchResourcesMock.mockResolvedValue(resources())
    fetchUnloadBranchesMock.mockResolvedValue({ data: [unloadBranch()] })
    fetchManifestLoadMock.mockResolvedValue({ manifest_load: manifest })
  })

  test('después de "Recogido" se abre el panel de firma, a pantalla completa en el celular (390 px)', async () => {
    collectStopMock.mockResolvedValue({
      collection_route: executing([pickupStop({ execution_status: 'COLLECTED', manifest_load: generated }), unloadStop()], { version: 7 }),
    })
    await renderEditor(executing([pickupStop(), unloadStop()]))

    fireEvent.click(within(stopRows()[0]!).getByRole('button', { name: 'Marcar recogido' }))
    const executionDialog = await screen.findByRole('dialog')
    fireEvent.click(within(executionDialog).getByRole('button', { name: 'Marcar recogido' }))
    await waitFor(() => expect(collectStopMock).toHaveBeenCalled())

    const dialog = await screen.findByTestId('manifest-signing-dialog')
    expect(dialog.className).toContain('h-dvh')
    expect(dialog.className).toContain('max-w-full')
    expect(dialog.className).toContain('rounded-none')
    // Prueba en navegador: a 390 px medía 404. La rejilla del diálogo no crece
    // con el contenido (minmax(0, 1fr)) ni se sale del viewport.
    expect(dialog.className).toContain('grid-cols-1')
    expect(dialog.className).toContain('min-w-0')
    expect(dialog.className).toContain('overflow-x-hidden')
    await waitFor(() => expect(fetchManifestLoadMock).toHaveBeenCalledWith(77))
    expect(await within(dialog).findByRole('checkbox', { name: 'No está registrado como contacto' })).toBeInTheDocument()
  })

  test('la parada recogida muestra el estado del manifiesto y "Firmar manifiesto" para retomar', async () => {
    await renderEditor(executing([pickupStop({ execution_status: 'COLLECTED', manifest_load: generated }), unloadStop()]))
    const row = stopRows()[0]!
    expect(within(row).getByRole('link', { name: 'Manifiesto MAN-2026-000123' })).toHaveAttribute('href', '/admin/manifest-loads/77')
    expect(within(row).getByText('Generado')).toBeInTheDocument()
    fireEvent.click(within(row).getByRole('button', { name: 'Firmar manifiesto' }))
    expect(await screen.findByTestId('manifest-signing-dialog')).toBeInTheDocument()
  })

  // Cuarta ronda (M1): el personal de EcoLink no firma.
  test('el personal de EcoLink no ve "Firmar manifiesto"', async () => {
    currentUser = { ...currentUser, is_platform_staff: true }
    await renderEditor(executing([pickupStop({ execution_status: 'COLLECTED', manifest_load: generated }), unloadStop()]))
    expect(within(stopRows()[0]!).getByRole('link', { name: 'Manifiesto MAN-2026-000123' })).toBeInTheDocument()
    expect(within(stopRows()[0]!).queryByRole('button', { name: 'Firmar manifiesto' })).not.toBeInTheDocument()
  })

  test('un manifiesto ya firmado no ofrece "Firmar manifiesto"', async () => {
    await renderEditor(
      executing([
        pickupStop({ execution_status: 'COLLECTED', manifest_load: { ...generated, status: { code: 'SIGNED', name: 'Firmado' }, signatures_done: 2 } }),
        unloadStop(),
      ])
    )
    expect(within(stopRows()[0]!).getByText('Firmado')).toBeInTheDocument()
    expect(within(stopRows()[0]!).queryByRole('button', { name: 'Firmar manifiesto' })).not.toBeInTheDocument()
  })

  test('"Descargado" sin manifiesto firmado (RN-193): motivo, lista con enlaces y "sin manifiesto"', async () => {
    unloadStopMock.mockRejectedValue(
      new ApiValidationError(
        'Falta el manifiesto firmado de 2 recolecciones de este descargue.',
        { manifests: ['Falta el manifiesto firmado de: parada 1 y parada 3.'] },
        {
          message: 'Falta el manifiesto firmado de 2 recolecciones de este descargue.',
          missing_manifests: [
            { stop_id: 901, stop_sequence: 1, generator: 'Clínica Norte', branch: 'Sede Calle 80', manifest_load_id: 77, manifest_number: 'MAN-2026-000123', status: { code: 'PARTIALLY_SIGNED', name: 'Parcialmente firmado' } },
            { stop_id: 903, stop_sequence: 3, generator: 'Hotel Sur', branch: 'Principal', manifest_load_id: null, manifest_number: null, status: null },
          ],
        }
      )
    )
    await renderEditor(executing([pickupStop({ execution_status: 'COLLECTED', manifest_load: generated }), unloadStop()]))
    fireEvent.click(within(stopRows()[1]!).getByRole('button', { name: 'Marcar descargado' }))

    const list = await screen.findByRole('alert', { name: 'Manifiestos sin firmar' })
    expect(within(list).getByText('Falta el manifiesto firmado de 2 recolecciones de este descargue.')).toBeInTheDocument()
    expect(within(list).getByText(/Parada 1 · Clínica Norte · Sede Calle 80/)).toBeInTheDocument()
    expect(within(list).getByRole('link', { name: 'MAN-2026-000123 (Parcialmente firmado)' })).toHaveAttribute('href', '/admin/manifest-loads/77')
    expect(within(list).getByText(/Parada 3 · Hotel Sur · Principal · sin manifiesto/)).toBeInTheDocument()
    expect(within(list).getByText(/Firme cada manifiesto/)).toBeInTheDocument()
    fireEvent.click(within(list).getByRole('button', { name: 'Firmar MAN-2026-000123' }))
    expect(await screen.findByTestId('manifest-signing-dialog')).toBeInTheDocument()
  })

  test('"Corregir cantidades" solo en paradas Recogidas cuyo descargue está pendiente (P4)', async () => {
    await renderEditor(executing([pickupStop({ execution_status: 'COLLECTED', manifest_load: generated }), unloadStop()]))
    expect(within(stopRows()[0]!).getByRole('button', { name: 'Corregir cantidades' })).toBeInTheDocument()
  })

  test('sin "Corregir cantidades" si el descargue asignado ya se hizo', async () => {
    await renderEditor(
      executing([pickupStop({ execution_status: 'COLLECTED', manifest_load: generated }), unloadStop({ execution_status: 'UNLOADED' })])
    )
    expect(within(stopRows()[0]!).queryByRole('button', { name: 'Corregir cantidades' })).not.toBeInTheDocument()
  })

  test('al corregir, abre la firma del manifiesto nuevo', async () => {
    correctQuantitiesMock.mockResolvedValue({
      collection_route: executing(
        [pickupStop({ execution_status: 'COLLECTED', manifest_load: { ...generated, id: 78, manifest_number: 'MAN-2026-000124' } }), unloadStop()],
        { version: 7 }
      ),
      voided_manifest_load: { id: 77, manifest_number: 'MAN-2026-000123' },
      manifest_load: { id: 78, manifest_number: 'MAN-2026-000124', status: { code: 'GENERATED', name: 'Generado' } },
    })
    await renderEditor(executing([pickupStop({ execution_status: 'COLLECTED', manifest_load: generated }), unloadStop()]))
    fireEvent.click(within(stopRows()[0]!).getByRole('button', { name: 'Corregir cantidades' }))
    const correction = await screen.findByRole('dialog')
    fireEvent.change(within(correction).getByLabelText(/Motivo de la corrección/), { target: { value: 'Pesaje en báscula' } })
    fireEvent.click(within(correction).getByRole('button', { name: 'Corregir cantidades' }))
    await waitFor(() => expect(correctQuantitiesMock).toHaveBeenCalled())
    expect(await screen.findByTestId('manifest-signing-dialog')).toBeInTheDocument()
    await waitFor(() => expect(fetchManifestLoadMock).toHaveBeenCalledWith(78))
    expect(screen.getByText(/Se anuló el manifiesto MAN-2026-000123/)).toBeInTheDocument()
  })
})

// Quinta ronda (contracts): recolecciones Recogidas antes de la spec 013, sin manifiesto.
describe('CollectionRouteEditorScreen: "Generar manifiesto" (quinta ronda)', () => {
  const executing = (stops: unknown[], overrides: Record<string, unknown> = {}) =>
    detail({ version: 6, status: { code: 'EJEC', name: 'En ejecución' }, stops, ...overrides })
  const withoutManifest = () => pickupStop({ execution_status: 'COLLECTED', manifest_load: null, can_generate_manifest: true })
  const issued = { id: 79, manifest_number: 'MAN-2026-000125', status: { code: 'GENERATED', name: 'Generado' } }

  beforeEach(() => {
    vi.clearAllMocks()
    currentUser = {
      id: 1,
      is_platform_staff: false,
      tenant_organization_id: 31,
      permissions: ['transport_schedules.read', 'transport_schedules.update', 'manifest_loads.read', 'manifest_loads.sign'],
    }
    fetchResourcesMock.mockResolvedValue(resources())
    fetchUnloadBranchesMock.mockResolvedValue({ data: [unloadBranch()] })
    fetchManifestLoadMock.mockReturnValue(new Promise(() => {}))
  })

  test('solo con can_generate_manifest aparece en la parada; 201 actualiza el recorrido y ofrece firmar', async () => {
    issueManifestMock.mockResolvedValue({
      collection_route: executing([pickupStop({ execution_status: 'COLLECTED', manifest_load: { ...issued, signatures_done: 0 } }), unloadStop()], { version: 7 }),
      manifest_load: issued,
    })
    await renderEditor(executing([withoutManifest(), unloadStop()]))
    fireEvent.click(within(stopRows()[0]!).getByRole('button', { name: 'Generar manifiesto' }))
    await waitFor(() => expect(issueManifestMock).toHaveBeenCalledWith(51, 901, { expectedVersion: 6 }))

    const offer = await screen.findByRole('status', { name: 'Manifiesto generado' })
    expect(within(offer).getByText(/Se generó el manifiesto MAN-2026-000125/)).toBeInTheDocument()
    expect(within(stopRows()[0]!).getByRole('link', { name: 'Manifiesto MAN-2026-000125' })).toBeInTheDocument()
    fireEvent.click(within(offer).getByRole('button', { name: 'Ir a firmar' }))
    expect(await screen.findByTestId('manifest-signing-dialog')).toBeInTheDocument()
    expect(fetchManifestLoadMock).toHaveBeenCalledWith(79)
  })

  test('sin can_generate_manifest no aparece', async () => {
    await renderEditor(executing([pickupStop({ execution_status: 'COLLECTED', manifest_load: null, can_generate_manifest: false }), unloadStop()]))
    expect(screen.queryByRole('button', { name: 'Generar manifiesto' })).not.toBeInTheDocument()
  })

  test('409 con manifest_load: ya existía y lleva a ese manifiesto', async () => {
    issueManifestMock.mockRejectedValue(new ConflictError('La recolección ya tiene manifiesto.', { manifest_load: issued }))
    await renderEditor(executing([withoutManifest(), unloadStop()]))
    fireEvent.click(within(stopRows()[0]!).getByRole('button', { name: 'Generar manifiesto' }))
    await waitFor(() => expect(routerPushMock).toHaveBeenCalledWith('/admin/manifest-loads/79'))
    expect(screen.queryByText(/Otra persona modificó este recorrido/)).not.toBeInTheDocument()
  })

  test('409 sin manifest_load: versión vieja, pide recargar', async () => {
    issueManifestMock.mockRejectedValue(new ConflictError('El recorrido cambió.', { collection_route: { id: 51 } }))
    await renderEditor(executing([withoutManifest(), unloadStop()]))
    fireEvent.click(within(stopRows()[0]!).getByRole('button', { name: 'Generar manifiesto' }))
    expect(await screen.findByText(/Otra persona modificó este recorrido/)).toBeInTheDocument()
    expect(routerPushMock).not.toHaveBeenCalled()
  })

  test('422 en stop: muestra el mensaje', async () => {
    issueManifestMock.mockRejectedValue(new ApiValidationError('Datos inválidos.', { stop: ['La parada no está Recogida.'] }))
    await renderEditor(executing([withoutManifest(), unloadStop()]))
    fireEvent.click(within(stopRows()[0]!).getByRole('button', { name: 'Generar manifiesto' }))
    expect(await screen.findByText('La parada no está Recogida.')).toBeInTheDocument()
  })

  test('en el bloqueo RN-193, la recolección sin manifiesto ofrece "Generar manifiesto"', async () => {
    unloadStopMock.mockRejectedValue(
      new ApiValidationError(
        'Falta el manifiesto firmado de 1 recolección de este descargue.',
        { manifests: ['Falta el manifiesto firmado de: parada 1.'] },
        {
          missing_manifests: [
            { stop_id: 901, stop_sequence: 1, generator: 'Clínica Norte', branch: 'Sede Calle 80', manifest_load_id: null, manifest_number: null, status: null },
          ],
        }
      )
    )
    issueManifestMock.mockResolvedValue({
      collection_route: executing([pickupStop({ execution_status: 'COLLECTED', manifest_load: { ...issued, signatures_done: 0 } }), unloadStop()], { version: 7 }),
      manifest_load: issued,
    })
    await renderEditor(executing([withoutManifest(), unloadStop()]))
    fireEvent.click(within(stopRows()[1]!).getByRole('button', { name: 'Marcar descargado' }))
    const list = await screen.findByRole('alert', { name: 'Manifiestos sin firmar' })
    fireEvent.click(within(list).getByRole('button', { name: 'Generar manifiesto de la parada 1' }))
    await waitFor(() => expect(issueManifestMock).toHaveBeenCalledWith(51, 901, { expectedVersion: 6 }))
    expect(await screen.findByRole('status', { name: 'Manifiesto generado' })).toBeInTheDocument()
  })
})
