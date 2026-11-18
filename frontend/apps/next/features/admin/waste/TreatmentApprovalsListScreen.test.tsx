import { act, fireEvent, render, screen, within } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { TreatmentApprovalsListScreen } from './TreatmentApprovalsListScreen'

const fetchTreatmentApprovalsMock = vi.fn()
const pushMock = vi.fn()
const replaceMock = vi.fn()

vi.mock('app/features/admin/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/api')>()
  return {
    ...actual,
    fetchTreatmentApprovals: (...args: unknown[]) => fetchTreatmentApprovalsMock(...args),
  }
})

vi.mock('next/navigation', () => ({
  useRouter: () => ({ push: pushMock, replace: replaceMock }),
}))

let currentUser: { id: number; is_platform_staff: boolean; permissions: string[]; organization_business_roles?: string[] } | null = {
  id: 1,
  is_platform_staff: false,
  permissions: ['treatment_approvals.read'],
}

vi.mock('app/provider/auth', () => ({
  useAuth: () => ({ user: currentUser, isLoading: false, refresh: vi.fn(), logout: vi.fn() }),
  useRequireAuth: () => ({ isAuthorized: true, user: currentUser, isLoading: false }),
}))

const emptyPage = { data: [], current_page: 1, last_page: 1, total: 0, per_page: 15 }

function approvalsPage(overrides: Partial<Record<string, unknown>> = {}) {
  return {
    ...emptyPage,
    data: [
      {
        id: 5,
        uuid: 'ta-5',
        organization_id: 2,
        waste_id: 20,
        branch_treatment_id: 10,
        version: 1,
        commercial_status: 'QUOTED',
        technical_status: 'APPROVED',
        unit_price: '150.00',
        currency: 'COP',
        billing_unit: 'KG',
        is_active: true,
        created_at: '2026-07-01T00:00:00Z',
        updated_at: '2026-07-01T00:00:00Z',
        organization: { id: 2, legal_name: 'EcoGestor SAS' },
        waste: {
          id: 20,
          name: 'Aceite Lubricante Usado',
          code: 'RES-0001',
          organization_id: 1,
          organization: { id: 1, legal_name: 'Immetal SAS' },
        },
        branch_treatment: { id: 10, operational_name: 'Horno 1', branch_id: 7, treatment_id: 3 },
      },
    ],
    total: 1,
    ...overrides,
  }
}

