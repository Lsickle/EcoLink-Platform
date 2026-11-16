import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { ApiValidationError, GeoServiceError } from 'app/features/admin/api'
import { geoMapState, lastGeoMapProps, resetGeoMapMock } from '../../../test/mocks/GeoMapMock'
import { CollectionRouteEditorScreen } from './CollectionRouteEditorScreen'

// Spec 012b en el editor: km calculado/manual y polling (US2, T077), mapa
// sincronizado con la lista (US3, T081), degradación (T088), "Sugerir orden"
// (US4, T098) y sedes sin confirmar (US6, T116).

const fetchRouteMock = vi.fn()
const updateRouteMock = vi.fn()
const fetchResourcesMock = vi.fn()
const fetchUnloadBranchesMock = vi.fn()
const fetchKmMock = vi.fn()
const calculateKmMock = vi.fn()
const suggestOrderMock = vi.fn()
const geolocationPanelMock = vi.fn()

vi.mock('app/features/admin/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/api')>()
  return {
    ...actual,
    fetchCollectionRoute: (...args: unknown[]) => fetchRouteMock(...args),
    updateCollectionRoute: (...args: unknown[]) => updateRouteMock(...args),
    fetchCollectionRouteResources: (...args: unknown[]) => fetchResourcesMock(...args),
    fetchCollectionRouteUnloadBranches: (...args: unknown[]) => fetchUnloadBranchesMock(...args),
    fetchCollectionRouteKm: (...args: unknown[]) => fetchKmMock(...args),
    calculateCollectionRouteKm: (...args: unknown[]) => calculateKmMock(...args),
    suggestCollectionRouteOrder: (...args: unknown[]) => suggestOrderMock(...args),
  }
})

vi.mock('next/navigation', () => ({ useRouter: () => ({ push: vi.fn(), replace: vi.fn() }) }))
vi.mock('./PendingCollectionsPanel', () => ({ PendingCollectionsPanel: () => null }))
vi.mock('@/features/admin/maps/GeoMap', async () => {
  const { GeoMapMock } = await import('../../../test/mocks/GeoMapMock')
  return { GeoMap: GeoMapMock }
})
vi.mock('@/features/admin/branch-geolocation/BranchGeolocationPanel', () => ({
  BranchGeolocationPanel: (props: { branchId: number; onConfirmed?: () => void }) => {
    geolocationPanelMock(props)
    return (
      <button type="button" onClick={() => props.onConfirmed?.()}>
        {`panel de ubicación ${props.branchId}`}
      </button>
    )
  },
}))

const currentUser = {
  id: 1,
  is_platform_staff: false,
  tenant_organization_id: 31,
  permissions: ['transport_schedules.read', 'transport_schedules.update', 'transport_schedules.cancel'],
}

vi.mock('app/provider/auth', () => ({
  useAuth: () => ({ user: currentUser, isLoading: false, refresh: vi.fn(), logout: vi.fn() }),
  useRequireAuth: () => ({ isAuthorized: true, user: currentUser, isLoading: false }),
}))

const confirmedAt = (latitude: number, longitude: number) => ({ status: 'CONFIRMED', latitude, longitude })

function pickupStop(overrides: Record<string, unknown> = {}) {
  return {
    id: 901,
    stop_sequence: 1,
    stop_type: 'PICKUP',
    execution_status: 'PENDING',
    leg_km: 12.5,
    leg_km_source: 'CALCULATED',
    leg_duration_seconds: 1500,
    leg_geometry: '_p~iF~ps|U_ulLnnqC',
    cumulative_km: 12.5,
    load_after: null,
    executed_at: null,
    transport_schedule_id: 3301,
    schedule_number: 'PRG-31-XYZ',
    service_request: { id: 812, request_code: 'SOL-2026-0812', flow_type: 'DIRECT', is_exclusive_service: false },
    generator: { id: 77, legal_name: 'Clínica Norte' },
    branch: { id: 140, name: 'Sede Calle 80', address: 'Cra 80', locality: { id: 11, name: 'Suba' }, location: confirmedAt(4.6915, -74.0819) },
    pickup_window_start: null,
    pickup_window_end: null,
    unload_stop_id: 905,
    items: [],
    missing_weight: false,
    missing_volume: false,
    not_collected_reason: null,
    ...overrides,
  }
}

