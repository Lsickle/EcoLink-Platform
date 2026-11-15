import { act, fireEvent, render, screen } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { UnloadRequestsListScreen } from './UnloadRequestsListScreen'

const fetchUnloadRequestsMock = vi.fn()
const pushMock = vi.fn()

vi.mock('app/features/admin/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/api')>()
  return {
    ...actual,
    fetchUnloadRequests: (...args: unknown[]) => fetchUnloadRequestsMock(...args),
  }
})

vi.mock('next/navigation', () => ({
  useRouter: () => ({ push: pushMock }),
}))

let currentUser: { id: number; is_platform_staff: boolean; permissions: string[]; tenant_organization_id?: number } | null = {
  id: 1,
  is_platform_staff: false,
  permissions: ['unload_requests.read'],
}

vi.mock('app/provider/auth', () => ({
  useAuth: () => ({ user: currentUser, isLoading: false, refresh: vi.fn(), logout: vi.fn() }),
  useRequireAuth: () => ({ isAuthorized: true, user: currentUser, isLoading: false }),
}))

const emptyPage = { data: [], current_page: 1, last_page: 1, total: 0, per_page: 15 }

function unloadRequestsPage(overrides: Partial<Record<string, unknown>> = {}) {
  return {
    ...emptyPage,
    data: [
      {
        id: 12,
        uuid: 'unl-12',
        tenant_organization_id: 1,
        request_number: 'SOL-1-ABCDEFGH',
        receiving_branch_id: 3,
        manifest_load_id: null,
        transport_schedule_id: 9,
        origin_branch_id: 2,
        carrier_organization_id: 1,
        vehicle_id: 5,
        transport_personnel_id: 6,
        service_modality: 'COLLECTION',
        estimated_arrival_at: null,
        priority: 'MEDIUM',
        rejection_reason: null,
        transport_discrepancy_notes: null,
        is_active: true,
        created_at: '2026-07-20T00:00:00Z',
        updated_at: '2026-07-20T00:00:00Z',
        unload_request_status: { id: 2, code: 'SUBMITTED', name: 'Enviada', sort_order: 2, is_initial: false, is_final: false, is_active: true },
        receiving_branch: { id: 3, name: 'Planta Norte', organization_id: 2 },
        carrier_organization: { id: 1, legal_name: 'Transportes ABC S.A.S.' },
        transport_schedule: { id: 9, schedule_number: 'PRG-1-ABCDEFGH' },
        target_organization_id: 2,
        target_organization: { id: 2, legal_name: 'EcoGestor SAS' },
      },
    ],
    total: 1,
    ...overrides,
  }
}

