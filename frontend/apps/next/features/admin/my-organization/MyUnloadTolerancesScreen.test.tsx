import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import { beforeEach, describe, expect, test, vi } from 'vitest'
import { MyUnloadTolerancesScreen } from './MyUnloadTolerancesScreen'

const fetchMyMock = vi.fn()
const setToleranceMock = vi.fn()

vi.mock('app/features/admin/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/api')>()
  return {
    ...actual,
    fetchMyUnloadTolerances: (...args: unknown[]) => fetchMyMock(...args),
    setOrganizationUnloadTolerance: (...args: unknown[]) => setToleranceMock(...args),
  }
})

const requireAuthMock = vi.fn()
vi.mock('app/provider/auth', () => ({
  useRequireAuth: (...args: unknown[]) => {
    requireAuthMock(...args)
    return {
      isAuthorized: true,
      isLoading: false,
      user: { id: 1, is_platform_staff: false, tenant_organization_id: 7, permissions: ['organizations.update_unload_tolerance'] },
    }
  },
}))

const row = (overrides: Record<string, unknown> = {}) => ({
  business_role_id: 4,
  code: 'GESTOR',
  name: 'Gestor',
  unload_tolerance_percent: '2.50',
  can_edit: true,
  ...overrides,
})

// Spec 015 (US5, FR-009, contracts §3 GET /my-organization/unload-tolerances):
// el ADMINISTRADOR del gestor o Subgestor ve y, con `can_edit`, edita la suya.
describe('MyUnloadTolerancesScreen', () => {
  beforeEach(() => vi.clearAllMocks())

  test('exige el permiso y edita con el PUT de su organización', async () => {
    fetchMyMock.mockResolvedValue([row()])
    setToleranceMock.mockResolvedValue({ unload_tolerance_percent: '3.00' })
    render(<MyUnloadTolerancesScreen />)
    expect(requireAuthMock).toHaveBeenCalledWith('organizations.update_unload_tolerance')
    const input = await screen.findByLabelText('Tolerancia de descargue del Gestor (%)')
    expect(input).toHaveValue('2,5')
    fireEvent.change(input, { target: { value: '3' } })
    fireEvent.click(screen.getByRole('button', { name: 'Guardar tolerancia del Gestor' }))
    await waitFor(() => expect(setToleranceMock).toHaveBeenCalledWith(7, 4, 3))
    expect(await screen.findByText('Tolerancia guardada: 3 %.')).toBeInTheDocument()
  })

  test('sin can_edit la muestra de solo lectura y explica quién la cambia', async () => {
    fetchMyMock.mockResolvedValue([row({ can_edit: false, unload_tolerance_percent: '1.25' }), row({ business_role_id: 9, code: 'SUBGESTOR', name: 'Subgestor', unload_tolerance_percent: null, can_edit: false })])
    render(<MyUnloadTolerancesScreen />)
    expect(await screen.findByText('1,25 %')).toBeInTheDocument()
    expect(screen.getByText('Sin configurar (se aplica 0 %)')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /Guardar/ })).not.toBeInTheDocument()
    expect(screen.getAllByText(/Solo el personal de EcoLink puede cambiarla/)).toHaveLength(2)
  })

  test('sin roles con tolerancia lo explica', async () => {
    fetchMyMock.mockResolvedValue([])
    render(<MyUnloadTolerancesScreen />)
    expect(await screen.findByText('Su organización no tiene un rol de Gestor o Subgestor con tolerancia de descargue.')).toBeInTheDocument()
  })

  test('error al cargar se muestra', async () => {
    fetchMyMock.mockRejectedValue(new Error('No tiene permiso para consultar la tolerancia de descargue.'))
    render(<MyUnloadTolerancesScreen />)
    expect(await screen.findByRole('alert')).toHaveTextContent('No tiene permiso para consultar la tolerancia de descargue.')
  })
})