function secondPickup(overrides: Record<string, unknown> = {}) {
  return pickupStop({
    id: 902,
    stop_sequence: 2,
    leg_km: 6,
    leg_km_source: 'MANUAL',
    leg_geometry: null,
    transport_schedule_id: 3302,
    service_request: { id: 830, request_code: 'SOL-2026-0830', flow_type: 'DIRECT', is_exclusive_service: false },
    branch: { id: 155, name: 'Sede Chía', address: null, locality: null, location: { status: 'PENDING', latitude: null, longitude: null } },
    ...overrides,
  })
}

function unloadStop(overrides: Record<string, unknown> = {}) {
  return {
    id: 905,
    stop_sequence: 3,
    stop_type: 'UNLOAD',
    execution_status: 'PENDING',
    leg_km: 17.5,
    leg_km_source: 'CALCULATED',
    leg_duration_seconds: 1800,
    leg_geometry: null,
    cumulative_km: 36,
    load_after: null,
    executed_at: null,
    unload_branch: { id: 55, name: 'Planta Mosquera', organization_id: 31, location: confirmedAt(4.7083, -74.2303) },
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
    view: 'full',
    status: { code: 'BOR', name: 'Borrador' },
    route_date: '2026-11-12',
    departure_at: '2026-11-12T12:00:00Z',
    planned_end_at: null,
    vehicle: { id: 4, plate_number: 'TSX123', capacity_kg: 1000, capacity_m3: 10, is_assignable: true },
    driver: { id: 8, person: { full_name: 'Luis Pérez', document_type: 'CC', document_number: '1' } },
    assistant: null,
    start_branch: { id: 20, name: 'Base Fontibón', location: confirmedAt(4.6782, -74.1469) },
    observations: null,
    return_leg_km: 8.4,
    return_leg_km_source: 'CALCULATED',
    return_leg_duration_seconds: 960,
    return_leg_geometry: null,
    total_km: 44.4,
    km_is_partial: false,
    total_duration_seconds: 5400,
    km_calculation: {
      status: 'DONE',
      requested_at: null,
      finished_at: '2026-11-12T11:00:00Z',
      message: null,
      attribution: 'Rutas: © openrouteservice.org by HeiGIT | datos © colaboradores de OpenStreetMap',
    },
    capabilities: { routing: true, routing_reason: null, optimization: true, suggest_order: true, suggest_order_reason: null },
    missing_locations: [{ branch_id: 155, name: 'Sede Chía', role: 'PICKUP', stop_id: 902, location_status: 'PENDING', can_confirm: true }],
    pickup_count: 2,
    unload_count: 1,
    max_load_kg: 0,
    max_load_m3: 0,
    has_missing_weight: false,
    has_missing_volume: false,
    is_exclusive: false,
    cancellation_reason: null,
    confirmed_at: null,
    started_at: null,
    finished_at: null,
    cancelled_at: null,
    stops: [pickupStop(), secondPickup(), unloadStop()],
    warnings: [],
    ...overrides,
  }
}

function kmStatus(overrides: Record<string, unknown> = {}) {
  return {
    data: {
      version: 3,
      km_calculation: { status: 'DONE', finished_at: '2026-11-12T12:00:10Z', message: null },
      total_km: 50,
      km_is_partial: false,
      total_duration_seconds: 6000,
      return_leg: { km: 9, source: 'CALCULATED', duration_seconds: 1000, geometry: null },
      legs: [
        { stop_id: 901, km: 13, source: 'CALCULATED', duration_seconds: 1500, geometry: null },
        { stop_id: 902, km: 6, source: 'MANUAL', duration_seconds: null, geometry: null },
        { stop_id: 905, km: 22, source: 'CALCULATED', duration_seconds: 1900, geometry: null },
      ],
      missing_locations: [],
      ...overrides,
    },
  }
}

function stopRows() {
  return screen.getAllByRole('listitem').filter((item) => item.hasAttribute('data-stop-key'))
}