describe('UnloadRequestsListScreen', () => {
  beforeEach(() => {
    currentUser = { id: 1, is_platform_staff: false, permissions: ['unload_requests.read'] }
    fetchUnloadRequestsMock.mockResolvedValue(unloadRequestsPage())
  })

  afterEach(() => {
    fetchUnloadRequestsMock.mockReset()
    pushMock.mockReset()
  })

  test('renders the request number, receiving branch, carrier and status badge', async () => {
    render(<UnloadRequestsListScreen />)

    await screen.findByText('SOL-1-ABCDEFGH')
    expect(screen.getByText('Planta Norte')).toBeInTheDocument()
    expect(screen.getByText('Transportes ABC S.A.S.')).toBeInTheDocument()
    expect(screen.getByText('PRG-1-ABCDEFGH')).toBeInTheDocument()
    expect(screen.getByText('Enviada')).toBeInTheDocument()
  })

  test('filters by status', async () => {
    render(<UnloadRequestsListScreen />)
    await screen.findByText('SOL-1-ABCDEFGH')
    fetchUnloadRequestsMock.mockClear()

    fireEvent.click(screen.getByRole('combobox', { name: 'Filtrar por estado' }))
    const option = await screen.findByRole('option', { name: 'Aprobada' })
    await act(async () => {
      fireEvent.pointerDown(option)
      fireEvent.click(option)
    })

    expect(fetchUnloadRequestsMock).toHaveBeenCalledWith(expect.objectContaining({ status: 'APPROVED' }))
  })

  test('navigates to the detail page when a row is clicked', async () => {
    render(<UnloadRequestsListScreen />)
    await screen.findByText('SOL-1-ABCDEFGH')

    fireEvent.click(screen.getByText('SOL-1-ABCDEFGH'))

    expect(pushMock).toHaveBeenCalledWith('/admin/unload-requests/12')
  })

  // Spec 009, US1 (T028).
  test('shows the "Destinatario" column with the target organization', async () => {
    render(<UnloadRequestsListScreen />)
    await screen.findByText('SOL-1-ABCDEFGH')

    expect(screen.getByRole('columnheader', { name: 'Destinatario' })).toBeInTheDocument()
    expect(screen.getByText('EcoGestor SAS')).toBeInTheDocument()
  })

  test('hides "Nueva solicitud de descargue" without unload_requests.create', async () => {
    render(<UnloadRequestsListScreen />)
    await screen.findByText('SOL-1-ABCDEFGH')

    expect(screen.queryByRole('button', { name: 'Nueva solicitud de descargue' })).not.toBeInTheDocument()
  })

  test('shows "Nueva solicitud de descargue" with unload_requests.create and navigates to the form', async () => {
    currentUser = { id: 1, is_platform_staff: false, permissions: ['unload_requests.read', 'unload_requests.create'] }
    render(<UnloadRequestsListScreen />)
    await screen.findByText('SOL-1-ABCDEFGH')

    fireEvent.click(screen.getByRole('button', { name: 'Nueva solicitud de descargue' }))

    expect(pushMock).toHaveBeenCalledWith('/admin/unload-requests/new')
  })

  test('the status filter includes "Pendiente del Gestor"', async () => {
    render(<UnloadRequestsListScreen />)
    await screen.findByText('SOL-1-ABCDEFGH')
    fetchUnloadRequestsMock.mockClear()

    fireEvent.click(screen.getByRole('combobox', { name: 'Filtrar por estado' }))
    const option = await screen.findByRole('option', { name: 'Pendiente del Gestor' })
    await act(async () => {
      fireEvent.pointerDown(option)
      fireEvent.click(option)
    })

    expect(fetchUnloadRequestsMock).toHaveBeenCalledWith(expect.objectContaining({ status: 'INTERMEDIARY_APPROVED' }))
  })

  test('shows an empty message when there are no results', async () => {
    fetchUnloadRequestsMock.mockResolvedValue(emptyPage)
    render(<UnloadRequestsListScreen />)

    expect(await screen.findByText(/No hay solicitudes de descargue/i)).toBeInTheDocument()
  })

  // Spec 012 (D5, T089): estado nuevo "Cancelada".
  test('el filtro de estado incluye "Cancelada" y la fila muestra su etiqueta', async () => {
    const page = unloadRequestsPage()
    page.data[0] = { ...page.data[0]!, unload_request_status: { id: 9, code: 'CANCELLED', name: 'Cancelada', sort_order: 9, is_initial: false, is_final: true, is_active: true } }
    fetchUnloadRequestsMock.mockResolvedValue(page)
    render(<UnloadRequestsListScreen />)
    await screen.findByText('SOL-1-ABCDEFGH')
    expect(screen.getByText('Cancelada')).toBeInTheDocument()
    fetchUnloadRequestsMock.mockClear()
    fetchUnloadRequestsMock.mockResolvedValue(page)

    fireEvent.click(screen.getByRole('combobox', { name: 'Filtrar por estado' }))
    const option = await screen.findByRole('option', { name: 'Cancelada' })
    await act(async () => {
      fireEvent.pointerDown(option)
      fireEvent.click(option)
    })
    expect(fetchUnloadRequestsMock).toHaveBeenCalledWith(expect.objectContaining({ status: 'CANCELLED' }))
  })

  // Spec 015 (T028a, aclaración 11): estados del gestor externo.
  test('el filtro incluye los estados del gestor externo y la fila muestra su nombre', async () => {
    const page = unloadRequestsPage()
    page.data[0] = {
      ...page.data[0]!,
      unload_request_status: { id: 10, code: 'EXTERNAL', name: 'Gestor externo, sin aprobación en EcoLink', sort_order: 7, is_initial: false, is_final: false, is_active: true },
    }
    fetchUnloadRequestsMock.mockResolvedValue(page)
    render(<UnloadRequestsListScreen />)
    expect(await screen.findByText('Gestor externo, sin aprobación en EcoLink')).toBeInTheDocument()
    fetchUnloadRequestsMock.mockClear()
    fetchUnloadRequestsMock.mockResolvedValue(page)

    fireEvent.click(screen.getByRole('combobox', { name: 'Filtrar por estado' }))
    expect(await screen.findByRole('option', { name: 'Gestor externo' })).toBeInTheDocument()
    const option = await screen.findByRole('option', { name: 'Cerrada con comprobante del gestor externo' })
    await act(async () => {
      fireEvent.pointerDown(option)
      fireEvent.click(option)
    })
    expect(fetchUnloadRequestsMock).toHaveBeenCalledWith(expect.objectContaining({ status: 'EXTERNAL_CLOSED' }))
  })

  // Spec 015 T038b (aclaración 17): estado final "Recibida" de la UR de una planta de EcoLink.
  test('el filtro incluye "Recibida" y la fila muestra su nombre', async () => {
    const page = unloadRequestsPage()
    page.data[0] = {
      ...page.data[0]!,
      unload_request_status: { id: 11, code: 'RECEIVED', name: 'Recibida', sort_order: 9, is_initial: false, is_final: true, is_active: true },
    }
    fetchUnloadRequestsMock.mockResolvedValue(page)
    render(<UnloadRequestsListScreen />)
    const badge = await screen.findByText('Recibida')
    expect(badge).toHaveAttribute('data-variant', 'default')
    fetchUnloadRequestsMock.mockClear()
    fetchUnloadRequestsMock.mockResolvedValue(page)

    fireEvent.click(screen.getByRole('combobox', { name: 'Filtrar por estado' }))
    const option = await screen.findByRole('option', { name: 'Recibida' })
    await act(async () => {
      fireEvent.pointerDown(option)
      fireEvent.click(option)
    })
    expect(fetchUnloadRequestsMock).toHaveBeenCalledWith(expect.objectContaining({ status: 'RECEIVED' }))
  })
})
