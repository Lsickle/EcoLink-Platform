import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import { afterEach, describe, expect, test, vi } from 'vitest'
import { StorageBranchesScreen } from './StorageBranchesScreen'

const fetchBranchesMock = vi.fn()
const useRequireAuthMock = vi.fn()

vi.mock('app/features/admin/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/api')>()
  return { ...actual, fetchBranches: (...args: unknown[]) => fetchBranchesMock(...args) }
})

vi.mock('app/provider/auth', () => ({
  useRequireAuth: (permission?: string) => useRequireAuthMock(permission),
}))

// El buscador real consulta la API; aquí basta con elegir una organización.
vi.mock('../OrganizationSearchSelect', () => ({
  OrganizationSearchSelect: ({ onSelect }: { onSelect: (result: unknown) => void }) => (
    <div>
      <button type="button" onClick={() => onSelect({ id: 5, legal_name: 'Gestora Andina', tax_id: '1', business_roles: [{ id: 1, code: 'GESTOR' }] })}>
        Elegir Gestora Andina
      </button>
      <button type="button" onClick={() => onSelect({ id: 6, legal_name: 'Generadora', tax_id: '2', business_roles: [{ id: 2, code: 'GENERATOR' }] })}>
        Elegir Generadora
      </button>
    </div>
  ),
}))

function auth(user: Record<string, unknown>) {
  useRequireAuthMock.mockReturnValue({ user: { id: 1, permissions: ['storage_areas.read'], ...user }, isLoading: false, isAuthorized: true })
}

const page = (data: unknown[]) => ({ data, current_page: 1, last_page: 1, total: data.length, per_page: 100, kpis: {} })
const branch = (id: number, name: string, isActive = true) => ({ id, name, code: `S-${id}`, is_active: isActive, organization: { id: 5, legal_name: 'Gestora Andina' }, municipality: { id: 1, name: 'Mosquera' } })

describe('StorageBranchesScreen (spec 026 FR-013)', () => {
  afterEach(() => vi.clearAllMocks())

  test('spec 026 FR-013 lista las sedes de la organización con enlace a su editor', async () => {
    auth({ is_platform_staff: false, organization_business_roles: ['GESTOR'] })
    fetchBranchesMock.mockResolvedValue(page([branch(10, 'Planta Mosquera'), branch(11, 'Bodega Funza', false)]))

    render(<StorageBranchesScreen />)

    expect(await screen.findByRole('link', { name: 'Planta Mosquera' })).toHaveAttribute('href', '/admin/branches/10/storage')
    expect(screen.getByRole('link', { name: 'Bodega Funza' })).toHaveAttribute('href', '/admin/branches/11/storage')
    expect(screen.getByText('Inactiva')).toBeInTheDocument()
    expect(useRequireAuthMock).toHaveBeenCalledWith('storage_areas.read')
    expect(fetchBranchesMock).toHaveBeenCalledWith(expect.objectContaining({ page: 1, perPage: 100 }))
  })

  test('spec 026 FR-013 una organización que no es gestora ni subgestora no tiene áreas', async () => {
    auth({ is_platform_staff: false, organization_business_roles: ['GENERATOR'] })

    render(<StorageBranchesScreen />)

    expect(await screen.findByText(/Tu organización no es gestora ni subgestora/)).toBeInTheDocument()
    expect(fetchBranchesMock).not.toHaveBeenCalled()
  })

  test('spec 026 FR-012 el staff elige una organización gestora o subgestora y ve sus sedes', async () => {
    auth({ is_platform_staff: true, organization_business_roles: [] })
    fetchBranchesMock.mockResolvedValue(page([branch(10, 'Planta Mosquera')]))

    render(<StorageBranchesScreen />)
    expect(fetchBranchesMock).not.toHaveBeenCalled()

    fireEvent.click(screen.getByRole('button', { name: 'Elegir Generadora' }))
    expect(await screen.findByText(/La organización elegida no es gestora ni subgestora/)).toBeInTheDocument()
    expect(fetchBranchesMock).not.toHaveBeenCalled()

    fireEvent.click(screen.getByRole('button', { name: 'Elegir Gestora Andina' }))
    await waitFor(() => expect(fetchBranchesMock).toHaveBeenCalledWith(expect.objectContaining({ organizationId: 5, page: 1, perPage: 100 })))
    expect(await screen.findByRole('link', { name: 'Planta Mosquera' })).toHaveAttribute('href', '/admin/branches/10/storage')
  })

  test('spec 027 FR-016 en modo inventario cada sede enlaza a su inventario', async () => {
    auth({ is_platform_staff: false, organization_business_roles: ['SUBGESTOR'] })
    fetchBranchesMock.mockResolvedValue(page([branch(10, 'Planta Mosquera')]))

    render(<StorageBranchesScreen target="inventory" />)

    expect(await screen.findByRole('link', { name: 'Planta Mosquera' })).toHaveAttribute('href', '/admin/branches/10/storage-inventory')
    expect(screen.getByText('Inventario de almacenamiento por sede')).toBeInTheDocument()
  })
})