async function renderEditor(route: Record<string, unknown> = detail()) {
  fetchRouteMock.mockResolvedValue({ collection_route: route })
  render(<CollectionRouteEditorScreen routeId="51" />)
  await screen.findByText('RUTA-31-AB12CD34')
}

function saved(route = detail({ version: 4 })) {
  return { collection_route: route, notified_generators: [], unload_requests_reset: [], unload_requests_cancelled: [] }
}

beforeEach(() => {
  vi.clearAllMocks()
  resetGeoMapMock()
  Element.prototype.scrollIntoView = vi.fn()
  fetchResourcesMock.mockResolvedValue({ data: { vehicles: [], drivers: [], assistants: [], start_branches: [] } })
  fetchUnloadBranchesMock.mockResolvedValue({ data: [] })
})

afterEach(() => {
  vi.useRealTimers()
})

describe('km calculado y manual (US2, T077)', () => {
  test('cada tramo y el regreso dicen si su km es calculado o manual; atribución de rutas', async () => {
    await renderEditor()
    expect(within(stopRows()[0]!).getByText('calculado')).toBeInTheDocument()
    expect(within(stopRows()[1]!).getByText('manual')).toBeInTheDocument()
    expect(screen.getByTestId('return-leg-source')).toHaveTextContent('calculado')
    expect(screen.getByText(/openrouteservice\.org/)).toBeInTheDocument()
  })

  test('escribir un km lo vuelve manual y "Recalcular este tramo" lo vuelve calculado; el PUT lo envía', async () => {
    updateRouteMock.mockResolvedValue(saved())
    await renderEditor()
    fireEvent.change(screen.getByLabelText('Km del tramo, parada 1'), { target: { value: '20' } })
    expect(within(stopRows()[0]!).getByText('manual')).toBeInTheDocument()
    fireEvent.click(within(stopRows()[1]!).getByRole('button', { name: 'Recalcular este tramo, parada 2' }))
    fireEvent.click(screen.getByRole('button', { name: 'Guardar' }))
    await waitFor(() => expect(updateRouteMock).toHaveBeenCalled())
    const payload = updateRouteMock.mock.calls[0]![1]
    expect(payload.stops[0]).toMatchObject({ leg_km: 20, leg_km_source: 'MANUAL' })
    expect(payload.stops[1]).toMatchObject({ leg_km_source: 'CALCULATED' })
    expect(payload.return_leg_km_source).toBe('CALCULATED')
  })

  test('"Recalcular regreso" y km de regreso escrito a mano', async () => {
    updateRouteMock.mockResolvedValue(saved())
    await renderEditor(detail({ return_leg_km_source: 'MANUAL' }))
    expect(screen.getByTestId('return-leg-source')).toHaveTextContent('manual')
    fireEvent.click(screen.getByRole('button', { name: 'Recalcular regreso' }))
    expect(screen.getByLabelText('Km de regreso')).toHaveValue(null)
    fireEvent.click(screen.getByRole('button', { name: 'Guardar' }))
    await waitFor(() => expect(updateRouteMock).toHaveBeenCalled())
    expect(updateRouteMock.mock.calls[0]![1]).toMatchObject({ return_leg_km: null, return_leg_km_source: 'CALCULATED' })
  })

  test('con la base confirmada, el regreso vacío vuelve el total parcial (FR-011)', async () => {
    await renderEditor(detail({ return_leg_km: null, return_leg_km_source: null }))
    expect(screen.getByText(/^Total: .* \(parcial\)$/)).toBeInTheDocument()
  })

  test('"calculando…" mientras PENDING y polling cada 2 s hasta que termina', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true })
    fetchKmMock.mockResolvedValueOnce(kmStatus({ km_calculation: { status: 'PENDING', finished_at: null, message: null } })).mockResolvedValueOnce(kmStatus())
    await renderEditor(detail({ km_calculation: { status: 'PENDING', requested_at: null, finished_at: null, message: null } }))
    expect(screen.getByText('Calculando km…')).toBeInTheDocument()
    await act(async () => {
      await vi.advanceTimersByTimeAsync(2000)
    })
    expect(fetchKmMock).toHaveBeenCalledTimes(1)
    await act(async () => {
      await vi.advanceTimersByTimeAsync(2000)
    })
    expect(fetchKmMock).toHaveBeenCalledTimes(2)
    await waitFor(() => expect(screen.queryByText('Calculando km…')).not.toBeInTheDocument())
    expect(screen.getByLabelText('Km del tramo, parada 3')).toHaveValue(22)
    expect(screen.getByLabelText('Km de regreso')).toHaveValue(9)
    // Llegar los km no es un cambio del usuario.
    expect(screen.queryByText('Hay cambios sin guardar.')).not.toBeInTheDocument()
  })

  // Bug 012b: el regreso ya era MANUAL en el servidor y el usuario lo edita
  // sin guardar; el polling (MANUAL con el valor viejo) no debe pisarlo.
  test('el polling no pisa un km de regreso MANUAL editado sin guardar', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true })
    fetchKmMock.mockResolvedValue(kmStatus({ return_leg: { km: 8.4, source: 'MANUAL', duration_seconds: null, geometry: null } }))
    await renderEditor(
      detail({ return_leg_km_source: 'MANUAL', km_calculation: { status: 'PENDING', requested_at: null, finished_at: null, message: null } })
    )
    fireEvent.change(screen.getByLabelText('Km de regreso'), { target: { value: '15' } })
    await act(async () => {
      await vi.advanceTimersByTimeAsync(2000)
    })
    await waitFor(() => expect(fetchKmMock).toHaveBeenCalled())
    await waitFor(() => expect(screen.queryByText('Calculando km…')).not.toBeInTheDocument())
    expect(screen.getByLabelText('Km de regreso')).toHaveValue(15)
    expect(screen.getByTestId('return-leg-source')).toHaveTextContent('manual')
  })

  test('tras 30 s sigue PENDING: deja de consultar y ofrece "Actualizar"', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true })
    fetchKmMock.mockResolvedValue(kmStatus({ km_calculation: { status: 'PENDING', finished_at: null, message: null } }))
    await renderEditor(detail({ km_calculation: { status: 'PENDING', requested_at: null, finished_at: null, message: null } }))
    await act(async () => {
      await vi.advanceTimersByTimeAsync(32000)
    })
    const calls = fetchKmMock.mock.calls.length
    expect(calls).toBeGreaterThanOrEqual(14)
    expect(calls).toBeLessThanOrEqual(15)
    const refresh = await screen.findByRole('button', { name: 'Actualizar' })
    fetchKmMock.mockResolvedValue(kmStatus())
    fireEvent.click(refresh)
    await act(async () => {
      await vi.advanceTimersByTimeAsync(2000)
    })
    await waitFor(() => expect(screen.queryByText('Calculando km…')).not.toBeInTheDocument())
  })

  test('si la versión cambió, no aplica los km y pide recargar', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true })
    fetchKmMock.mockResolvedValue(kmStatus({ version: 9 }))
    await renderEditor(detail({ km_calculation: { status: 'PENDING', requested_at: null, finished_at: null, message: null } }))
    await act(async () => {
      await vi.advanceTimersByTimeAsync(2000)
    })
    expect(await screen.findByText(/El recorrido cambió; recargue para ver los km/)).toBeInTheDocument()
    expect(screen.getByLabelText('Km del tramo, parada 3')).toHaveValue(17.5)
  })

  test.each([
    ['UNAVAILABLE', /El servicio de rutas no respondió/],
    ['QUOTA_EXCEEDED', /límite diario del servicio de rutas/],
    ['NOT_CONFIGURED', /servicio de rutas sin configurar/],
  ])('mensaje de %s', async (status, message) => {
    await renderEditor(detail({ km_calculation: { status, requested_at: null, finished_at: null, message: null } }))
    expect(screen.getAllByText(message).length).toBeGreaterThan(0)
  })

  test('sin servicio de rutas: "Calcular km" deshabilitado con "No disponible" y los tramos editables a mano', async () => {
    await renderEditor(detail({ capabilities: { routing: false, routing_reason: 'NOT_CONFIGURED', optimization: false, suggest_order: false, suggest_order_reason: 'NOT_CONFIGURED' } }))
    expect(screen.getByRole('button', { name: 'Calcular km' })).toBeDisabled()
    expect(screen.getAllByText('No disponible (servicio de rutas sin configurar)').length).toBeGreaterThan(0)
    expect(screen.getByLabelText('Km del tramo, parada 1')).toBeEnabled()
    expect(within(stopRows()[0]!).queryByRole('button', { name: /Recalcular este tramo/ })).not.toBeInTheDocument()
  })

  // Hallazgo web 2026-11-10: el motivo sale de `capabilities.routing_reason`, no se deduce.
  test('"No disponible" usa routing_reason aunque suggest_order_reason diga otra cosa', async () => {
    await renderEditor(
      detail({ capabilities: { routing: false, routing_reason: 'QUOTA_EXCEEDED', optimization: true, suggest_order: false, suggest_order_reason: 'EXCLUSIVE_SERVICE' } })
    )
    expect(screen.getByRole('button', { name: 'Calcular km' })).toBeDisabled()
    expect(screen.getByText(/Calcular km: No disponible hoy \(se alcanzó el límite diario del servicio de rutas\)/)).toBeInTheDocument()
  })

  test('routing_reason con routing disponible: avisa la causa y permite reintentar "Calcular km"', async () => {
    await renderEditor(
      detail({
        capabilities: { routing: true, routing_reason: 'UNAVAILABLE', optimization: true, suggest_order: true, suggest_order_reason: null },
        km_calculation: { status: 'DONE', requested_at: null, finished_at: null, message: null },
      })
    )
    expect(screen.getByRole('button', { name: 'Calcular km' })).toBeEnabled()
    expect(screen.getByText(/El último cálculo de km no se completó: el servicio de rutas no respondió\. Puede reintentar/)).toBeInTheDocument()
  })

  // M3 (revisión de seguridad 2026-11-10): otra organización confirmó una sede del recorrido.
  test('BRANCH_LOCATION_CHANGED: "La ubicación de una sede cambió y los km se recalcularon (fecha)"', async () => {
    await renderEditor(
      detail({
        branch_location_changed_at: '2026-11-10T15:30:00.000000Z',
        warnings: [{ code: 'BRANCH_LOCATION_CHANGED', at: '2026-11-10T15:30:00.000000Z', message: 'La ubicación de una sede cambió; km recalculados (10/11/2026 10:30).' }],
      })
    )
    const section = screen.getByRole('region', { name: 'Advertencias' })
    expect(within(section).getByText(/La ubicación de una sede cambió y los km se recalcularon \(10\/11\/2026,? 10:30\)/)).toBeInTheDocument()
    expect(within(section).queryByText(/km recalculados/)).not.toBeInTheDocument()
  })

  test('"Calcular km" pide el cálculo con la versión y sigue con el polling', async () => {
    calculateKmMock.mockResolvedValue({ collection_route: detail({ km_calculation: { status: 'PENDING', requested_at: null, finished_at: null, message: null } }) })
    await renderEditor()
    fireEvent.click(screen.getByRole('button', { name: 'Calcular km' }))
    await waitFor(() => expect(calculateKmMock).toHaveBeenCalledWith(51, { expectedVersion: 3 }))
    expect(await screen.findByText('Calculando km…')).toBeInTheDocument()
  })

  test('"Calcular km" con 503 muestra la causa', async () => {
    calculateKmMock.mockRejectedValue(new GeoServiceError('Sin cuota.', 'ROUTING_QUOTA_EXCEEDED', 1800))
    await renderEditor()
    fireEvent.click(screen.getByRole('button', { name: 'Calcular km' }))
    expect(await screen.findByText(/límite diario de consultas al servicio de rutas\. Intente mañana/)).toBeInTheDocument()
  })

  test('"Calcular km" pide guardar primero si hay cambios', async () => {
    await renderEditor()
    fireEvent.change(screen.getByLabelText('Km del tramo, parada 1'), { target: { value: '20' } })
    expect(screen.getByRole('button', { name: 'Calcular km' })).toBeDisabled()
  })

  test('"Falta confirmar: Sede X" con "Confirmar ubicación" en un diálogo', async () => {
    await renderEditor()
    const section = screen.getByRole('region', { name: 'Sedes por confirmar' })
    expect(within(section).getByText(/Sede Chía/)).toBeInTheDocument()
    fireEvent.click(within(section).getByRole('button', { name: 'Confirmar ubicación de Sede Chía' }))
    const dialog = await screen.findByRole('dialog')
    expect(within(dialog).getByRole('button', { name: 'panel de ubicación 155' })).toBeInTheDocument()
    // Al confirmar se recarga el recorrido (sin cambios locales).
    fireEvent.click(within(dialog).getByRole('button', { name: 'panel de ubicación 155' }))
    await waitFor(() => expect(fetchRouteMock).toHaveBeenCalledTimes(2))
  })
})

