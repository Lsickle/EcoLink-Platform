import { act, fireEvent, render, screen, within } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import type { HomeSummary, HomeSummaryCard } from 'app/features/home/types'
import { RateLimitError } from 'app/features/admin/api'
import { HomeScreen } from './HomeScreen'

const fetchHomeSummaryMock = vi.fn()

vi.mock('app/features/home/api', () => ({
  fetchHomeSummary: (...args: unknown[]) => fetchHomeSummaryMock(...args),
}))

vi.mock('next/navigation', () => ({
  useRouter: () => ({ push: vi.fn(), replace: vi.fn() }),
  usePathname: () => '/',
}))

type TestUser = {
  id: number
  username: string
  permissions: string[]
  is_platform_staff?: boolean
  organization_enabled_sidebar_modules?: string[]
  organization_business_roles?: string[]
  person?: { first_name: string }
  organization?: { id: number; legal_name: string } | null
}

let currentUser: TestUser = {
  id: 1,
  username: 's12-g-log',
  permissions: ['transport_schedules.read'],
  organization_enabled_sidebar_modules: ['LOGISTICA'],
  person: { first_name: 'Laura' },
  organization: { id: 7, legal_name: 'Gestora del Norte S.A.S.' },
}

vi.mock('app/provider/auth', () => ({
  useAuth: () => ({ user: currentUser, isLoading: false, logout: vi.fn() }),
  useRequireAuth: () => ({ isAuthorized: true, user: currentUser, isLoading: false, logout: vi.fn() }),
}))

function card(overrides: Partial<HomeSummaryCard>): HomeSummaryCard {
  return {
    key: 'routes_today',
    module: 'LOGISTICA',
    label: 'Recorridos de hoy',
    status: 'ok',
    count: 3,
    breakdown: [],
    href: '/admin/collection-routes?date=2026-11-17',
    ...overrides,
  }
}

function summary(cards: HomeSummaryCard[]): HomeSummary {
  return { generated_at: '2026-11-17T15:04:05-05:00', today: '2026-11-17', timezone: 'America/Bogota', cards }
}

async function renderHome() {
  render(<HomeScreen />)
  await act(async () => {})
}

