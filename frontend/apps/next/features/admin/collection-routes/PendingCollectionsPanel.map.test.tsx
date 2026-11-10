import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { beforeEach, describe, expect, test, vi } from 'vitest'
import { lastGeoMapProps, resetGeoMapMock } from '../../../test/mocks/GeoMapMock'
import { PendingCollectionsPanel } from './PendingCollectionsPanel'

// Spec 012b (US5, FR-013, P6, T105): vista de mapa del panel de pendientes.

const fetchPendingMock = vi.fn()
const fetchPendingMapMock = vi.fn()

vi.mock('app/features/admin/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/api')>()
  return {
    ...actual,
    fetchCollectionRoutePendingItems: (...args: unknown[]) => fetchPendingMock(...args),
    fetchCollectionRoutePendingMap: (...args: unknown[]) => fetchPendingMapMock(...args),
  }
})

vi.mock('@/features/admin/maps/GeoMap', async () => {
  const { GeoMapMock } = await import('../../../test/mocks/GeoMapMock')
  return { GeoMap: GeoMapMock }
})

const facets = {
  departments: [{ id: 11, name: 'Bogotá D.C.' }],
  municipalities: [{ id: 1, name: 'Bogotá', department_id: 11 }],
  localities: [{ id: 11, name: 'Suba', municipality_id: 1 }],
}

function request(id: number, items = [id * 10 + 1, id * 10 + 2]) {
  return {
    id,
    request_code: `SOL-${id}`,
    flow_type: 'DIRECT',
    is_exclusive_service: false,
    requested_collection_date: '2026-11-12',
    scheduling_status: 'UNSCHEDULED',
    generator: { id: 77, legal_name: 'Clínica Norte' },
    branch: { id: id + 1000, name: `Sede ${id}`, address: null, municipality: null, locality: null },
    gestor_organization_id: null,
    items: items.map((itemId) => ({
      id: itemId,
      waste: { id: 9, name: 'Biosanitarios', code: null },
      estimated_quantity: 10,
      measurement_unit: { code: 'KG' },
      estimated_weight_kg: 10,
      estimated_volume_m3: null,
    })),
  }
}

const page = (data: unknown[], meta = { current_page: 1, last_page: 1, total: data.length }) => ({ data, meta, facets })

function point(id: number, latitude: number, longitude: number, status: 'CONFIRMED' | 'PENDING' = 'CONFIRMED') {
  return {
    service_request_id: id,
    request_code: `SOL-${id}`,
    branch_id: id + 1000,
    branch_name: `Sede ${id}`,
    generator: { id: 77, legal_name: 'Clínica Norte' },
    latitude,
    longitude,
    location_status: status,
    unscheduled_items_count: 2,
    requested_collection_date: '2026-11-12',
    is_exclusive_service: false,
  }
}

// Área del mock: lng [-74.2, -74.0] × lat [4.6, 4.75].
const mapData = {
  points: [point(1, 4.65, -74.1), point(2, 4.7, -74.05, 'PENDING'), point(3, 4.9, -74.1)],
  without_location: [{ service_request_id: 4, request_code: 'SOL-4', branch_id: 1004, branch_name: 'Sede Chía', location_status: 'NONE', can_confirm: true }],
  truncated: false,
  limit: 1000,
}

async function openMap(props: Partial<React.ComponentProps<typeof PendingCollectionsPanel>> = {}) {
  render(<PendingCollectionsPanel {...props} />)
  await screen.findByText(/No hay recolecciones pendientes|SOL-/)
  fireEvent.click(screen.getByRole('button', { name: 'Mapa' }))
  await waitFor(() => expect(fetchPendingMapMock).toHaveBeenCalled())
  await screen.findByRole('region', { name: 'Mapa de recolecciones pendientes' })
}

