import { render, screen, within } from '@testing-library/react'
import { beforeEach, describe, expect, test, vi } from 'vitest'
import { MyRoutesScreen } from './MyRoutesScreen'

const fetchRoutesMock = vi.fn()
const requireAuthMock = vi.fn()

vi.mock('app/features/admin/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/api')>()
  return { ...actual, fetchCollectionRoutes: (...args: unknown[]) => fetchRoutesMock(...args) }
})

vi.mock('app/provider/auth', () => ({
  useRequireAuth: (permission: unknown) => {
    requireAuthMock(permission)
    return { isAuthorized: true, user: { id: 9, permissions: ['transport_routes.read_assigned'] }, isLoading: false }
  },
}))

function row(overrides: Record<string, unknown> = {}) {
  return {
    id: 51,
    route_code: 'RUTA-31-AB12CD34',
    status: { code: 'EJEC', name: 'En ejecución' },
    departure_at: '2026-11-12T12:00:00Z',
    planned_end_at: null,
    pickup_count: 3,
    unload_count: 1,
    total_km: 42.5,
    km_is_partial: false,
    max_load_kg: null,
    max_load_m3: null,
    has_missing_weight: false,
    has_missing_volume: false,
    is_exclusive: false,
    version: 4,
    vehicle: { id: 4, plate_number: 'TSX123' },
    route_date: '2026-11-12',
    read_only: false,
    view: 'full',
    ...overrides,
  }
}

// Spec 014 (T055, US3, FR-020, FR-021, aclaración 22).
describe('MyRoutesScreen', () => {
  beforeEach(() => vi.clearAllMocks())

  test('exige transport_routes.read_assigned y lista los recorridos asignados con enlace al editor', async () => {
    fetchRoutesMock.mockResolvedValue({ data: [row(), row({ id: 52, route_code: 'RUTA-31-ZZ', status: { code: 'CONF', name: 'Confirmado' } })], meta: { current_page: 1, last_page: 1, total: 2, unlinked: false } })
    render(<MyRoutesScreen />)
    expect(requireAuthMock).toHaveBeenCalledWith('transport_routes.read_assigned')

    const list = await screen.findByRole('list', { name: 'Mis recorridos' })
    const items = within(list).getAllByRole('listitem')
    expect(items).toHaveLength(2)
    expect(within(items[0]!).getByRole('link', { name: 'RUTA-31-AB12CD34' })).toHaveAttribute('href', '/admin/collection-routes/51')
    expect(within(items[0]!).getByText('En ruta')).toBeInTheDocument()
    expect(within(items[0]!).getByText('Salida 07:00 · TSX123 · 3 recolecciones, 1 descargue')).toBeInTheDocument()
    expect(within(items[1]!).getByText('Confirmado')).toBeInTheDocument()
  })

  // Revisión de código (hallazgos 3 y 5): pide explícitamente `scope=assigned`
  // (un usuario con Logística + Conductor/Auxiliar recibiría toda la
  // organización sin él) y respeta el orden del servidor (EJEC, CONF, FIN), sin
  // reordenar en el cliente ni descartar filas.
  test('pide scope=assigned y conserva el orden del servidor', async () => {
    fetchRoutesMock.mockResolvedValue({
      data: [
        row({ id: 60, route_code: 'RUTA-EN-RUTA', status: { code: 'EJEC', name: 'En ejecución' } }),
        row({ id: 61, route_code: 'RUTA-CONFIRMADA', status: { code: 'CONF', name: 'Confirmado' } }),
        row({ id: 62, route_code: 'RUTA-FINALIZADA', status: { code: 'FIN', name: 'Finalizado' } }),
      ],
      meta: { current_page: 1, last_page: 1, total: 3, unlinked: false },
    })
    render(<MyRoutesScreen />)

    const list = await screen.findByRole('list', { name: 'Mis recorridos' })
    expect(fetchRoutesMock).toHaveBeenCalledWith(expect.objectContaining({ scope: 'assigned' }))
    const codes = within(list)
      .getAllByRole('link')
      .map((link) => link.textContent)
    expect(codes).toEqual(['RUTA-EN-RUTA', 'RUTA-CONFIRMADA', 'RUTA-FINALIZADA'])
  })

  // Spec 016 (T025, aclaración 7): los recorridos de los que salió siguen en
  // la lista, con el distintivo de solo lectura.
  test('el recorrido del que salió se lista con el distintivo de solo lectura', async () => {
    fetchRoutesMock.mockResolvedValue({
      data: [row(), row({ id: 53, route_code: 'RUTA-SALIDA', read_only: true, view: 'past_crew' })],
      meta: { current_page: 1, last_page: 1, total: 2, unlinked: false },
    })
    render(<MyRoutesScreen />)
    const items = within(await screen.findByRole('list', { name: 'Mis recorridos' })).getAllByRole('listitem')
    expect(items).toHaveLength(2)
    expect(within(items[0]!).queryByText(/Solo lectura/)).not.toBeInTheDocument()
    expect(within(items[1]!).getByRole('link', { name: 'RUTA-SALIDA' })).toHaveAttribute('href', '/admin/collection-routes/53')
    expect(within(items[1]!).getByText('Solo lectura: ya no estás asignado a este recorrido')).toBeInTheDocument()
  })

  // Spec 016 (aclaración 7, contracts/api.md): la fila `past_crew` trae en
  // `null` los conteos, los km y la carga máxima; no se muestran "0" ni "null".
  test('la fila del que salió no muestra conteos ni totales en null', async () => {
    fetchRoutesMock.mockResolvedValue({
      data: [
        row({ id: 53, route_code: 'RUTA-SALIDA', read_only: true, view: 'past_crew', pickup_count: null, unload_count: null, total_km: null, max_load_kg: null, max_load_m3: null }),
      ],
      meta: { current_page: 1, last_page: 1, total: 1, unlinked: false },
    })
    render(<MyRoutesScreen />)
    const [item] = within(await screen.findByRole('list', { name: 'Mis recorridos' })).getAllByRole('listitem')
    expect(item).not.toHaveTextContent(/recolecci|descargue|null|NaN|\b0\b/)
  })

  test('sin ficha ligada: aviso y ningún recorrido', async () => {
    fetchRoutesMock.mockResolvedValue({ data: [], meta: { current_page: 1, last_page: 1, total: 0, unlinked: true } })
    render(<MyRoutesScreen />)
    expect(await screen.findByRole('alert')).toHaveTextContent('Su cuenta no está ligada a una ficha de personal de transporte.')
    expect(screen.queryByRole('list', { name: 'Mis recorridos' })).not.toBeInTheDocument()
  })

  test('ligado y sin recorridos asignados', async () => {
    fetchRoutesMock.mockResolvedValue({ data: [], meta: { current_page: 1, last_page: 1, total: 0, unlinked: false } })
    render(<MyRoutesScreen />)
    expect(await screen.findByText('No tiene recorridos asignados confirmados, en ruta o finalizados.')).toBeInTheDocument()
  })

  test('error de carga', async () => {
    fetchRoutesMock.mockRejectedValue(new Error('Falló la red.'))
    render(<MyRoutesScreen />)
    expect(await screen.findByRole('alert')).toHaveTextContent('Falló la red.')
  })
})
