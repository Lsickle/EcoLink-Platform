import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { beforeEach, describe, expect, test, vi } from 'vitest'
import { LocationReviewScreen } from './LocationReviewScreen'

// Spec 012b (US6-2, FR-006 opción B, P10, T113): "Sedes por confirmar".

const fetchReviewMock = vi.fn()
const fetchDepartmentsMock = vi.fn()
const fetchMunicipalitiesMock = vi.fn()
const panelMock = vi.fn()

vi.mock('app/features/admin/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/api')>()
  return {
    ...actual,
    fetchBranchLocationReview: (...args: unknown[]) => fetchReviewMock(...args),
    fetchDepartments: (...args: unknown[]) => fetchDepartmentsMock(...args),
    fetchMunicipalities: (...args: unknown[]) => fetchMunicipalitiesMock(...args),
  }
})

vi.mock('next/navigation', () => ({ useRouter: () => ({ push: vi.fn(), replace: vi.fn() }) }))

vi.mock('./BranchGeolocationPanel', () => ({
  BranchGeolocationPanel: (props: { branchId: number; onConfirmed?: () => void }) => {
    panelMock(props)
    return (
      <button type="button" onClick={() => props.onConfirmed?.()}>
        {`confirmar en el panel ${props.branchId}`}
      </button>
    )
  },
}))

vi.mock('./BatchProgress', () => ({
  BatchProgress: (props: { allOrganizations?: boolean }) => <div data-testid="batch-progress">{props.allOrganizations ? 'todas' : 'propia'}</div>,
}))

let authReady = true
let currentUser: { id: number; is_platform_staff: boolean; tenant_organization_id: number | null; permissions: string[] } = {
  id: 1,
  is_platform_staff: false,
  tenant_organization_id: 31,
  permissions: ['branches.read', 'branches.update', 'transport_schedules.update', 'geography.read'],
}

vi.mock('app/provider/auth', () => ({
  useAuth: () => ({ user: currentUser, isLoading: false }),
  useRequireAuth: () => (authReady ? { isAuthorized: true, user: currentUser, isLoading: false } : { isAuthorized: false, user: null, isLoading: true }),
}))

function row(overrides: Record<string, unknown> = {}) {
  return {
    id: 140,
    name: 'Sede Calle 80',
    address: 'Cl 80 # 70-15',
    municipality: { id: 1, name: 'Bogotá D.C.' },
    organization: { id: 77, legal_name: 'Clínica Norte' },
    location: { status: 'PENDING', latitude: null, longitude: null },
    suggested: { latitude: 4.69, longitude: -74.08, status: 'FOUND', suggested_at: '2026-11-11T14:00:00Z' },
    pending_requests_count: 2,
    can_confirm: true,
    blocked_reason: null,
    location_version: 4,
    ...overrides,
  }
}

const facets = {
  departments: [
    { id: 5, name: 'Antioquia' },
    { id: 11, name: 'Bogotá D.C.' },
  ],
  municipalities: [
    { id: 1, name: 'Bogotá D.C.', department_id: 11 },
    { id: 2, name: 'Medellín', department_id: 5 },
    { id: 615, name: 'Rionegro', department_id: 5 },
  ],
}

function page(data: unknown[], counts = { NONE: 12, PENDING: 49, CONFIRMED: 210 }) {
  return { data, meta: { current_page: 1, last_page: 1, total: data.length }, counts, facets }
}

// Base UI Select en jsdom: pointerDown + click para confirmar la opción (mismo patrón que PendingCollectionsPanel.test.tsx).
async function pick(option: HTMLElement) {
  await act(async () => {
    fireEvent.pointerDown(option)
    fireEvent.click(option)
  })
}

const paginated = (data: unknown[]) => ({ data, current_page: 1, last_page: 1, total: data.length, per_page: 100 })

