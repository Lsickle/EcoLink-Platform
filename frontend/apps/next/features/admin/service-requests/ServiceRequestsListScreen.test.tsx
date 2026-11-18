import { act, fireEvent, render, screen } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { ServiceRequestsListScreen } from './ServiceRequestsListScreen'

const fetchServiceRequestsMock = vi.fn()
const pushMock = vi.fn()
const replaceMock = vi.fn()

vi.mock('app/features/admin/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/api')>()
  return {
    ...actual,
    fetchServiceRequests: (...args: unknown[]) => fetchServiceRequestsMock(...args),
  }
})

vi.mock('next/navigation', () => ({
  useRouter: () => ({ push: pushMock, replace: replaceMock }),
}))

let currentUser: {
  id: number
  is_platform_staff: boolean
  permissions: string[]
  organization_business_roles?: string[]
} | null = {
  id: 1,
  is_platform_staff: false,
  permissions: ['service_requests.read'],
}

vi.mock('app/provider/auth', () => ({
  useAuth: () => ({ user: currentUser, isLoading: false, refresh: vi.fn(), logout: vi.fn() }),
  useRequireAuth: () => ({ isAuthorized: true, user: currentUser, isLoading: false }),
}))

const emptyPage = { data: [], current_page: 1, last_page: 1, total: 0, per_page: 15 }

function serviceRequestsPage(overrides: Partial<Record<string, unknown>> = {}) {
  return {
    ...emptyPage,
    data: [
      {
        id: 7,
        uuid: 'sr-7',
        organization_id: 1,
        counterparty_organization_id: 3,
        gestor_organization_id: 3,
        counterparty_organization: { id: 3, legal_name: 'EcoGestor SAS' },
        branch_id: 3,
        request_code: 'SR-1-ABCDEFGH',
        service_status_id: 1,
        requested_at: '2026-07-01T00:00:00Z',
        requested_collection_date: '2026-08-01',
        estimated_ready_date: null,
        scheduled_collection_date: null,
        estimated_total_weight: null,
        estimated_total_volume: null,
        measurement_unit_id: null,
        packaging_type: null,
        requires_lift_platform: false,
        requires_audit: false,
        requires_photo_record: false,
        requires_container_return: false,
        estimated_height: null,
        estimated_width: null,
        estimated_length: null,
        observations: null,
        request_source: 'PORTAL',
        priority: 'MEDIUM',
        requested_by: null,
        cancellation_reason_id: null,
        cancellation_details: null,
        cancelled_by: null,
        cancelled_at: null,
        is_exclusive_service: false,
        is_active: true,
        metadata: null,
        created_at: '2026-07-01T00:00:00Z',
        updated_at: '2026-07-01T00:00:00Z',
        organization: { id: 1, legal_name: 'Hospital San José' },
        branch: { id: 3, name: 'Sede Principal' },
        service_status: { id: 1, code: 'DRAFT', name: 'Borrador', sequence_order: 1, is_initial_status: true, is_terminal_status: false, is_system_status: true, blocks_editing: false },
      },
    ],
    total: 1,
    ...overrides,
  }
}