describe('mapa sincronizado con la lista (US3, T081)', () => {
  test('el mapa recibe las paradas numeradas y la parada sin ubicación se marca en la lista', async () => {
    await renderEditor()
    const { markers } = lastGeoMapProps('Mapa del recorrido')
    expect(markers?.map((marker) => marker.id)).toEqual(['base', 'stop:pickup-3301', 'stop:unload-905'])
    expect(within(stopRows()[1]!).getByText('Ubicación por confirmar')).toBeInTheDocument()
    expect(within(stopRows()[1]!).getByRole('link', { name: 'Sedes por confirmar' })).toHaveAttribute('href', '/admin/branches/location-review')
  })

  test('clic en un marcador resalta y desplaza a la parada', async () => {
    await renderEditor()
    fireEvent.click(screen.getByRole('button', { name: 'marcador stop:unload-905' }))
    expect(stopRows()[2]).toHaveAttribute('aria-current', 'true')
    expect(Element.prototype.scrollIntoView).toHaveBeenCalled()
  })

  test('"Ver en el mapa" en la parada resalta su marcador', async () => {
    await renderEditor()
    fireEvent.click(within(stopRows()[0]!).getByRole('button', { name: 'Ver en el mapa la parada 1' }))
    expect(lastGeoMapProps('Mapa del recorrido').selectedId).toBe('stop:pickup-3301')
    expect(within(stopRows()[1]!).queryByRole('button', { name: /Ver en el mapa/ })).not.toBeInTheDocument()
  })

  test('reordenar actualiza la numeración del mapa', async () => {
    await renderEditor()
    fireEvent.click(screen.getByRole('button', { name: 'Bajar parada 1' }))
    const labels = lastGeoMapProps('Mapa del recorrido').markers?.map((marker) => `${marker.id}:${marker.label}`)
    expect(labels).toContain('stop:pickup-3301:2')
  })
})