describe('TreatmentApprovalsListScreen', () => {
  beforeEach(() => {
    currentUser = { id: 1, is_platform_staff: false, permissions: ['treatment_approvals.read'] }
    fetchTreatmentApprovalsMock.mockResolvedValue(approvalsPage())
  })

  afterEach(() => {
    fetchTreatmentApprovalsMock.mockReset()
    pushMock.mockReset()
  })

  // Cadena Generador -> Subgestor -> Gestor (confirmado por stakeholders reales, 2026-08-09)
  test('shows "Remitido por: {Subgestor}" instead of the Generador when forwarded_by_organization is present', async () => {
    fetchTreatmentApprovalsMock.mockResolvedValue(
      approvalsPage({
        data: [
          {
            id: 6,
            uuid: 'ta-6',
            organization_id: 2,
            waste_id: 21,
            branch_treatment_id: 10,
            version: 1,
            commercial_status: 'DRAFT',
            technical_status: 'PENDING',
            unit_price: null,
            currency: 'COP',
            billing_unit: 'KG',
            is_active: true,
            created_at: '2026-08-09T00:00:00Z',
            updated_at: '2026-08-09T00:00:00Z',
            organization: { id: 2, legal_name: 'EcoGestor SAS' },
            waste: { id: 21, name: 'Residuo Reenviado', code: null, organization_id: 1, organization: null },
            branch_treatment: { id: 10, operational_name: 'Horno 1', branch_id: 7, treatment_id: 3 },
            forwarded_by_organization_id: 5,
            forwarded_by_organization: { id: 5, legal_name: 'LogVerde SAS' },
          },
        ],
        total: 1,
      })
    )

    render(<TreatmentApprovalsListScreen />)

    await screen.findByText('Residuo Reenviado')
    expect(screen.getByText(/Remitido por: LogVerde SAS/)).toBeInTheDocument()
    expect(screen.queryByText('Immetal SAS')).not.toBeInTheDocument()
  })

  test('renders the Residuo/Tratamiento/Estado Técnico/Estado Comercial/Precio columns', async () => {
    render(<TreatmentApprovalsListScreen />)

    await screen.findByText('Aceite Lubricante Usado')
    expect(screen.getByText('EcoGestor SAS')).toBeInTheDocument()
    expect(screen.getByText('Immetal SAS')).toBeInTheDocument()
    expect(screen.getByText('Horno 1')).toBeInTheDocument()
    expect(screen.getByText('Aprobado')).toBeInTheDocument()
    expect(screen.getByText('Cotizado')).toBeInTheDocument()
    expect(screen.getByText('150.00 COP/KG')).toBeInTheDocument()
  })

  test('filters by technical status', async () => {
    render(<TreatmentApprovalsListScreen />)
    await screen.findByText('Aceite Lubricante Usado')
    fetchTreatmentApprovalsMock.mockClear()

    fireEvent.click(screen.getByRole('combobox', { name: 'Filtrar por estado técnico' }))
    const option = await screen.findByRole('option', { name: 'Aprobado' })
    await act(async () => {
      fireEvent.pointerDown(option)
      fireEvent.click(option)
    })

    expect(fetchTreatmentApprovalsMock).toHaveBeenCalledWith(expect.objectContaining({ technicalStatus: 'APPROVED' }))
  })

  test('navigates to the detail page when a row is clicked', async () => {
    render(<TreatmentApprovalsListScreen />)
    await screen.findByText('Aceite Lubricante Usado')

    fireEvent.click(screen.getByText('Aceite Lubricante Usado'))

    expect(pushMock).toHaveBeenCalledWith('/admin/treatment-approvals/5')
  })

  test('shows an empty message when there are no results', async () => {
    fetchTreatmentApprovalsMock.mockResolvedValue(emptyPage)
    render(<TreatmentApprovalsListScreen />)

    expect(await screen.findByText(/No hay evaluaciones de residuos/i)).toBeInTheDocument()
  })

  test('does not render a "Crear" button (requests are created only from the waste detail)', async () => {
    render(<TreatmentApprovalsListScreen />)
    await screen.findByText('Aceite Lubricante Usado')

    expect(screen.queryByRole('button', { name: /crear/i })).not.toBeInTheDocument()
  })

  // Spec 008, US5 / FR-012: técnica y comercial por perspectiva. El Subgestor
  // (y EcoLink) reciben además los intermediary_* y ven las dos de cada eje.
  describe('spec 008 -- evaluación técnica y comercial por perspectiva', () => {
    function rowOf(name: string) {
      return screen.getByText(name).closest('tr') as HTMLElement
    }

    function cellOf(row: HTMLElement, header: string) {
      const headers = screen.getAllByRole('columnheader').map((h) => h.textContent)
      return within(row).getAllByRole('cell')[headers.indexOf(header)]
    }

    test('las columnas se llaman "Evaluación técnica" y "Evaluación comercial"', async () => {
      render(<TreatmentApprovalsListScreen />)
      await screen.findByText('Aceite Lubricante Usado')

      expect(screen.getByRole('columnheader', { name: 'Evaluación técnica' })).toBeInTheDocument()
      expect(screen.getByRole('columnheader', { name: 'Evaluación comercial' })).toBeInTheDocument()
    })

    test('para el Subgestor muestra la del Gestor y la suya en cada eje', async () => {
      const page = approvalsPage()
      fetchTreatmentApprovalsMock.mockResolvedValue({
        ...page,
        data: [
          {
            ...page.data[0],
            technical_status: 'APPROVED',
            commercial_status: 'NEGOTIATING',
            forwarded_by_organization_id: 9,
            forwarded_by_organization: { id: 9, legal_name: 'LogVerde SAS' },
            intermediary_technical_status: 'PENDING',
            intermediary_commercial_status: 'APPROVED',
            intermediary_unit_price: '180.00',
            intermediary_currency: 'COP',
            intermediary_billing_unit: 'KG',
          },
        ],
      })

      render(<TreatmentApprovalsListScreen />)
      await screen.findByText('Aceite Lubricante Usado')
      const row = rowOf('Aceite Lubricante Usado')

      const technical = cellOf(row, 'Evaluación técnica')
      expect(within(technical).getByText('Gestor').parentElement).toHaveTextContent('Aprobado')
      expect(within(technical).getByText('Subgestor').parentElement).toHaveTextContent('Pendiente')

      const commercial = cellOf(row, 'Evaluación comercial')
      expect(within(commercial).getByText('Gestor').parentElement).toHaveTextContent('En Negociación')
      expect(within(commercial).getByText('Subgestor').parentElement).toHaveTextContent('Aprobado')

      expect(cellOf(row, 'Precio')).toHaveTextContent('Subgestor: 180.00 COP/KG')
    })

    test('sin datos del Subgestor no rotula Gestor/Subgestor', async () => {
      render(<TreatmentApprovalsListScreen />)
      await screen.findByText('Aceite Lubricante Usado')
      const row = rowOf('Aceite Lubricante Usado')

      expect(cellOf(row, 'Evaluación técnica')).toHaveTextContent(/^Aprobado$/)
      expect(cellOf(row, 'Evaluación comercial')).toHaveTextContent(/^Cotizado$/)
    })

    test('con technical_stage INTERMEDIARY muestra "En evaluación del Subgestor"', async () => {
      const page = approvalsPage()
      fetchTreatmentApprovalsMock.mockResolvedValue({
        ...page,
        data: [{ ...page.data[0], technical_status: 'PENDING', technical_stage: 'INTERMEDIARY' }],
      })

      render(<TreatmentApprovalsListScreen />)
      await screen.findByText('Aceite Lubricante Usado')

      expect(cellOf(rowOf('Aceite Lubricante Usado'), 'Evaluación técnica')).toHaveTextContent('En evaluación del Subgestor')
    })
  })

  // Decisión del usuario (2026-11-06): el Generador ve aquí las evaluaciones de
  // sus residuos, enmascaradas como en el detalle (organización = contraparte,
  // nunca el Gestor de una cadena). Cada fila trae `viewer_perspective`.
  describe('perspectiva del dueño del residuo (viewer_perspective)', () => {
    function rowOf(name: string) {
      return screen.getByText(name).closest('tr') as HTMLElement
    }

    function cellOf(row: HTMLElement, header: string) {
      const headers = screen.getAllByRole('columnheader').map((h) => h.textContent)
      const index = headers.indexOf(header)
      expect(index).toBeGreaterThanOrEqual(0)
      return within(row).getAllByRole('cell')[index]
    }

    // Fila tal como la recibe el Generador: sin branch_treatment ni
    // organization_id, con `treatment` y la contraparte en `organization`.
    function ownerRow(overrides: Partial<Record<string, unknown>> = {}) {
      const row: Record<string, unknown> = {
        ...approvalsPage().data[0],
        id: 8,
        viewer_perspective: 'OWNER',
        waste: { id: 30, name: 'Lodos Propios', code: 'RES-0030', organization_id: 1, organization: { id: 1, legal_name: 'Immetal SAS' } },
        treatment: { id: 3, name: 'Incineración' },
        can_evaluate_technical: false,
        can_evaluate_commercial: false,
        ...overrides,
      }
      delete row.branch_treatment
      delete row.branch_treatment_id
      delete row.organization_id
      return row
    }

    test('OWNER directa: la columna muestra quién evalúa, no la propia organización', async () => {
      fetchTreatmentApprovalsMock.mockResolvedValue({ ...emptyPage, data: [ownerRow()], total: 1 })
      render(<TreatmentApprovalsListScreen />)
      await screen.findByText('Lodos Propios')
      const row = rowOf('Lodos Propios')

      expect(cellOf(row, 'Contraparte')).toHaveTextContent('Evaluado por: EcoGestor SAS')
      expect(row).not.toHaveTextContent('Immetal SAS')
      expect(cellOf(row, 'Tratamiento')).toHaveTextContent(/^Incineración$/)
      expect(row).not.toHaveTextContent(/undefined|null|#/)

      fireEvent.click(screen.getByText('Lodos Propios'))
      expect(pushMock).toHaveBeenCalledWith('/admin/treatment-approvals/8')
    })

    test('OWNER de cadena: muestra al Subgestor y "En evaluación del Subgestor"', async () => {
      fetchTreatmentApprovalsMock.mockResolvedValue({
        ...emptyPage,
        data: [
          ownerRow({
            organization: { id: 9, legal_name: 'LogVerde SAS' },
            technical_status: 'PENDING',
            technical_stage: 'INTERMEDIARY',
            commercial_status: 'NEGOTIATING',
          }),
        ],
        total: 1,
      })
      render(<TreatmentApprovalsListScreen />)
      await screen.findByText('Lodos Propios')
      const row = rowOf('Lodos Propios')

      expect(cellOf(row, 'Contraparte')).toHaveTextContent('Evaluado por: LogVerde SAS')
      expect(row).not.toHaveTextContent('EcoGestor SAS')
      expect(cellOf(row, 'Evaluación técnica')).toHaveTextContent('En evaluación del Subgestor')
      expect(cellOf(row, 'Evaluación comercial')).toHaveTextContent('En Negociación')
    })

    test('GESTOR sin cambios: "Organización Generadora" con el nombre del Generador', async () => {
      const page = approvalsPage()
      fetchTreatmentApprovalsMock.mockResolvedValue({ ...page, data: [{ ...page.data[0], viewer_perspective: 'GESTOR' }] })
      render(<TreatmentApprovalsListScreen />)
      await screen.findByText('Aceite Lubricante Usado')
      const row = rowOf('Aceite Lubricante Usado')

      expect(screen.queryByRole('columnheader', { name: 'Contraparte' })).not.toBeInTheDocument()
      expect(cellOf(row, 'Organización Generadora')).toHaveTextContent(/^Immetal SAS$/)
      expect(cellOf(row, 'Tratamiento')).toHaveTextContent('Horno 1')
      expect(cellOf(row, 'Tratamiento')).toHaveTextContent('EcoGestor SAS')
    })

    test('página mixta: cada fila rotula su contraparte', async () => {
      const page = approvalsPage()
      fetchTreatmentApprovalsMock.mockResolvedValue({
        ...emptyPage,
        data: [{ ...page.data[0], viewer_perspective: 'GESTOR' }, ownerRow()],
        total: 2,
      })
      render(<TreatmentApprovalsListScreen />)
      await screen.findByText('Lodos Propios')

      expect(cellOf(rowOf('Aceite Lubricante Usado'), 'Contraparte')).toHaveTextContent('Generador: Immetal SAS')
      expect(cellOf(rowOf('Lodos Propios'), 'Contraparte')).toHaveTextContent('Evaluado por: EcoGestor SAS')
    })
  })

  // Spec 017 (T022, aclaración 6): la tarjeta de Inicio enlaza con
  // `?awaiting=me`; la lista abre filtrada con "Esperando mi decisión".
  describe('filtros desde la URL (spec 017 T022)', () => {
    test('un Gestor abre con awaiting=me y lo ve en el filtro', async () => {
      currentUser = { id: 1, is_platform_staff: false, permissions: ['treatment_approvals.read'], organization_business_roles: ['GESTOR'] }
      render(<TreatmentApprovalsListScreen initialAwaiting="me" />)
      await screen.findByText('Aceite Lubricante Usado')

      expect(fetchTreatmentApprovalsMock).toHaveBeenCalledTimes(1)
      const params = fetchTreatmentApprovalsMock.mock.calls[0]?.[0] as Record<string, unknown>
      expect(params).toMatchObject({ awaiting: 'me', page: 1 })
      expect(params.status ?? params.technicalStatus).toBeUndefined()
      expect(screen.getByRole('combobox', { name: 'Filtrar por estado técnico' })).toHaveTextContent('Esperando mi decisión')
    })

    test('la opción "Esperando mi decisión" se ofrece al Subgestor y filtra al elegirla', async () => {
      currentUser = { id: 1, is_platform_staff: false, permissions: ['treatment_approvals.read'], organization_business_roles: ['SUBGESTOR'] }
      render(<TreatmentApprovalsListScreen />)
      await screen.findByText('Aceite Lubricante Usado')
      fetchTreatmentApprovalsMock.mockClear()

      fireEvent.click(screen.getByRole('combobox', { name: 'Filtrar por estado técnico' }))
      const option = await screen.findByRole('option', { name: 'Esperando mi decisión' })
      await act(async () => {
        fireEvent.pointerDown(option)
        fireEvent.click(option)
      })

      expect(fetchTreatmentApprovalsMock).toHaveBeenCalledWith(expect.objectContaining({ awaiting: 'me' }))
    })

    test('el staff y un Generador puro no ven la opción, y awaiting=me de la URL no se aplica', async () => {
      for (const user of [
        { id: 1, is_platform_staff: true, permissions: ['treatment_approvals.read'], organization_business_roles: [] },
        { id: 1, is_platform_staff: false, permissions: ['treatment_approvals.read'], organization_business_roles: ['GENERATOR'] },
      ]) {
        currentUser = user
        fetchTreatmentApprovalsMock.mockClear()
        const { unmount } = render(<TreatmentApprovalsListScreen initialAwaiting="me" />)
        await screen.findByText('Aceite Lubricante Usado')

        expect((fetchTreatmentApprovalsMock.mock.calls[0]?.[0] as Record<string, unknown>).awaiting).toBeUndefined()
        fireEvent.click(screen.getByRole('combobox', { name: 'Filtrar por estado técnico' }))
        await screen.findAllByRole('option')
        expect(screen.queryByRole('option', { name: 'Esperando mi decisión' })).not.toBeInTheDocument()
        unmount()
      }
    })
  })

  // Spec 017 (`evaluations_waiting`): la tarjeta del Generador enlaza con
  // `?technical_status=PENDING&perspective=owner`.
  describe('evaluaciones de mis residuos desde la URL (spec 017)', () => {
    test('abre con el estado técnico y solo mis residuos, y lo muestra', async () => {
      currentUser = { id: 1, is_platform_staff: false, permissions: ['treatment_approvals.read'], organization_business_roles: ['GENERATOR'] }
      render(<TreatmentApprovalsListScreen initialTechnicalStatus="PENDING" initialPerspective="owner" />)
      await screen.findByText('Aceite Lubricante Usado')

      expect(fetchTreatmentApprovalsMock).toHaveBeenCalledTimes(1)
      expect(fetchTreatmentApprovalsMock).toHaveBeenCalledWith(
        expect.objectContaining({ technicalStatus: 'PENDING', perspective: 'owner', page: 1 })
      )
      expect(screen.getByText('Solo mis residuos')).toBeInTheDocument()
    })

    test('acepta un estado técnico que la lista no conoce', async () => {
      render(<TreatmentApprovalsListScreen initialTechnicalStatus="TECH_UNDER_REVIEW" />)
      await screen.findByText('Aceite Lubricante Usado')

      expect(fetchTreatmentApprovalsMock).toHaveBeenCalledWith(expect.objectContaining({ technicalStatus: 'TECH_UNDER_REVIEW' }))
      expect(screen.getByRole('combobox', { name: 'Filtrar por estado técnico' })).toHaveTextContent('TECH_UNDER_REVIEW')
    })

    // Hallazgo del /code-review (T036a): quitar "Solo mis residuos" conserva
    // "Esperando mi decisión" en la URL.
    test('"Quitar filtro" conserva awaiting=me en la URL', async () => {
      currentUser = { id: 1, is_platform_staff: false, permissions: ['treatment_approvals.read'], organization_business_roles: ['GENERATOR', 'GESTOR'] }
      render(<TreatmentApprovalsListScreen initialAwaiting="me" initialPerspective="owner" />)
      await screen.findByText('Aceite Lubricante Usado')

      await act(async () => {
        fireEvent.click(screen.getByRole('button', { name: 'Quitar filtro "Solo mis residuos"' }))
      })

      expect(replaceMock).toHaveBeenCalledWith('/admin/treatment-approvals?awaiting=me')
      expect(fetchTreatmentApprovalsMock.mock.calls.at(-1)?.[0]).toMatchObject({ awaiting: 'me' })
    })

    test('"Quitar filtro" vuelve a pedir sin perspective y limpia la URL conservando el estado técnico', async () => {
      render(<TreatmentApprovalsListScreen initialTechnicalStatus="PENDING" initialPerspective="owner" />)
      await screen.findByText('Aceite Lubricante Usado')

      await act(async () => {
        fireEvent.click(screen.getByRole('button', { name: 'Quitar filtro "Solo mis residuos"' }))
      })

      const last = fetchTreatmentApprovalsMock.mock.calls.at(-1)?.[0] as Record<string, unknown>
      expect(last).toMatchObject({ technicalStatus: 'PENDING' })
      expect(last.perspective).toBeUndefined()
      expect(replaceMock).toHaveBeenCalledWith('/admin/treatment-approvals?technical_status=PENDING')
    })
  })
})
