import { render, screen } from '@testing-library/react'
import { beforeAll, describe, expect, test, vi } from 'vitest'
import { SidebarProvider } from '@/components/ui/sidebar'
import { PageTitleProvider, SetPageTitle } from './page-title'
import { SiteHeader } from './site-header'

let mockPathname = '/'
vi.mock('next/navigation', () => ({
  useRouter: () => ({ push: vi.fn() }),
  usePathname: () => mockPathname,
}))

// Spec 022 (T015): la campana solo con sesión (el provider del shell decide `enabled`).
let mockNotificationsEnabled = false
vi.mock('@/features/notifications/useNotificationSummary', () => ({
  useNotificationSummary: () => ({
    enabled: mockNotificationsEnabled,
    unreadCount: 2,
    latest: [],
    summary: null,
    refresh: vi.fn(),
  }),
}))

beforeAll(() => {
  window.matchMedia =
    window.matchMedia ??
    ((query: string) => ({
      matches: false,
      media: query,
      onchange: null,
      addListener: vi.fn(),
      removeListener: vi.fn(),
      addEventListener: vi.fn(),
      removeEventListener: vi.fn(),
      dispatchEvent: vi.fn(),
    }))
})

function renderHeader(pathname: string, title = 'Planificador de recorridos', { notifications = false } = {}) {
  mockPathname = pathname
  mockNotificationsEnabled = notifications
  return render(
    <PageTitleProvider>
      <SidebarProvider>
        <SetPageTitle title={title} />
        <SiteHeader />
      </SidebarProvider>
    </PageTitleProvider>
  )
}

// Color del módulo en el encabezado (pedido del usuario, 2026-11-17).
describe('SiteHeader', () => {
  test('muestra el módulo de la página con el color de su grupo', () => {
    renderHeader('/admin/collection-routes/7')
    expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent('Planificador de recorridos')
    const module = screen.getByTestId('page-module')
    expect(module).toHaveTextContent('Logística')
    expect(module.getAttribute('style')).toContain('--sidebar-group-logistica-to')
    expect(screen.getByTestId('page-module-accent').getAttribute('style')).toContain('--sidebar-group-logistica-from')
  })

  test('sin módulo (Inicio) el encabezado queda neutro', () => {
    renderHeader('/', 'Inicio')
    expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent('Inicio')
    expect(screen.queryByTestId('page-module')).toBeNull()
    expect(screen.queryByTestId('page-module-accent')).toBeNull()
  })

  test('sin sesión no muestra la campana', () => {
    renderHeader('/', 'Inicio')
    expect(screen.queryByRole('button', { name: /^Notificaciones/ })).toBeNull()
  })

  test('con sesión muestra la campana con el contador (spec 022 T015)', () => {
    renderHeader('/', 'Inicio', { notifications: true })
    expect(screen.getByRole('button', { name: 'Notificaciones, 2 sin leer' })).toHaveTextContent('2')
  })
})