describe('degradación (T088)', () => {
  test('con el mapa caído, la lista, guardar y confirmar siguen operando', async () => {
    geoMapState.down = true
    updateRouteMock.mockResolvedValue(saved())
    await renderEditor()
    expect(screen.getByText(/El mapa no está disponible/)).toBeInTheDocument()
    fireEvent.click(screen.getByRole('button', { name: 'Bajar parada 1' }))
    fireEvent.click(screen.getByRole('button', { name: 'Guardar' }))
    await waitFor(() => expect(updateRouteMock).toHaveBeenCalled())
    expect(await screen.findByText('Cambios guardados.')).toBeInTheDocument()
  })
})

describe('"Sugerir orden" (US4, T098)', () => {
  const proposal = {
    based_on_version: 3,
    stops: [
      { stop_type: 'PICKUP', transport_schedule_id: 3302, stop_id: 902 },
      { stop_type: 'PICKUP', transport_schedule_id: 3301, stop_id: 901 },
      { stop_type: 'UNLOAD', id: 905, unload_branch_id: 55 },
    ],
    km_current: 44.4,
    km_proposed: 40.1,
    km_difference: -4.3,
    km_comparison: { available: true, message: null },
    duration_current_seconds: 5400,
    duration_proposed_seconds: 5000,
    compared_stops_count: 3,
    issues: [{ code: 'CAPACITY_NOT_VERIFIED_M3', transport_schedule_id: 3301, stop_id: 901, message: 'Sin dato de volumen: no se verificó la capacidad en m³.' }],
    unload_changes: [],
    attribution: 'Rutas y optimización: © openrouteservice.org by HeiGIT',
  }

  test('muestra la propuesta; "Descartar" no cambia nada', async () => {
    suggestOrderMock.mockResolvedValue({ proposal })
    await renderEditor()
    fireEvent.click(screen.getByRole('button', { name: 'Sugerir orden' }))
    await waitFor(() => expect(suggestOrderMock).toHaveBeenCalledWith(51, { expectedVersion: 3 }))
    const dialog = await screen.findByRole('dialog')
    expect(within(dialog).getByText('SOL-2026-0812:')).toBeInTheDocument()
    fireEvent.click(within(dialog).getByRole('button', { name: 'Descartar' }))
    expect(within(stopRows()[0]!).getByText('SOL-2026-0812')).toBeInTheDocument()
    expect(updateRouteMock).not.toHaveBeenCalled()
  })

  test('"Aceptar" reordena, deja cambios sin guardar y se guarda con based_on_version', async () => {
    suggestOrderMock.mockResolvedValue({ proposal })
    updateRouteMock.mockResolvedValue(saved())
    await renderEditor()
    fireEvent.click(screen.getByRole('button', { name: 'Sugerir orden' }))
    fireEvent.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Aceptar propuesta' }))
    expect(within(stopRows()[0]!).getByText('SOL-2026-0830')).toBeInTheDocument()
    expect(screen.getByText('Hay cambios sin guardar.')).toBeInTheDocument()
    fireEvent.click(screen.getByRole('button', { name: 'Guardar' }))
    await waitFor(() => expect(updateRouteMock).toHaveBeenCalled())
    expect(updateRouteMock.mock.calls[0]![1].expected_version).toBe(3)
  })

  test('en Confirmado avisa la reprogramación (FR-019)', async () => {
    suggestOrderMock.mockResolvedValue({ proposal })
    await renderEditor(detail({ status: { code: 'CONF', name: 'Confirmada' } }))
    fireEvent.click(screen.getByRole('button', { name: 'Sugerir orden' }))
    expect(await screen.findByText(/Aceptar esta propuesta es reprogramar/)).toBeInTheDocument()
  })

  test('con cambios sin guardar pide guardar primero', async () => {
    await renderEditor()
    fireEvent.click(screen.getByRole('button', { name: 'Bajar parada 1' }))
    expect(screen.getByRole('button', { name: 'Sugerir orden' })).toBeDisabled()
    expect(screen.getByText('Guarde los cambios para sugerir un orden.')).toBeInTheDocument()
  })

  test('deshabilitado con su motivo (servicio exclusivo)', async () => {
    await renderEditor(detail({ capabilities: { routing: true, optimization: true, suggest_order: false, suggest_order_reason: 'EXCLUSIVE_SERVICE' } }))
    expect(screen.getByRole('button', { name: 'Sugerir orden' })).toBeDisabled()
    expect(screen.getByText(/servicio exclusivo tiene un orden fijo/)).toBeInTheDocument()
  })

  test('no aparece En ruta', async () => {
    await renderEditor(detail({ status: { code: 'EJEC', name: 'En ejecución' }, capabilities: { routing: true, optimization: true, suggest_order: false, suggest_order_reason: 'STATUS' } }))
    expect(screen.queryByRole('button', { name: 'Sugerir orden' })).not.toBeInTheDocument()
  })

  test('422 y 503 muestran la causa sin proponer (US4-5)', async () => {
    const message = 'Sugerir orden admite hasta 34 recolecciones con ubicación (este recorrido tiene 40).'
    suggestOrderMock.mockRejectedValueOnce(new ApiValidationError(message, { stops: [message] }, { message, code: 'TOO_MANY_STOPS', errors: { stops: [message] } }))
    await renderEditor()
    fireEvent.click(screen.getByRole('button', { name: 'Sugerir orden' }))
    expect(await screen.findByText(message)).toBeInTheDocument()
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument()

    suggestOrderMock.mockRejectedValueOnce(new GeoServiceError('No disponible.', 'ROUTING_UNAVAILABLE', null))
    fireEvent.click(screen.getByRole('button', { name: 'Sugerir orden' }))
    expect(await screen.findByText(/El servicio de rutas no responde/)).toBeInTheDocument()
  })
})