describe('LocationReviewScreen', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    authReady = true
    currentUser = {
      id: 1,
      is_platform_staff: false,
      tenant_organization_id: 31,
      permissions: ['branches.read', 'branches.update', 'transport_schedules.update', 'geography.read'],
    }
    fetchReviewMock.mockResolvedValue(page([row()]))
    fetchDepartmentsMock.mockResolvedValue(paginated([{ id: 11, name: 'Bogotá D.C.', country_id: 1 }]))
    fetchMunicipalitiesMock.mockResolvedValue(paginated([{ id: 1, name: 'Bogotá D.C.', department_id: 11 }]))
  })

  test('pestañas "Propias" y "Clientes" según permisos; por defecto pide NONE y PENDING', async () => {
    render(<LocationReviewScreen />)
    expect(await screen.findByRole('tab', { name: 'Propias' })).toBeInTheDocument()
    expect(screen.getByRole('tab', { name: 'Clientes' })).toBeInTheDocument()
    await waitFor(() => expect(fetchReviewMock).toHaveBeenCalledWith(expect.objectContaining({ scope: 'own', status: ['NONE', 'PENDING'] })))
    fireEvent.click(screen.getByRole('tab', { name: 'Clientes' }))
    await waitFor(() => expect(fetchReviewMock).toHaveBeenLastCalledWith(expect.objectContaining({ scope: 'schedulable' })))
    expect(await screen.findByText('Clínica Norte')).toBeInTheDocument()
  })

  // Hallazgo navegador 012b (C): la pestaña inicial se fijaba antes de cargar los
  // permisos y el ADMINISTRADOR de un Generador quedaba en "Clientes" (vacía).
  test('la pestaña inicial se decide cuando cargan los permisos: "Propias" con branches.read', async () => {
    authReady = false
    const { rerender } = render(<LocationReviewScreen />)
    expect(fetchReviewMock).not.toHaveBeenCalled()
    authReady = true
    rerender(<LocationReviewScreen />)
    expect(await screen.findByRole('tab', { name: 'Propias' })).toHaveAttribute('aria-selected', 'true')
    await waitFor(() => expect(fetchReviewMock).toHaveBeenCalled())
    for (const call of fetchReviewMock.mock.calls) expect(call[0]).toEqual(expect.objectContaining({ scope: 'own' }))
  })

  test('LOGÍSTICA solo ve "Clientes" y no lanza lotes', async () => {
    currentUser = { ...currentUser, permissions: ['transport_schedules.update'] }
    render(<LocationReviewScreen />)
    expect(await screen.findByRole('tab', { name: 'Clientes' })).toBeInTheDocument()
    expect(screen.queryByRole('tab', { name: 'Propias' })).not.toBeInTheDocument()
    expect(screen.queryByTestId('batch-progress')).not.toBeInTheDocument()
    await waitFor(() => expect(fetchReviewMock).toHaveBeenCalledWith(expect.objectContaining({ scope: 'schedulable' })))
  })

  test('"Sugerir ubicaciones" para ADMINISTRADOR (su organización) y staff (todas)', async () => {
    const { unmount } = render(<LocationReviewScreen />)
    expect(await screen.findByTestId('batch-progress')).toHaveTextContent('propia')
    unmount()
    currentUser = { ...currentUser, is_platform_staff: true, tenant_organization_id: null, permissions: ['branches.read'] }
    render(<LocationReviewScreen />)
    expect(await screen.findByTestId('batch-progress')).toHaveTextContent('todas')
  })

  test('conteos por estado', async () => {
    render(<LocationReviewScreen />)
    expect(await screen.findByText('Sin ubicación: 12')).toBeInTheDocument()
    expect(screen.getByText('Por confirmar: 49')).toBeInTheDocument()
    expect(screen.getByText('Confirmadas: 210')).toBeInTheDocument()
  })

  test('filtros: estado y búsqueda; los Select cargan opciones', async () => {
    render(<LocationReviewScreen />)
    await screen.findByText('Sede Calle 80')
    fireEvent.click(screen.getByRole('combobox', { name: 'Estado de la ubicación' }))
    const options = await screen.findAllByRole('option')
    expect(options.map((option) => option.textContent?.trim())).toEqual(['Sin ubicación y por confirmar', 'Sin ubicación', 'Por confirmar', 'Confirmadas'])
    await pick(screen.getByRole('option', { name: 'Confirmadas' }))
    await waitFor(() => expect(fetchReviewMock).toHaveBeenLastCalledWith(expect.objectContaining({ status: ['CONFIRMED'] })))

    fireEvent.change(screen.getByLabelText('Buscar sede'), { target: { value: 'Calle' } })
    await waitFor(() => expect(fetchReviewMock).toHaveBeenLastCalledWith(expect.objectContaining({ search: 'Calle' })))
  })

  // Hallazgo web 2026-11-10: las opciones salen de `facets` de la respuesta
  // (LOGÍSTICA no tiene `geography.read`); no se pide el catálogo.
  test('departamento y municipio con las opciones de facets, en cascada, sin pedir la geografía', async () => {
    render(<LocationReviewScreen />)
    await screen.findByText('Sede Calle 80')
    fireEvent.click(screen.getByRole('combobox', { name: 'Departamento' }))
    const departments = await screen.findAllByRole('option')
    expect(departments.map((option) => option.textContent?.trim())).toEqual(['Todos', 'Antioquia', 'Bogotá D.C.'])
    await pick(screen.getByRole('option', { name: 'Antioquia' }))
    await waitFor(() => expect(fetchReviewMock).toHaveBeenLastCalledWith(expect.objectContaining({ departmentId: '5' })))

    fireEvent.click(screen.getByRole('combobox', { name: 'Municipio' }))
    const municipalities = await screen.findAllByRole('option')
    expect(municipalities.map((option) => option.textContent?.trim())).toEqual(['Todos', 'Medellín', 'Rionegro'])
    await pick(screen.getByRole('option', { name: 'Rionegro' }))
    await waitFor(() => expect(fetchReviewMock).toHaveBeenLastCalledWith(expect.objectContaining({ departmentId: '5', municipalityId: '615' })))
    expect(fetchDepartmentsMock).not.toHaveBeenCalled()
    expect(fetchMunicipalitiesMock).not.toHaveBeenCalled()
  })

  test('LOGÍSTICA (sin geography.read) también filtra por departamento con facets', async () => {
    currentUser = { ...currentUser, permissions: ['transport_schedules.update'] }
    render(<LocationReviewScreen />)
    await screen.findByText('Sede Calle 80')
    fireEvent.click(screen.getByRole('combobox', { name: 'Departamento' }))
    await pick(await screen.findByRole('option', { name: 'Bogotá D.C.' }))
    await waitFor(() => expect(fetchReviewMock).toHaveBeenLastCalledWith(expect.objectContaining({ scope: 'schedulable', departmentId: '11' })))
    expect(fetchDepartmentsMock).not.toHaveBeenCalled()
  })

  test('sin facets en la respuesta no se muestran los filtros de departamento y municipio', async () => {
    fetchReviewMock.mockResolvedValue({ ...page([row()]), facets: undefined })
    render(<LocationReviewScreen />)
    await screen.findByText('Sede Calle 80')
    expect(screen.queryByRole('combobox', { name: 'Departamento' })).not.toBeInTheDocument()
  })

  test('confirmar o corregir una a una con el panel; al confirmar recarga', async () => {
    render(<LocationReviewScreen />)
    fireEvent.click(await screen.findByRole('button', { name: 'Confirmar o corregir Sede Calle 80' }))
    const dialog = await screen.findByRole('dialog')
    fireEvent.click(within(dialog).getByRole('button', { name: 'confirmar en el panel 140' }))
    await waitFor(() => expect(fetchReviewMock.mock.calls.length).toBeGreaterThanOrEqual(2))
  })

  test('confirmada por la dueña: sin acción para la programadora', async () => {
    fetchReviewMock.mockResolvedValue(page([row({ can_confirm: false, blocked_reason: 'LOCATION_CONFIRMED_BY_OWNER', location: { status: 'CONFIRMED', latitude: 4.6, longitude: -74 } })]))
    render(<LocationReviewScreen />)
    expect(await screen.findByText('La confirmó la dueña')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /Confirmar o corregir/ })).not.toBeInTheDocument()
  })

  // Spec 017 (aclaración 25): las dos tarjetas de Inicio abren su pestaña con
  // `?scope=own` / `?scope=schedulable`.
  describe('pestaña desde la URL (spec 017)', () => {
    test('initialScope="schedulable" abre "Clientes" y pide solo ese alcance', async () => {
      render(<LocationReviewScreen initialScope="schedulable" />)

      expect(await screen.findByRole('tab', { name: 'Clientes' })).toHaveAttribute('aria-selected', 'true')
      await waitFor(() => expect(fetchReviewMock).toHaveBeenCalled())
      for (const call of fetchReviewMock.mock.calls) expect(call[0]).toEqual(expect.objectContaining({ scope: 'schedulable' }))
    })

    test('initialScope="own" abre "Propias"', async () => {
      render(<LocationReviewScreen initialScope="own" />)

      expect(await screen.findByRole('tab', { name: 'Propias' })).toHaveAttribute('aria-selected', 'true')
    })

    test('una pestaña que el usuario no tiene no se impone: sin transport_schedules.update queda en "Propias"', async () => {
      currentUser = { ...currentUser, permissions: ['branches.read', 'geography.read'] }
      render(<LocationReviewScreen initialScope="schedulable" />)

      expect(await screen.findByRole('tab', { name: 'Propias' })).toHaveAttribute('aria-selected', 'true')
      expect(screen.queryByRole('tab', { name: 'Clientes' })).not.toBeInTheDocument()
    })
  })
})