describe('HomeScreen (spec 017 T007)', () => {
  beforeEach(() => {
    fetchHomeSummaryMock.mockResolvedValue(summary([card({})]))
  })

  afterEach(() => {
    fetchHomeSummaryMock.mockReset()
  })

  test('FR-001: saludo con nombre y organización, sin el panel provisional ni los botones del menú de usuario', async () => {
    await renderHome()

    expect(screen.getByRole('heading', { level: 2, name: /Hola, Laura/ })).toBeInTheDocument()
    expect(screen.getByText('Gestora del Norte S.A.S.')).toBeInTheDocument()
    expect(screen.queryByText(/panel provisional/i)).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Cambiar contraseña' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Cerrar sesión' })).not.toBeInTheDocument()
  })

  test('FR-001: sin persona ligada saluda con el usuario', async () => {
    currentUser = { ...currentUser, person: undefined }
    try {
      await renderHome()
      expect(screen.getByRole('heading', { level: 2, name: /Hola, s12-g-log/ })).toBeInTheDocument()
    } finally {
      currentUser = { ...currentUser, person: { first_name: 'Laura' } }
    }
  })

  test('FR-014: pide el resumen una sola vez al entrar', async () => {
    await renderHome()

    expect(fetchHomeSummaryMock).toHaveBeenCalledTimes(1)
  })

  test('FR-002/FR-005: agrupa por módulo, en el orden de la respuesta, con encabezado y color del módulo', async () => {
    fetchHomeSummaryMock.mockResolvedValue(
      summary([
        card({ key: 'branches_to_confirm', module: 'ORGANIZACION', label: 'Sedes por confirmar', count: 2, href: '/admin/branches/location-review' }),
        card({ key: 'routes_today', module: 'LOGISTICA', label: 'Recorridos de hoy', count: 3 }),
        card({ key: 'to_schedule', module: 'LOGISTICA', label: 'Por programar', count: 4, href: '/admin/collection-routes?date=2026-11-17&panel=pending' }),
      ])
    )

    await renderHome()

    const groups = screen.getAllByTestId('home-summary-group')
    expect(groups).toHaveLength(2)
    expect(within(groups[0]!).getByRole('heading', { level: 3, name: 'Organización' })).toBeInTheDocument()
    expect(within(groups[1]!).getByRole('heading', { level: 3, name: 'Logística' })).toBeInTheDocument()
    expect(within(groups[1]!).getAllByRole('link').map((link) => link.getAttribute('href'))).toEqual([
      '/admin/collection-routes?date=2026-11-17',
      '/admin/collection-routes?date=2026-11-17&panel=pending',
    ])
    expect(groups[1]!.getAttribute('style')).toContain('--sidebar-group-logistica')
    const routesCard = within(groups[1]!).getByRole('link', { name: /Recorridos de hoy/ })
    expect(within(routesCard).getByTestId('catalog-stat-card').getAttribute('style')).toContain('var(--sidebar-group-logistica-to)')
  })

  test('FR-002: cada tarjeta lleva el ícono del ítem del menú de su destino', async () => {
    await renderHome()

    const link = screen.getByRole('link', { name: /Recorridos de hoy/ })
    expect(link.querySelector('svg')).not.toBeNull()
  })

  test('FR-007: muestra el desglose bajo el número', async () => {
    fetchHomeSummaryMock.mockResolvedValue(
      summary([
        card({
          count: 3,
          breakdown: [
            { key: 'CONF', label: 'Confirmados', count: 2 },
            { key: 'EJEC', label: 'En ruta', count: 1 },
          ],
        }),
      ])
    )

    await renderHome()

    const link = screen.getByRole('link', { name: /Recorridos de hoy/ })
    expect(within(link).getByText('3')).toBeInTheDocument()
    // M1 (prueba en navegador): "Etiqueta: N", sin cambiar la etiqueta, para
    // no romper la concordancia ("39 aprobada").
    expect(within(link).getByText('Confirmados: 2 · En ruta: 1')).toBeInTheDocument()
  })

  test('FR-008: una tarjeta en cero se ve atenuada con "Al día"', async () => {
    fetchHomeSummaryMock.mockResolvedValue(summary([card({ count: 0 }), card({ key: 'to_schedule', label: 'Por programar', count: 2 })]))

    await renderHome()

    const zero = screen.getByRole('link', { name: /Recorridos de hoy/ })
    expect(within(zero).getByText('Al día')).toBeInTheDocument()
    expect(within(zero).getByTestId('catalog-stat-card')).toHaveClass('opacity-70')
    const pending = screen.getByRole('link', { name: /Por programar/ })
    expect(within(pending).queryByText('Al día')).not.toBeInTheDocument()
    expect(within(pending).getByTestId('catalog-stat-card')).not.toHaveClass('opacity-70')
  })

  // Aclaraciones 12 y 27: la tarjeta del conductor ("Mis recorridos") cuenta
  // también los En ruta de días anteriores; en cero dice "Sin recorridos
  // pendientes". La key puede ser `my_routes_today` o `my_routes`.
  test.each(['my_routes_today', 'my_routes'])('aclaración 27: "%s" en cero dice "Sin recorridos pendientes"', async (key) => {
    fetchHomeSummaryMock.mockResolvedValue(summary([card({ key, label: 'Mis recorridos', count: 0, href: '/admin/my-routes' })]))

    await renderHome()

    const link = screen.getByRole('link', { name: /Mis recorridos/ })
    expect(within(link).getByText('Sin recorridos pendientes')).toBeInTheDocument()
    expect(within(link).queryByText('Al día')).not.toBeInTheDocument()
    expect(within(link).getByTestId('catalog-stat-card')).toHaveClass('opacity-70')
  })

  // T028: con un solo recorrido En ruta hoy, el backend enlaza a ese recorrido.
  test.each([
    ['/admin/collection-routes/51', 2],
    ['/admin/my-routes', 2],
  ])('"Mis recorridos" enlaza a %s con el color de Logística e ícono', async (href, count) => {
    fetchHomeSummaryMock.mockResolvedValue(
      summary([card({ key: 'my_routes_today', label: 'Mis recorridos', count, href, breakdown: [{ key: 'EJEC', label: 'En ruta', count }] })])
    )

    await renderHome()

    const link = screen.getByRole('link', { name: /Mis recorridos/ })
    expect(link).toHaveAttribute('href', href)
    expect(link.querySelector('svg')).not.toBeNull()
    expect(within(link).getByTestId('catalog-stat-card').getAttribute('style')).toContain('var(--sidebar-group-logistica-to)')
    expect(within(link).getByText(`En ruta: ${count}`)).toBeInTheDocument()
  })

  test('FR-009: una tarjeta no disponible dice "No disponible" con "Reintentar", que vuelve a pedir el resumen', async () => {
    fetchHomeSummaryMock.mockResolvedValue(
      summary([card({ status: 'unavailable', count: null }), card({ key: 'to_schedule', label: 'Por programar', count: 2 })])
    )

    await renderHome()

    const group = screen.getByTestId('home-summary-group')
    expect(within(group).getByText('No disponible')).toBeInTheDocument()
    expect(within(screen.getByRole('link', { name: /Por programar/ })).getByText('2')).toBeInTheDocument()

    fetchHomeSummaryMock.mockResolvedValue(summary([card({ count: 5 })]))
    await act(async () => {
      fireEvent.click(within(group).getByRole('button', { name: /Reintentar/ }))
    })

    expect(fetchHomeSummaryMock).toHaveBeenCalledTimes(2)
    expect(fetchHomeSummaryMock).toHaveBeenLastCalledWith({ refresh: true })
    expect(within(screen.getByRole('link', { name: /Recorridos de hoy/ })).getByText('5')).toBeInTheDocument()
  })

  test('FR-011: el botón "Actualizar" vuelve a pedir el resumen', async () => {
    await renderHome()

    fetchHomeSummaryMock.mockResolvedValue(summary([card({ count: 9 })]))
    await act(async () => {
      fireEvent.click(screen.getByRole('button', { name: 'Actualizar' }))
    })

    expect(fetchHomeSummaryMock).toHaveBeenCalledTimes(2)
    // Aclaración 19: "Actualizar" recalcula sin la caché; al entrar, no.
    expect(fetchHomeSummaryMock.mock.calls[0]?.[0]?.refresh).toBeFalsy()
    expect(fetchHomeSummaryMock).toHaveBeenLastCalledWith({ refresh: true })
    expect(within(screen.getByRole('link', { name: /Recorridos de hoy/ })).getByText('9')).toBeInTheDocument()
  })

  test('si el resumen completo falla, lo dice y permite reintentar', async () => {
    fetchHomeSummaryMock.mockRejectedValue(new Error('Error inesperado (500).'))

    await renderHome()

    expect(screen.getByRole('alert')).toHaveTextContent('No se pudo cargar el resumen')
    fetchHomeSummaryMock.mockResolvedValue(summary([card({})]))
    await act(async () => {
      fireEvent.click(within(screen.getByRole('alert')).getByRole('button', { name: /Reintentar/ }))
    })
    expect(screen.getByRole('link', { name: /Recorridos de hoy/ })).toBeInTheDocument()
  })

  test('FR-010: sin tarjetas muestra accesos directos a los grupos visibles del menú', async () => {
    currentUser = {
      ...currentUser,
      permissions: ['wastes.read', 'transport_schedules.read'],
      organization_enabled_sidebar_modules: ['RESIDUOS', 'LOGISTICA'],
    }
    fetchHomeSummaryMock.mockResolvedValue(summary([]))
    try {
      await renderHome()

      expect(screen.queryByTestId('home-summary-group')).not.toBeInTheDocument()
      const shortcuts = screen.getByTestId('home-shortcuts')
      expect(within(shortcuts).getByRole('heading', { level: 3, name: 'Residuos' })).toBeInTheDocument()
      expect(within(shortcuts).getByRole('heading', { level: 3, name: 'Logística' })).toBeInTheDocument()
      expect(within(shortcuts).getByRole('link', { name: /Residuos/ })).toHaveAttribute('href', '/admin/wastes')
      expect(within(shortcuts).getByRole('link', { name: /Planificador/ })).toHaveAttribute('href', '/admin/collection-routes')
      expect(within(shortcuts).queryByRole('link', { name: /Vehículos/ })).not.toBeInTheDocument()
    } finally {
      currentUser = { ...currentUser, permissions: ['transport_schedules.read'], organization_enabled_sidebar_modules: ['LOGISTICA'] }
    }
  })

  test('FR-012: rejilla de 1 columna en celular, 2 en sm y 3–4 en pantallas anchas', async () => {
    await renderHome()

    const grid = screen.getByTestId('home-summary-grid')
    expect(grid).toHaveClass('grid-cols-1', 'sm:grid-cols-2', 'lg:grid-cols-3', '2xl:grid-cols-4')
  })

  // Spec 017 (FR-015, aclaraciones 1, 4, 7 y 11): el personal de EcoLink ve
  // solo las tarjetas de plataforma, en un grupo "Plataforma" con su color,
  // cada una con el ícono del ítem del menú al que lleva.
  test('FR-015: el staff ve las tarjetas de Plataforma con su color, ícono y destino', async () => {
    const tenantUser = currentUser
    currentUser = {
      id: 2,
      username: 'ecolink-staff',
      permissions: ['users.create', 'users.read', 'manifest_loads.read'],
      is_platform_staff: true,
      organization_enabled_sidebar_modules: [],
      person: { first_name: 'Ana' },
      organization: { id: 1, legal_name: 'EcoLink' },
    }
    fetchHomeSummaryMock.mockResolvedValue(
      summary([
        card({ key: 'invitation_requests', module: 'PLATAFORMA', label: 'Solicitudes de invitación', count: 1, href: '/admin/invitation-requests' }),
        card({ key: 'organizations_to_review', module: 'PLATAFORMA', label: 'Organizaciones por revisar', count: 0, href: '/admin/organizations?status=PRO&active=0' }),
        card({ key: 'retention_expired', module: 'PLATAFORMA', label: 'Manifiestos con conservación vencida', count: 4, href: '/admin/manifest-loads/retention-expired' }),
      ])
    )
    try {
      await renderHome()

      const groups = screen.getAllByTestId('home-summary-group')
      expect(groups).toHaveLength(1)
      const group = groups[0]!
      expect(within(group).getByRole('heading', { level: 3, name: 'Plataforma' })).toBeInTheDocument()
      expect(group.getAttribute('style')).toContain('--sidebar-group-plataforma')

      const links = within(group).getAllByRole('link')
      expect(links.map((link) => link.getAttribute('href'))).toEqual([
        '/admin/invitation-requests',
        '/admin/organizations?status=PRO&active=0',
        '/admin/manifest-loads/retention-expired',
      ])
      for (const link of links) {
        expect(within(link).getByTestId('catalog-stat-card').getAttribute('style')).toContain('var(--sidebar-group-plataforma-to)')
        expect(link.querySelector('svg')).not.toBeNull()
      }
      expect(within(links[1]!).getByText('Al día')).toBeInTheDocument()
      expect(within(links[2]!).getByText('4')).toBeInTheDocument()
    } finally {
      currentUser = tenantUser
    }
  })

  // Aclaración 19: "Actualizado a las …" es la hora en que el servidor calculó
  // el resumen (puede venir de la caché de 5 minutos), no la de la petición.
  test('"Actualizado a las" usa generated_at de la respuesta', async () => {
    fetchHomeSummaryMock.mockResolvedValue({ ...summary([card({})]), generated_at: '2026-11-17T09:41:00-05:00' })

    await renderHome()

    const expected = new Intl.DateTimeFormat('es-CO', { hour: 'numeric', minute: '2-digit', timeZone: 'America/Bogota' }).format(
      new Date('2026-11-17T09:41:00-05:00')
    )
    expect(screen.getByText(`Actualizado a las ${expected}`)).toBeInTheDocument()
  })

  // Aclaraciones 20 y 21 (T034): actualización automática cada 2 minutos con
  // la pestaña visible, y límite de "Actualizar".
  describe('actualización automática y límite (spec 017 T034)', () => {
    let visibility: DocumentVisibilityState = 'visible'

    function setVisibility(state: DocumentVisibilityState) {
      visibility = state
      document.dispatchEvent(new Event('visibilitychange'))
    }

    async function advance(ms: number) {
      await act(async () => {
        await vi.advanceTimersByTimeAsync(ms)
      })
    }

    beforeEach(() => {
      vi.useFakeTimers()
      visibility = 'visible'
      Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => visibility })
    })

    afterEach(() => {
      vi.useRealTimers()
    })

    test('con la pestaña visible vuelve a pedir cada 2 minutos, sin refresh', async () => {
      await renderHome()
      expect(fetchHomeSummaryMock).toHaveBeenCalledTimes(1)

      await advance(119_000)
      expect(fetchHomeSummaryMock).toHaveBeenCalledTimes(1)
      await advance(1_000)
      expect(fetchHomeSummaryMock).toHaveBeenCalledTimes(2)
      expect(fetchHomeSummaryMock.mock.calls[1]?.[0]?.refresh).toBeFalsy()
      await advance(120_000)
      expect(fetchHomeSummaryMock).toHaveBeenCalledTimes(3)
    })

    test('en segundo plano se detiene y al volver pide de inmediato si pasó el intervalo', async () => {
      await renderHome()
      await act(async () => setVisibility('hidden'))

      await advance(5 * 60_000)
      expect(fetchHomeSummaryMock).toHaveBeenCalledTimes(1)

      await act(async () => setVisibility('visible'))
      await advance(0)
      expect(fetchHomeSummaryMock).toHaveBeenCalledTimes(2)
    })

    test('al volver antes de que pase el intervalo espera lo que falta', async () => {
      await renderHome()
      await advance(30_000)
      await act(async () => setVisibility('hidden'))
      await advance(30_000)
      await act(async () => setVisibility('visible'))
      await advance(0)
      expect(fetchHomeSummaryMock).toHaveBeenCalledTimes(1)

      await advance(60_000)
      expect(fetchHomeSummaryMock).toHaveBeenCalledTimes(2)
    })

    test('no solapa peticiones: si la anterior sigue en curso, no pide otra', async () => {
      await renderHome()
      fetchHomeSummaryMock.mockReturnValue(new Promise(() => {}))

      await advance(120_000)
      expect(fetchHomeSummaryMock).toHaveBeenCalledTimes(2)
      await advance(10 * 60_000)
      expect(fetchHomeSummaryMock).toHaveBeenCalledTimes(2)
    })

    test('al desmontar deja de pedir', async () => {
      const { unmount } = render(<HomeScreen />)
      await act(async () => {})
      unmount()

      await advance(10 * 60_000)
      expect(fetchHomeSummaryMock).toHaveBeenCalledTimes(1)
    })

    // Hallazgo del /code-review (T036a): un sondeo exitoso limpia el error
    // anterior; con 0 tarjetas, además vuelven a verse los accesos directos.
    test('un sondeo exitoso limpia el error anterior y muestra los accesos directos', async () => {
      fetchHomeSummaryMock.mockRejectedValue(new Error('Error inesperado (500).'))
      await renderHome()
      expect(screen.getByRole('alert')).toBeInTheDocument()
      expect(screen.queryByTestId('home-shortcuts')).not.toBeInTheDocument()

      fetchHomeSummaryMock.mockResolvedValue(summary([]))
      await advance(120_000)

      expect(fetchHomeSummaryMock).toHaveBeenCalledTimes(2)
      expect(screen.queryByRole('alert')).not.toBeInTheDocument()
      expect(screen.getByTestId('home-shortcuts')).toBeInTheDocument()
    })

    test('un sondeo que falla no borra los números ni muestra error', async () => {
      await renderHome()
      fetchHomeSummaryMock.mockRejectedValue(new Error('Error inesperado (500).'))

      await advance(120_000)

      expect(fetchHomeSummaryMock).toHaveBeenCalledTimes(2)
      expect(screen.queryByRole('alert')).not.toBeInTheDocument()
      expect(screen.getByRole('link', { name: /Recorridos de hoy/ })).toBeInTheDocument()
    })

    test('429 en "Actualizar": cuenta regresiva en el botón, sin borrar los números', async () => {
      fetchHomeSummaryMock.mockResolvedValue(summary([card({ count: 3 }), card({ key: 'x', label: 'Otra', status: 'unavailable', count: null })]))
      await renderHome()

      fetchHomeSummaryMock.mockRejectedValue(new RateLimitError(37))
      await act(async () => {
        fireEvent.click(screen.getByRole('button', { name: 'Actualizar' }))
      })

      const button = screen.getByRole('button', { name: /Espera 37 s/ })
      expect(button).toBeDisabled()
      expect(within(screen.getByRole('link', { name: /Recorridos de hoy/ })).getByText('3')).toBeInTheDocument()
      expect(screen.queryByRole('alert')).not.toBeInTheDocument()
      expect(within(screen.getByTestId('home-summary-group')).getByRole('button', { name: /Reintentar/ })).toBeDisabled()

      await advance(37_000)
      expect(screen.getByRole('button', { name: 'Actualizar' })).toBeEnabled()
    })
  })
})