describe('PendingCollectionsPanel: vista de mapa (US5)', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    resetGeoMapMock()
    fetchPendingMock.mockImplementation(async (params: { serviceRequestIds?: number[] }) =>
      params?.serviceRequestIds ? page(params.serviceRequestIds.map((id) => request(id))) : page([request(1)])
    )
    fetchPendingMapMock.mockResolvedValue({ data: mapData })
  })

  test('alternar lista/mapa; los puntos con clustering y el marcador hueco "por confirmar" (P6)', async () => {
    await openMap()
    const props = lastGeoMapProps('Mapa de recolecciones pendientes')
    expect(props.cluster).toBe(true)
    expect(props.markers?.map((marker) => [marker.id, Boolean(marker.hollow)])).toEqual([
      ['req:1', false],
      ['req:2', true],
      ['req:3', false],
    ])
    expect(screen.getByText(/ubicación por confirmar/i)).toBeInTheDocument()
    fireEvent.click(screen.getByRole('button', { name: 'Lista' }))
    expect(screen.queryByRole('region', { name: 'Mapa de recolecciones pendientes' })).not.toBeInTheDocument()
  })

  test('las sin ubicación se listan aparte', async () => {
    await openMap()
    const section = screen.getByRole('region', { name: 'Pendientes sin ubicación' })
    expect(within(section).getByText(/SOL-4/)).toBeInTheDocument()
    expect(within(section).getByText(/Sede Chía/)).toBeInTheDocument()
  })

  test('el área selecciona los puntos dentro (pointInPolygon) y el clic suma o quita', async () => {
    await openMap()
    fireEvent.click(screen.getByRole('button', { name: 'simular área' }))
    expect(lastGeoMapProps('Mapa de recolecciones pendientes').selectedIds).toEqual(['req:1', 'req:2'])
    expect(screen.getByText('2 solicitudes seleccionadas en el mapa')).toBeInTheDocument()
    fireEvent.click(screen.getByRole('button', { name: 'marcador req:3' }))
    expect(lastGeoMapProps('Mapa de recolecciones pendientes').selectedIds).toEqual(['req:1', 'req:2', 'req:3'])
    fireEvent.click(screen.getByRole('button', { name: 'marcador req:1' }))
    expect(lastGeoMapProps('Mapa de recolecciones pendientes').selectedIds).toEqual(['req:2', 'req:3'])
  })

  test('los filtros se aplican al mapa (US5-3)', async () => {
    await openMap()
    fireEvent.change(screen.getByLabelText('Buscar'), { target: { value: 'Clínica' } })
    await waitFor(() => expect(fetchPendingMapMock).toHaveBeenLastCalledWith(expect.objectContaining({ search: 'Clínica' })))
  })

  test('aviso de truncated', async () => {
    fetchPendingMapMock.mockResolvedValue({ data: { ...mapData, truncated: true } })
    await openMap()
    expect(screen.getByText(/más de 1000 pendientes/)).toBeInTheDocument()
  })

  test('"Agregar a recorrido nuevo" pide pending-items con service_request_ids y sigue el flujo de la 012', async () => {
    const onAddToNew = vi.fn()
    await openMap({ onAddToNew })
    fireEvent.click(screen.getByRole('button', { name: 'simular área' }))
    await act(async () => {
      fireEvent.click(screen.getByRole('button', { name: 'Agregar a recorrido nuevo' }))
    })
    await waitFor(() => expect(onAddToNew).toHaveBeenCalled())
    expect(fetchPendingMock).toHaveBeenLastCalledWith(expect.objectContaining({ serviceRequestIds: [1, 2], perPage: 50 }))
    const [requests, itemIds] = onAddToNew.mock.calls[0]!
    expect(requests.map((r: { id: number }) => r.id)).toEqual([1, 2])
    expect(itemIds).toEqual([11, 12, 21, 22])
  })

  test('"Agregar al recorrido" del editor excluye residuos ya puestos', async () => {
    const onAdd = vi.fn()
    await openMap({ onAdd, excludeItemIds: [12] })
    fireEvent.click(screen.getByRole('button', { name: 'marcador req:1' }))
    await act(async () => {
      fireEvent.click(screen.getByRole('button', { name: 'Agregar al recorrido' }))
    })
    await waitFor(() => expect(onAdd).toHaveBeenCalled())
    expect(onAdd.mock.calls[0]![1]).toEqual([11])
  })

  test('si el mapa no carga los puntos, avisa y la lista sigue disponible', async () => {
    fetchPendingMapMock.mockRejectedValue(new Error('Error inesperado (500).'))
    render(<PendingCollectionsPanel />)
    await screen.findByText('SOL-1')
    fireEvent.click(screen.getByRole('button', { name: 'Mapa' }))
    expect(await screen.findByText(/No se pudieron cargar los puntos del mapa/)).toBeInTheDocument()
    fireEvent.click(screen.getByRole('button', { name: 'Lista' }))
    expect(screen.getByText('SOL-1')).toBeInTheDocument()
  })
})

// Spec 012b (US6, T116): en la lista, la sede sin ubicación confirmada se marca con enlace al listado.
describe('PendingCollectionsPanel: marca de sede sin confirmar (T116)', () => {
  beforeEach(() => vi.clearAllMocks())

  test('la solicitud con sede por confirmar se marca y enlaza a "Sedes por confirmar"', async () => {
    const pendingBranch = { ...request(5), branch: { ...request(5).branch, location: { status: 'PENDING', latitude: null, longitude: null } } }
    const confirmedBranch = { ...request(6), branch: { ...request(6).branch, location: { status: 'CONFIRMED', latitude: 4.6, longitude: -74.1 } } }
    fetchPendingMock.mockResolvedValue(page([pendingBranch, confirmedBranch]))
    render(<PendingCollectionsPanel />)
    const pendingRow = await screen.findByTestId('pending-request-5')
    expect(within(pendingRow).getByText('Ubicación por confirmar')).toBeInTheDocument()
    expect(within(pendingRow).getByRole('link', { name: 'Sedes por confirmar' })).toHaveAttribute('href', '/admin/branches/location-review')
    expect(within(screen.getByTestId('pending-request-6')).queryByRole('link', { name: 'Sedes por confirmar' })).not.toBeInTheDocument()
  })
})
