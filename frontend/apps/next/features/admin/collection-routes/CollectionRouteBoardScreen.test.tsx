import { fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { beforeEach, describe, expect, test, vi } from 'vitest'
import { CollectionRouteBoardScreen } from './CollectionRouteBoardScreen'

const fetchBoardMock = vi.fn()
const fetchRoutesMock = vi.fn()
const pushMock = vi.fn()
const replaceMock = vi.fn()

vi.mock('app/features/admin/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/api')>()
  return {
    ...actual,
    fetchCollectionRouteBoard: (...args: unknown[]) => fetchBoardMock(...args),
    fetchCollectionRoutes: (...args: unknown[]) => fetchRoutesMock(...args),
  }
})

vi.mock('next/navigation', () => ({
  useRouter: () => ({ push: pushMock, replace: replaceMock }),
}))

// El panel de pendientes tiene su propia suite.
vi.mock('./PendingCollectionsPanel', () => ({
  PendingCollectionsPanel: () => <div data-testid="pending-panel" />,
}))

let currentUser = {
  id: 1,
  is_platform_staff: false,
  tenant_organization_id: 31,
  permissions: ['transport_schedules.read', 'transport_schedules.create', 'transport_schedules.update'],
}

vi.mock('app/provider/auth', () => ({
  useAuth: () => ({ user: currentUser, isLoading: false, refresh: vi.fn(), logout: vi.fn() }),
  useRequireAuth: () => ({ isAuthorized: true, user: currentUser, isLoading: false }),
}))

function routeSummary(overrides: Record<string, unknown> = {}) {
  return {
    id: 51,
    route_code: 'RUTA-31-AB12CD34',
    status: { code: 'CONF', name: 'Confirmada' },
    departure_at: '2026-11-12T12:00:00Z',
    planned_end_at: '2026-11-12T17:00:00Z',
    pickup_count: 6,
    unload_count: 1,
    total_km: 42.5,
    km_is_partial: false,
    max_load_kg: 1200,
    max_load_m3: 7.4,
    has_missing_weight: false,
    has_missing_volume: true,
    is_exclusive: false,
    version: 3,
    ...overrides,
  }
}

function board() {
  return {
    date: '2026-11-12',
    pending_count: 37,
    vehicles: [
      {
        id: 4,
        plate_number: 'TSX123',
        vehicle_type: { id: 2, name: 'Camión' },
        operational_status: 'ACTIVE',
        is_active: true,
        is_assignable: true,
        capacity_kg: 1000,
        capacity_m3: 10,
        routes: [
          routeSummary({ id: 50, route_code: 'RUTA-A', departure_at: '2026-11-12T11:00:00Z', status: { code: 'BOR', name: 'Borrador' }, km_is_partial: true, total_km: 10, max_load_kg: 300 }),
          routeSummary({ id: 51, route_code: 'RUTA-B' }),
        ],
      },
      {
        id: 5,
        plate_number: 'XYZ789',
        vehicle_type: { id: 2, name: 'Camión' },
        operational_status: 'ACTIVE',
        is_active: true,
        is_assignable: true,
        capacity_kg: 800,
        capacity_m3: null,
        routes: [],
      },
      {
        id: 6,
        plate_number: 'OUT001',
        vehicle_type: null,
        operational_status: 'OUT_OF_SERVICE',
        is_active: true,
        is_assignable: false,
        capacity_kg: null,
        capacity_m3: null,
        routes: [],
      },
    ],
  }
}