describe('ServiceRequestsListScreen', () => {
  beforeEach(() => {
    currentUser = { id: 1, is_platform_staff: false, permissions: ['service_requests.read'] }
    fetchServiceRequestsMock.mockResolvedValue(serviceRequestsPage())
  })

  afterEach(() => {
    fetchServiceRequestsMock.mockReset()
    pushMock.mockReset()
  })

  test('renders the request code, branch, date and status badge', async () => {
    render(<ServiceRequestsListScreen />)

    await screen.findByText('SR-1-ABCDEFGH')
    expect(screen.getByText('Sede Principal')).toBeInTheDocument()
    expect(screen.getByText('01/08/2026')).toBeInTheDocument()
    expect(screen.getByText('Borrador')).toBeInTheDocument()
  })

  test('does not show the "Organización" column for a tenant actor', async () => {
    render(<ServiceRequestsListScreen />)
    await screen.findByText('SR-1-ABCDEFGH')

    expect(screen.queryByText('Hospital San José')).not.toBeInTheDocument()
  })

  test('shows the "Organización" column for platform staff', async () => {
    currentUser = { id: 1, is_platform_staff: true, permissions: ['service_requests.read'] }
    render(<ServiceRequestsListScreen />)

    expect(await screen.findByText('Hospital San José')).toBeInTheDocument()
  })

  test('filters by status', async () => {
    render(<ServiceRequestsListScreen />)
    await screen.findByText('SR-1-ABCDEFGH')
    fetchServiceRequestsMock.mockClear()

    fireEvent.click(screen.getByRole('combobox', { name: 'Filtrar por estado' }))
    const option = await screen.findByRole('option', { name: 'Aprobada' })
    await act(async () => {
      fireEvent.pointerDown(option)
      fireEvent.click(option)
    })

    expect(fetchServiceRequestsMock).toHaveBeenCalledWith(expect.objectContaining({ status: 'APPROVED' }))
  })

  test('navigates to the detail page when a row is clicked', async () => {
    render(<ServiceRequestsListScreen />)
    await screen.findByText('SR-1-ABCDEFGH')

    fireEvent.click(screen.getByText('SR-1-ABCDEFGH'))

    expect(pushMock).toHaveBeenCalledWith('/admin/service-requests/7')
  })

  test('navigates to the wizard when "+ Nueva Solicitud" is clicked', async () => {
    render(<ServiceRequestsListScreen />)
    await screen.findByText('SR-1-ABCDEFGH')

    fireEvent.click(screen.getByRole('button', { name: '+ Nueva Solicitud' }))

    expect(pushMock).toHaveBeenCalledWith('/admin/service-requests/new')
  })

  test('shows an empty message when there are no results', async () => {
    fetchServiceRequestsMock.mockResolvedValue(emptyPage)
    render(<ServiceRequestsListScreen />)

    expect(await screen.findByText(/No hay Solicitudes de Cargue/i)).toBeInTheDocument()
  })

  // Destinatario en el listado (2026-08-18): antes había que entrar solicitud
  // por solicitud para saber a quién iba dirigida cada una.
  test('muestra el destinatario de cada solicitud', async () => {
    render(<ServiceRequestsListScreen />)

    await screen.findByText('SR-1-ABCDEFGH')
    expect(screen.getByRole('columnheader', { name: 'Destinatario' })).toBeInTheDocument()
    expect(screen.getByText('EcoGestor SAS')).toBeInTheDocument()
  })

  // Spec 011 (FR-026, FR-030): estado intermedio y servicio exclusivo.
  test('filtra por "Aprobada por el Subgestor"', async () => {
    render(<ServiceRequestsListScreen />)
    await screen.findByText('SR-1-ABCDEFGH')
    fetchServiceRequestsMock.mockClear()

    fireEvent.click(screen.getByRole('combobox', { name: 'Filtrar por estado' }))
    const option = await screen.findByRole('option', { name: 'Aprobada por el Subgestor' })
    await act(async () => {
      fireEvent.pointerDown(option)
      fireEvent.click(option)
    })

    expect(fetchServiceRequestsMock).toHaveBeenCalledWith(expect.objectContaining({ status: 'INTERMEDIARY_APPROVED' }))
  })

  test('muestra el estado intermedio y la insignia de servicio exclusivo', async () => {
    const page = serviceRequestsPage()
    page.data[0] = {
      ...page.data[0],
      is_exclusive_service: true,
      service_status: { id: 9, code: 'INTERMEDIARY_APPROVED', name: 'Aprobada por el Subgestor', sequence_order: 4, is_initial_status: false, is_terminal_status: false, is_system_status: true, blocks_editing: true },
    }
    fetchServiceRequestsMock.mockResolvedValue(page)
    render(<ServiceRequestsListScreen />)

    await screen.findByText('SR-1-ABCDEFGH')
    expect(screen.getByText('Aprobada por el Subgestor')).toBeInTheDocument()
    expect(screen.getByText('Servicio exclusivo')).toBeInTheDocument()
  })

  test('sin servicio exclusivo no muestra la insignia', async () => {
    render(<ServiceRequestsListScreen />)

    await screen.findByText('SR-1-ABCDEFGH')
    expect(screen.queryByText('Servicio exclusivo')).not.toBeInTheDocument()
  })

  // Decisión del usuario (2026-11-09): el Generador nunca ve
  // INTERMEDIARY_APPROVED (la API se lo devuelve como UNDER_REVIEW), así que
  // no se le ofrece ese filtro.
  async function openStatusFilter() {
    render(<ServiceRequestsListScreen />)
    await screen.findByText('SR-1-ABCDEFGH')
    fireEvent.click(screen.getByRole('combobox', { name: 'Filtrar por estado' }))
    await screen.findByRole('option', { name: 'Aprobada' })
  }

  test('una organización Generadora no ve el filtro "Aprobada por el Subgestor"', async () => {
    currentUser = { id: 1, is_platform_staff: false, permissions: ['service_requests.read'], organization_business_roles: ['GENERATOR'] }
    await openStatusFilter()

    expect(screen.queryByRole('option', { name: 'Aprobada por el Subgestor' })).not.toBeInTheDocument()
  })

  test('un Subgestor sí ve el filtro "Aprobada por el Subgestor"', async () => {
    currentUser = { id: 1, is_platform_staff: false, permissions: ['service_requests.read'], organization_business_roles: ['SUBGESTOR'] }
    await openStatusFilter()

    expect(screen.getByRole('option', { name: 'Aprobada por el Subgestor' })).toBeInTheDocument()
  })

  test('una organización Generadora y Gestora sí ve el filtro (como Gestor recibe la cadena)', async () => {
    currentUser = {
      id: 1,
      is_platform_staff: false,
      permissions: ['service_requests.read'],
      organization_business_roles: ['GENERATOR', 'GESTOR'],
    }
    await openStatusFilter()

    expect(screen.getByRole('option', { name: 'Aprobada por el Subgestor' })).toBeInTheDocument()
  })

  test('el personal de EcoLink sí ve el filtro', async () => {
    currentUser = { id: 1, is_platform_staff: true, permissions: ['service_requests.read'], organization_business_roles: [] }
    await openStatusFilter()

    expect(screen.getByRole('option', { name: 'Aprobada por el Subgestor' })).toBeInTheDocument()
  })

  // Spec 017 (T022, aclaración 6): la tarjeta de Inicio enlaza con
  // `?awaiting=me`; la lista abre filtrada con "Esperando mi decisión".
  describe('filtros desde la URL (spec 017 T022)', () => {
    test('un Gestor abre con awaiting=me y lo ve en el filtro', async () => {
      currentUser = { id: 1, is_platform_staff: false, permissions: ['service_requests.read'], organization_business_roles: ['GESTOR'] }
      render(<ServiceRequestsListScreen initialAwaiting="me" />)
      await screen.findByText('SR-1-ABCDEFGH')

      expect(fetchServiceRequestsMock).toHaveBeenCalledTimes(1)
      const params = fetchServiceRequestsMock.mock.calls[0]?.[0] as Record<string, unknown>
      expect(params).toMatchObject({ awaiting: 'me', page: 1 })
      expect(params.status ?? params.technicalStatus).toBeUndefined()
      expect(screen.getByRole('combobox', { name: 'Filtrar por estado' })).toHaveTextContent('Esperando mi decisión')
    })

    test('la opción "Esperando mi decisión" se ofrece al Subgestor y filtra al elegirla', async () => {
      currentUser = { id: 1, is_platform_staff: false, permissions: ['service_requests.read'], organization_business_roles: ['SUBGESTOR'] }
      render(<ServiceRequestsListScreen />)
      await screen.findByText('SR-1-ABCDEFGH')
      fetchServiceRequestsMock.mockClear()

      fireEvent.click(screen.getByRole('combobox', { name: 'Filtrar por estado' }))
      const option = await screen.findByRole('option', { name: 'Esperando mi decisión' })
      await act(async () => {
        fireEvent.pointerDown(option)
        fireEvent.click(option)
      })

      expect(fetchServiceRequestsMock).toHaveBeenCalledWith(expect.objectContaining({ awaiting: 'me' }))
    })

    test('el staff y un Generador puro no ven la opción, y awaiting=me de la URL no se aplica', async () => {
      for (const user of [
        { id: 1, is_platform_staff: true, permissions: ['service_requests.read'], organization_business_roles: [] },
        { id: 1, is_platform_staff: false, permissions: ['service_requests.read'], organization_business_roles: ['GENERATOR'] },
      ]) {
        currentUser = user
        fetchServiceRequestsMock.mockClear()
        const { unmount } = render(<ServiceRequestsListScreen initialAwaiting="me" />)
        await screen.findByText('SR-1-ABCDEFGH')

        expect((fetchServiceRequestsMock.mock.calls[0]?.[0] as Record<string, unknown>).awaiting).toBeUndefined()
        fireEvent.click(screen.getByRole('combobox', { name: 'Filtrar por estado' }))
        await screen.findAllByRole('option')
        expect(screen.queryByRole('option', { name: 'Esperando mi decisión' })).not.toBeInTheDocument()
        unmount()
      }
    })

    test('abre con el ?status= de la URL, aunque sea un código que la lista no conoce', async () => {
      render(<ServiceRequestsListScreen initialStatus="in_progress" />)
      await screen.findByText('SR-1-ABCDEFGH')

      expect(fetchServiceRequestsMock).toHaveBeenCalledTimes(1)
      expect(fetchServiceRequestsMock).toHaveBeenCalledWith(expect.objectContaining({ status: 'in_progress' }))
      expect(screen.getByRole('combobox', { name: 'Filtrar por estado' })).toHaveTextContent('En curso')
    })
  })

  // Spec 017 (aclaraciones 14–15): "Cargues/Descargues en curso" de Inicio
  // enlazan con `?status=in_progress&own=1`; la lista lo muestra como filtro.
  describe('solo las propias desde la URL (spec 017)', () => {
    test('abre con en curso y solo las mías, y lo muestra', async () => {
      currentUser = { id: 1, is_platform_staff: false, permissions: ['service_requests.read'], organization_business_roles: ['GENERATOR'] }
      render(<ServiceRequestsListScreen initialStatus="in_progress" initialOwn />)
      await screen.findByText('SR-1-ABCDEFGH')

      expect(fetchServiceRequestsMock).toHaveBeenCalledTimes(1)
      expect(fetchServiceRequestsMock).toHaveBeenCalledWith(expect.objectContaining({ status: 'in_progress', own: true, page: 1 }))
      expect(screen.getByRole('combobox', { name: 'Filtrar por estado' })).toHaveTextContent('En curso')
      expect(screen.getByText('Solo las mías')).toBeInTheDocument()
    })

    test('"Quitar filtro" vuelve a pedir sin own, conserva el estado y limpia la URL', async () => {
      currentUser = { id: 1, is_platform_staff: false, permissions: ['service_requests.read'], organization_business_roles: ['GENERATOR'] }
      render(<ServiceRequestsListScreen initialStatus="in_progress" initialOwn />)
      await screen.findByText('SR-1-ABCDEFGH')

      await act(async () => {
        fireEvent.click(screen.getByRole('button', { name: 'Quitar filtro "Solo las mías"' }))
      })

      const last = fetchServiceRequestsMock.mock.calls.at(-1)?.[0] as Record<string, unknown>
      expect(last).toMatchObject({ status: 'in_progress' })
      expect(last.own).toBeUndefined()
      expect(replaceMock).toHaveBeenCalledWith('/admin/service-requests?status=in_progress')
      expect(screen.queryByText('Solo las mías')).not.toBeInTheDocument()
    })

    test('sin el parámetro no filtra por propias', async () => {
      render(<ServiceRequestsListScreen />)
      await screen.findByText('SR-1-ABCDEFGH')

      expect((fetchServiceRequestsMock.mock.calls[0]?.[0] as Record<string, unknown>).own).toBeUndefined()
      expect(screen.queryByText('Solo las mías')).not.toBeInTheDocument()
    })
  })
})
