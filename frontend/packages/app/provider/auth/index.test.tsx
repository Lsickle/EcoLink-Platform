import { render, screen, waitFor } from '@testing-library/react'
import { beforeEach, describe, expect, test, vi } from 'vitest'
import { AuthProvider, useRequireAuth } from './index'

const replaceMock = vi.fn()
const meMock = vi.fn()

vi.mock('solito/navigation', () => ({
  useRouter: () => ({ replace: replaceMock, push: vi.fn() }),
  usePathname: () => '/admin/collection-routes/51',
}))

vi.mock('../../features/auth/api', () => ({
  me: () => meMock(),
  logout: vi.fn(),
}))

function Probe({ permission }: { permission: string | string[] }) {
  const { isAuthorized } = useRequireAuth(permission)
  return <span>{isAuthorized ? 'autorizado' : 'no autorizado'}</span>
}

function renderProbe(permission: string | string[], permissions: string[]) {
  meMock.mockResolvedValue({ user: { id: 1, uuid: 'u', username: 'x', email: 'x@x.co', permissions } })
  render(
    <AuthProvider>
      <Probe permission={permission} />
    </AuthProvider>
  )
}

// Spec 014 (T056, US3): el editor del recorrido acepta cualquiera de dos permisos.
describe('useRequireAuth con varios permisos', () => {
  beforeEach(() => vi.clearAllMocks())

  test('basta con uno de la lista', async () => {
    renderProbe(['transport_schedules.read', 'transport_routes.read_assigned'], ['transport_routes.read_assigned'])
    expect(await screen.findByText('autorizado')).toBeInTheDocument()
    expect(replaceMock).not.toHaveBeenCalled()
  })

  test('sin ninguno de la lista redirige a /', async () => {
    renderProbe(['transport_schedules.read', 'transport_routes.read_assigned'], ['vehicles.read'])
    await waitFor(() => expect(replaceMock).toHaveBeenCalledWith('/'))
    expect(screen.getByText('no autorizado')).toBeInTheDocument()
  })

  test('un permiso suelto sigue funcionando igual', async () => {
    renderProbe('transport_schedules.read', ['transport_schedules.read'])
    expect(await screen.findByText('autorizado')).toBeInTheDocument()
  })
})