describe('CollectionRouteBoardScreen (US2, R10)', () => {
  beforeEach(() => {
    currentUser = {
      id: 1,
      is_platform_staff: false,
      tenant_organization_id: 31,
      permissions: ['transport_schedules.read', 'transport_schedules.create', 'transport_schedules.update'],
    }
    fetchBoardMock.mockReset()
    fetchBoardMock.mockResolvedValue(board())
    fetchRoutesMock.mockResolvedValue({ data: [], meta: { current_page: 1, last_page: 1, total: 0 } })
    pushMock.mockReset()
    replaceMock.mockReset()
  })

  test('un carril por vehículo con sus recorridos en orden de salida y su estado', async () => {
    render(<CollectionRouteBoardScreen initialDate="2026-11-12" />)

    const lane = await screen.findByRole('region', { name: 'Vehículo TSX123' })
    expect(fetchBoardMock).toHaveBeenCalledWith({ date: '2026-11-12', organizationId: undefined })
    expect(screen.getByRole('region', { name: 'Vehículo XYZ789' })).toBeInTheDocument()

    const blocks = within(lane).getAllByRole('article')
    expect(blocks).toHaveLength(2)
    expect(within(blocks[0]!).getByText('Borrador')).toBeInTheDocument()
    expect(within(blocks[1]!).getByText('Confirmado')).toBeInTheDocument()
    expect(within(blocks[1]!).getByText('07:00 – 12:00')).toBeInTheDocument()
    expect(within(blocks[1]!).getByText('6 recolecciones · 1 descargue')).toBeInTheDocument()
    // Sin códigos internos de estado en la UI.
    expect(screen.queryByText('CONF')).not.toBeInTheDocument()
    expect(screen.getByText('37 pendientes')).toBeInTheDocument()
  })

  test('km con marca de parcial', async () => {
    render(<CollectionRouteBoardScreen initialDate="2026-11-12" />)
    const lane = await screen.findByRole('region', { name: 'Vehículo TSX123' })
    const [first, second] = within(lane).getAllByRole('article')
    expect(within(first!).getByText('10 km (parcial)')).toBeInTheDocument()
    expect(within(second!).getByText('42,5 km')).toBeInTheDocument()
  })

  test('barras de capacidad: rojo al exceder y "sin capacidad registrada"', async () => {
    render(<CollectionRouteBoardScreen initialDate="2026-11-12" />)
    const lane = await screen.findByRole('region', { name: 'Vehículo TSX123' })
    const second = within(lane).getAllByRole('article')[1]!
    expect(within(second).getByRole('meter', { name: 'Carga en kg' })).toHaveAttribute('data-exceeded', 'true')
    expect(within(second).getByRole('meter', { name: 'Carga en m³' })).not.toHaveAttribute('data-exceeded')
    expect(within(second).getByText('Hay residuos sin dato de volumen')).toBeInTheDocument()

    const xyzLane = screen.getByRole('region', { name: 'Vehículo XYZ789' })
    expect(within(xyzLane).getByText(/m³: sin capacidad registrada/)).toBeInTheDocument()
  })

  test('el bloque enlaza al editor del recorrido', async () => {
    render(<CollectionRouteBoardScreen initialDate="2026-11-12" />)
    const lane = await screen.findByRole('region', { name: 'Vehículo TSX123' })
    const link = within(lane).getByRole('link', { name: /RUTA-B/ })
    expect(link).toHaveAttribute('href', '/admin/collection-routes/51')
  })

  test('el vehículo no asignable no ofrece recorrido nuevo pero sí sigue en el tablero', async () => {
    render(<CollectionRouteBoardScreen initialDate="2026-11-12" />)
    const outLane = await screen.findByRole('region', { name: 'Vehículo OUT001' })
    expect(within(outLane).getByText('No disponible para recorridos nuevos')).toBeInTheDocument()
    expect(within(outLane).queryByRole('button', { name: /Nuevo recorrido/ })).not.toBeInTheDocument()

    const okLane = screen.getByRole('region', { name: 'Vehículo XYZ789' })
    expect(within(okLane).getByRole('button', { name: 'Nuevo recorrido en XYZ789' })).toBeInTheDocument()
  })

  test('sin permiso de crear no hay botón de recorrido nuevo', async () => {
    currentUser = { ...currentUser, permissions: ['transport_schedules.read'] }
    render(<CollectionRouteBoardScreen initialDate="2026-11-12" />)
    await screen.findByRole('region', { name: 'Vehículo XYZ789' })
    expect(screen.queryByRole('button', { name: /Nuevo recorrido/ })).not.toBeInTheDocument()
  })

  test('navegar la fecha recarga el tablero y actualiza la URL', async () => {
    render(<CollectionRouteBoardScreen initialDate="2026-11-12" />)
    await screen.findByRole('region', { name: 'Vehículo TSX123' })

    fireEvent.click(screen.getByRole('button', { name: 'Día siguiente' }))
    await waitFor(() => expect(fetchBoardMock).toHaveBeenLastCalledWith({ date: '2026-11-13', organizationId: undefined }))
    expect(replaceMock).toHaveBeenCalledWith('/admin/collection-routes?date=2026-11-13')
  })

  test('muestra en solo lectura los recorridos de otra organización que incluyen las solicitudes del Gestor (FR-016)', async () => {
    fetchRoutesMock.mockResolvedValue({
      data: [
        {
          id: 70,
          route_code: 'RUTA-S-1',
          read_only: true,
          view: 'chain',
          status: { code: 'CONF', name: 'Confirmada' },
          route_date: '2026-11-12',
          departure_at: '2026-11-12T13:00:00Z',
          vehicle: { id: 9, plate_number: 'SUB111', vehicle_type_id: 2 },
          driver: null,
          assistant: null,
          stops: [],
        },
      ],
      meta: { current_page: 1, last_page: 1, total: 1 },
    })
    render(<CollectionRouteBoardScreen initialDate="2026-11-12" />)

    const section = await screen.findByRole('region', { name: 'Recorridos de otras organizaciones con sus solicitudes' })
    expect(fetchRoutesMock).toHaveBeenCalledWith(expect.objectContaining({ dateFrom: '2026-11-12', dateTo: '2026-11-12' }))
    expect(within(section).getByRole('link', { name: /RUTA-S-1/ })).toHaveAttribute('href', '/admin/collection-routes/70')
    expect(within(section).getByText('Solo lectura')).toBeInTheDocument()
  })

  // Spec 017 (T015, research R5): la tarjeta "Por programar" de Inicio enlaza
  // con `?panel=pending`; el Planificador lleva al panel de pendientes.
  describe('panel de pendientes desde la URL (spec 017 T015)', () => {
    const scrollIntoViewMock = vi.fn()

    beforeEach(() => {
      scrollIntoViewMock.mockReset()
      Element.prototype.scrollIntoView = scrollIntoViewMock
    })

    test('con initialPanel="pending" lleva la vista al panel de pendientes', async () => {
      render(<CollectionRouteBoardScreen initialDate="2026-11-12" initialPanel="pending" />)

      const panel = await screen.findByTestId('pending-panel')
      const section = screen.getByRole('region', { name: 'Recolecciones pendientes' })
      expect(section).toContainElement(panel)
      await waitFor(() => expect(scrollIntoViewMock).toHaveBeenCalledTimes(1))
      expect(scrollIntoViewMock.mock.contexts[0]).toBe(section)
    })

    test('sin el parámetro no mueve la vista', async () => {
      render(<CollectionRouteBoardScreen initialDate="2026-11-12" />)

      await screen.findByTestId('pending-panel')
      expect(scrollIntoViewMock).not.toHaveBeenCalled()
    })

    test('recargar el tablero no vuelve a mover la vista', async () => {
      render(<CollectionRouteBoardScreen initialDate="2026-11-12" initialPanel="pending" />)
      await waitFor(() => expect(scrollIntoViewMock).toHaveBeenCalledTimes(1))

      fireEvent.click(screen.getByRole('button', { name: 'Día siguiente' }))
      await waitFor(() => expect(fetchBoardMock).toHaveBeenLastCalledWith({ date: '2026-11-13', organizationId: undefined }))
      expect(scrollIntoViewMock).toHaveBeenCalledTimes(1)
    })
  })
})
