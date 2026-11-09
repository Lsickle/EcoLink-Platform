import { act, fireEvent, render, screen, within } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { ApiValidationError } from 'app/features/admin/api'
import { ServiceRequestWizard } from './ServiceRequestWizard'

const fetchBranchesMock = vi.fn()
const fetchMeasurementUnitsMock = vi.fn()
const fetchPhysicalStatesMock = vi.fn()
const fetchPackagingTypesMock = vi.fn()
const fetchServiceRequestCounterpartiesMock = vi.fn()
const fetchEligibleWastesForCounterpartyMock = vi.fn()
const createServiceRequestMock = vi.fn()
const updateServiceRequestMock = vi.fn()
const submitServiceRequestMock = vi.fn()
const searchOrganizationsMock = vi.fn()
const fetchOrganizationMock = vi.fn()
const pushMock = vi.fn()

vi.mock('app/features/admin/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/api')>()
  return {
    ...actual,
    fetchBranches: (...args: unknown[]) => fetchBranchesMock(...args),
    fetchMeasurementUnits: (...args: unknown[]) => fetchMeasurementUnitsMock(...args),
    fetchPhysicalStates: (...args: unknown[]) => fetchPhysicalStatesMock(...args),
    fetchPackagingTypes: (...args: unknown[]) => fetchPackagingTypesMock(...args),
    fetchServiceRequestCounterparties: (...args: unknown[]) => fetchServiceRequestCounterpartiesMock(...args),
    fetchEligibleWastesForCounterparty: (...args: unknown[]) => fetchEligibleWastesForCounterpartyMock(...args),
    createServiceRequest: (...args: unknown[]) => createServiceRequestMock(...args),
    updateServiceRequest: (...args: unknown[]) => updateServiceRequestMock(...args),
    submitServiceRequest: (...args: unknown[]) => submitServiceRequestMock(...args),
    searchOrganizations: (...args: unknown[]) => searchOrganizationsMock(...args),
    fetchOrganization: (...args: unknown[]) => fetchOrganizationMock(...args),
  }
})

vi.mock('next/navigation', () => ({
  useRouter: () => ({ push: pushMock }),
}))

let currentUser: {
  id: number
  is_platform_staff: boolean
  permissions: string[]
  tenant_organization_id: number
  organization_timezone?: string | null
} | null = {
  id: 1,
  is_platform_staff: false,
  permissions: ['service_requests.create', 'service_requests.update'],
  tenant_organization_id: 1,
}

vi.mock('app/provider/auth', () => ({
  useAuth: () => ({ user: currentUser, isLoading: false, refresh: vi.fn(), logout: vi.fn() }),
  useRequireAuth: () => ({ isAuthorized: true, user: currentUser, isLoading: false }),
}))

const emptyPage = { data: [], current_page: 1, last_page: 1, total: 0, per_page: 15 }

function waste(overrides: Partial<Record<string, unknown>> = {}) {
  return {
    id: 20,
    uuid: 'w-20',
    organization_id: 1,
    branch_id: null,
    waste_category_id: 1,
    code: 'RSI-001',
    name: 'Aceite Lubricante Usado',
    description: null,
    status: 'CLS',
    waste_danger: null,
    waste_type_id: 1,
    is_template: false,
    is_preapproved: false,
    preapproved_by_organization_id: null,
    requires_characterization: false,
    requires_sds: false,
    physical_state_id: null,
    measurement_unit_id: 1,
    average_weight: null,
    generation_frequency_id: null,
    requires_special_transport: false,
    requires_special_ppe: false,
    operational_status_id: 1,
    quantity: null,
    generation_date: null,
    internal_reference: null,
    operational_notes: null,
    is_active: true,
    created_at: '',
    updated_at: '',
    created_by: null,
    updated_by: null,
    waste_category: { id: 1, code: 'INDUSTRIAL', name: 'Industrial' },
    ...overrides,
  }
}

function viableApproval(overrides: Partial<Record<string, unknown>> = {}) {
  return {
    id: 100,
    uuid: 'ta-100',
    tenant_organization_id: null,
    organization_id: 2,
    waste_id: 20,
    branch_treatment_id: 10,
    version: 1,
    commercial_status: 'APPROVED',
    technical_status: 'APPROVED',
    unit_price: '150.00',
    currency: 'COP',
    billing_unit: 'KG',
    minimum_quantity: null,
    maximum_quantity: null,
    requires_lab_analysis: false,
    requires_sds: false,
    restrictions: null,
    commercial_notes: null,
    technical_notes: null,
    technical_approved_at: null,
    technical_approved_by: null,
    commercial_approved_at: null,
    commercial_approved_by: null,
    valid_from: null,
    valid_until: null,
    is_active: true,
    metadata: null,
    created_at: '',
    updated_at: '',
    organization: { id: 2, legal_name: 'EcoGestor SAS' },
    branch_treatment: {
      id: 10,
      operational_name: 'Horno 1',
      branch_id: 7,
      treatment_id: 3,
      max_capacity: null,
      capacity_unit: 'KG',
      treatment: { id: 3, name: 'Coprocesamiento' },
      branch: { id: 7, name: 'Planta Norte' },
    },
    ...overrides,
  }
}

// Residuo elegible tal como lo devuelve `GET /service-requests/eligible-wastes`
// (2026-08-18): ya viene acotado a la contraparte y con la atribución resuelta
// por el backend.
function eligibleWaste(overrides: Partial<Record<string, unknown>> = {}) {
  return {
    waste: { id: 20, name: 'Aceite Lubricante Usado', code: 'RSI-001', waste_category: { id: 1, name: 'Aceites' } },
    approvals: [
      { id: 100, gestor_organization_id: 3, gestor_name: 'EcoGestor SAS', treatment_name: 'Coprocesamiento' },
    ],
    ...overrides,
  }
}

async function elegirDestinatario() {
  await screen.findByRole('heading', { name: 'Paso 1 de 6 — Información General' })
  fireEvent.click(await screen.findByRole('combobox', { name: /Destinatario de la Solicitud/ }))
  fireEvent.click(await screen.findByRole('option', { name: /EcoGestor SAS/ }))
}

async function goToStep2() {
  await elegirDestinatario()
  fireEvent.click(screen.getByRole('button', { name: /Siguiente/ }))
  await screen.findByRole('heading', { name: 'Paso 2 de 6 — Selección de Residuos' })
}

describe('ServiceRequestWizard', () => {
  beforeEach(() => {
    currentUser = {
      id: 1,
      is_platform_staff: false,
      permissions: ['service_requests.create', 'service_requests.update'],
      tenant_organization_id: 1,
    }
    fetchBranchesMock.mockResolvedValue({
      ...emptyPage,
      data: [{ id: 3, uuid: 'br-3', name: 'Sede Principal', organization_id: 1 }],
    })
    fetchMeasurementUnitsMock.mockResolvedValue({
      ...emptyPage,
      data: [{ id: 1, uuid: 'mu-1', code: 'KG', name: 'Kilogramo', is_system: true, is_active: true, created_at: '', updated_at: '' }],
    })
    fetchPhysicalStatesMock.mockResolvedValue({
      ...emptyPage,
      data: [{ id: 1, uuid: 'ps-1', code: 'LIQUID', name: 'Líquido', is_system: true, is_active: true, created_at: '', updated_at: '' }],
    })
    fetchPackagingTypesMock.mockResolvedValue({
      ...emptyPage,
      data: [{ id: 1, uuid: 'pt-1', code: 'DRUM', name: 'Tambor', is_system: true, is_active: true, created_at: '', updated_at: '' }],
    })
    fetchServiceRequestCounterpartiesMock.mockResolvedValue({
      counterparties: [
        { id: 3, legal_name: 'EcoGestor SAS', tax_id: '900123456-1', role: 'GESTOR', ready_wastes_count: 1, cartera_blocked: false },
      ],
    })
    fetchEligibleWastesForCounterpartyMock.mockResolvedValue({ wastes: [eligibleWaste()] })
    createServiceRequestMock.mockResolvedValue({ service_request: { id: 500, request_code: 'SR-1-ABCDEFGH' } })
    submitServiceRequestMock.mockResolvedValue({ service_request: { id: 500 } })
    fetchOrganizationMock.mockResolvedValue({ organization: { id: 1, legal_name: 'Hospital Uno', timezone: 'America/Bogota' } })
  })

  afterEach(() => {
    vi.clearAllMocks()
  })

  test('hides the "Organización" selector for a tenant actor and shows Step 1', async () => {
    render(<ServiceRequestWizard />)
    await screen.findByRole('heading', { name: 'Paso 1 de 6 — Información General' })

    expect(screen.queryByLabelText('Organización')).not.toBeInTheDocument()
    expect(screen.getByLabelText('Sede Solicitante')).toBeInTheDocument()
    // Convención 2026-11-03: `*` solo en lo que realmente bloquea el envío.
    expect(screen.getByText('Destinatario de la Solicitud', { selector: 'label' })).toHaveAttribute('data-required')
    expect(screen.getByText('Sede Solicitante', { selector: 'label' })).toHaveAttribute('data-required')
    expect(screen.getByLabelText('Sede Solicitante')).toHaveAttribute('aria-required', 'true')
    // Ni el backend (`nullable`) ni el asistente exigen la fecha deseada para enviar.
    expect(screen.getByText('Fecha Deseada de Recolección', { selector: 'label' })).not.toHaveAttribute('data-required')
    expect(screen.getByText('Fecha Disponibilidad de Residuos', { selector: 'label' })).not.toHaveAttribute('data-required')
    expect(screen.queryByText(/\(opcional\)/)).not.toBeInTheDocument()
  })

  // La elegibilidad se resolvía en el cliente: se pedían TODOS los residuos
  // `APR` y luego sus evaluaciones RESIDUO POR RESIDUO (N+1 de red), y el
  // wizard filtraba por eje técnico. Desde el destinatario único (2026-08-18)
  // eso vive en el backend, que además acota a la contraparte elegida -- las
  // reglas de elegibilidad se prueban en `ServiceRequestControllerTest`.
  test('el Paso 2 pide los residuos ya acotados a la contraparte, en UNA sola llamada', async () => {
    render(<ServiceRequestWizard />)
    await goToStep2()

    await vi.waitFor(() => expect(fetchEligibleWastesForCounterpartyMock).toHaveBeenCalledWith(3, expect.anything()))
    expect(fetchEligibleWastesForCounterpartyMock).toHaveBeenCalledTimes(1)
    expect(await screen.findByText('Aceite Lubricante Usado')).toBeInTheDocument()
    expect(screen.getByText(/Coprocesamiento/)).toBeInTheDocument()
  })

  // El wizard ya no vuelve a filtrar lo que el backend devolvió: si lo hiciera,
  // las dos reglas se separarían con el tiempo.
  test('muestra lo que devuelve el backend, sin filtrar de nuevo en el cliente', async () => {
    fetchEligibleWastesForCounterpartyMock.mockResolvedValue({
      wastes: [
        eligibleWaste(),
        eligibleWaste({ waste: { id: 21, name: 'Solvente Agotado', code: 'RSI-002', waste_category: null } }),
      ],
    })

    render(<ServiceRequestWizard />)
    await goToStep2()

    expect(await screen.findByText('Aceite Lubricante Usado')).toBeInTheDocument()
    expect(screen.getByText('Solvente Agotado')).toBeInTheDocument()
  })

  // El destinatario ANTES que los residuos: sin él no hay nada que ofrecer.
  test('el Paso 2 no pide residuos mientras no haya destinatario', async () => {
    render(<ServiceRequestWizard />)
    await screen.findByRole('heading', { name: 'Paso 1 de 6 — Información General' })
    fireEvent.click(screen.getByRole('button', { name: /Siguiente/ }))

    await screen.findByRole('heading', { name: 'Paso 2 de 6 — Selección de Residuos' })
    expect(fetchEligibleWastesForCounterpartyMock).not.toHaveBeenCalled()
  })

  // NO se prueba aquí que cambiar de destinatario descarte los residuos ya
  // elegidos, aunque el componente lo haga (`setItems([])` en el
  // `onValueChange` del selector): abrir el Select de Base UI una SEGUNDA vez
  // no registra en jsdom, y forzarlo daría un test que pasa por accidente.
  // La garantía de fondo no depende de la UI: `store()` rechaza cualquier ítem
  // que no resuelva al destinatario elegido, así que una selección obsoleta se
  // frena en el backend -- cubierto en `ServiceRequestControllerTest`.

  // El rol distingue por dónde entra la contraparte, y los residuos listos
  // evitan que se elija un destinatario que lleve a un paso 2 vacío.
  test('el selector de destinatario muestra el rol y cuántos residuos hay listos', async () => {
    render(<ServiceRequestWizard />)
    await screen.findByRole('heading', { name: 'Paso 1 de 6 — Información General' })
    fireEvent.click(await screen.findByRole('combobox', { name: /Destinatario de la Solicitud/ }))

    expect(await screen.findByRole('option', { name: /EcoGestor SAS · Gestor · 1 residuo\(s\) listo\(s\)/ })).toBeInTheDocument()
  })

  test('si no hay contrapartes con residuos listos lo explica, en vez de dejar el selector vacío', async () => {
    fetchServiceRequestCounterpartiesMock.mockResolvedValue({ counterparties: [] })

    render(<ServiceRequestWizard />)
    await screen.findByRole('heading', { name: 'Paso 1 de 6 — Información General' })

    expect(await screen.findByText(/No hay Gestores ni Subgestores con residuos aprobados/i)).toBeInTheDocument()
  })

  test('"Guardar Borrador" without any selected item shows a validation error and does not call the API', async () => {
    render(<ServiceRequestWizard />)
    await screen.findByRole('heading', { name: 'Paso 1 de 6 — Información General' })

    fireEvent.click(screen.getByRole('button', { name: 'Guardar Borrador' }))

    expect(await screen.findByText(/Debe seleccionar al menos un residuo/)).toBeInTheDocument()
    expect(createServiceRequestMock).not.toHaveBeenCalled()
  })

  test('selecting a waste in Step 2 adds it to "Residuos Seleccionados" with its quantity/unit inputs', async () => {
    render(<ServiceRequestWizard />)
    await goToStep2()

    const checkbox = await screen.findByRole('checkbox', { name: 'Seleccionar Aceite Lubricante Usado' })
    fireEvent.click(checkbox)

    expect(await screen.findByText(/RESIDUOS SELECCIONADOS · 1 seleccionado/)).toBeInTheDocument()
    expect(screen.getByLabelText('Cantidad')).toBeInTheDocument()
    expect(screen.getByText('Tratamiento', { selector: 'label' })).toHaveAttribute('data-required')
    expect(screen.getByText('Cantidad', { selector: 'label' })).toHaveAttribute('data-required')
    expect(screen.getByText('Unidad', { selector: 'label' })).toHaveAttribute('data-required')
    expect(screen.getByText('Empaque', { selector: 'label' })).not.toHaveAttribute('data-required')
    expect(screen.getByText('Estado Físico', { selector: 'label' })).not.toHaveAttribute('data-required')
  })

  async function selectBranch() {
    await act(async () => {
      fireEvent.click(screen.getByLabelText('Sede Solicitante'))
    })
    const branchOption = await screen.findByRole('option', { name: 'Sede Principal' })
    await act(async () => {
      fireEvent.pointerDown(branchOption)
      fireEvent.click(branchOption)
    })
  }

  test('full happy path: create + submit on the final step', async () => {
    render(<ServiceRequestWizard />)
    await screen.findByRole('heading', { name: 'Paso 1 de 6 — Información General' })
    // Spec 011 (FR-016): la fecha deseada no puede estar en el pasado.
    fireEvent.change(screen.getByLabelText('Fecha Deseada de Recolección'), { target: { value: '2099-08-01' } })
    await selectBranch()
    await elegirDestinatario()

    fireEvent.click(screen.getByRole('button', { name: /Siguiente/ }))
    await screen.findByRole('heading', { name: 'Paso 2 de 6 — Selección de Residuos' })

    const checkbox = await screen.findByRole('checkbox', { name: 'Seleccionar Aceite Lubricante Usado' })
    fireEvent.click(checkbox)
    fireEvent.change(screen.getByLabelText('Cantidad'), { target: { value: '850' } })

    await act(async () => {
      fireEvent.click(screen.getByLabelText('Unidad'))
    })
    const unitOption = await screen.findByRole('option', { name: 'KG' })
    await act(async () => {
      fireEvent.pointerDown(unitOption)
      fireEvent.click(unitOption)
    })

    // Avanza hasta el Paso 6 (Confirmación).
    for (let i = 0; i < 4; i++) {
      fireEvent.click(screen.getByRole('button', { name: /Siguiente/ }))
    }
    await screen.findByRole('heading', { name: 'Paso 6 de 6 — Confirmación y Envío' })

    fireEvent.click(screen.getByRole('button', { name: /Enviar Solicitud/ }))

    await vi.waitFor(() => expect(createServiceRequestMock).toHaveBeenCalled())
    const [payload] = createServiceRequestMock.mock.calls[0]
    expect(payload.items).toHaveLength(1)
    expect(payload.items[0]).toMatchObject({ waste_id: 20, waste_treatment_approval_id: 100, estimated_quantity: 850 })
    expect(payload.branch_id).toBe(3)

    await vi.waitFor(() => expect(submitServiceRequestMock).toHaveBeenCalledWith(500))
    expect(pushMock).toHaveBeenCalledWith('/admin/service-requests/500')
  })

  test('items become read-only in Step 2 once the request has been created (no item-sync endpoint)', async () => {
    render(<ServiceRequestWizard />)
    await screen.findByRole('heading', { name: 'Paso 1 de 6 — Información General' })
    await selectBranch()
    await elegirDestinatario()

    fireEvent.click(screen.getByRole('button', { name: /Siguiente/ }))
    await screen.findByRole('heading', { name: 'Paso 2 de 6 — Selección de Residuos' })

    const checkbox = await screen.findByRole('checkbox', { name: 'Seleccionar Aceite Lubricante Usado' })
    fireEvent.click(checkbox)
    fireEvent.click(screen.getByRole('button', { name: 'Guardar Borrador' }))

    await vi.waitFor(() => expect(createServiceRequestMock).toHaveBeenCalled())
    expect(await screen.findByText(/no se pueden modificar/)).toBeInTheDocument()
    expect(screen.getByRole('checkbox', { name: 'Seleccionar Aceite Lubricante Usado' })).toHaveAttribute(
      'aria-disabled',
      'true'
    )
  })

  // Spec 005 "Residuos por sede mediante exclusiones" (FR-011, FR-012, FR-013).
  // Los residuos elegibles se piden con la Sede Solicitante: el backend omite
  // los excluidos de esa sede. Sin sede, comportamiento anterior.
  describe('residuos por sede (spec 005)', () => {
    beforeEach(() => {
      fetchBranchesMock.mockResolvedValue({
        ...emptyPage,
        data: [
          { id: 3, uuid: 'br-3', name: 'Sede Principal', organization_id: 1 },
          { id: 4, uuid: 'br-4', name: 'Sede Norte', organization_id: 1 },
        ],
      })
      // El residuo 20 está excluido de la Sede Norte (4).
      fetchEligibleWastesForCounterpartyMock.mockImplementation(
        async (_counterpartyId: number, params: { branchId?: number } = {}) => ({
          wastes: params.branchId === 4 ? [] : [eligibleWaste()],
        })
      )
    })

    async function chooseBranch(name: string) {
      await act(async () => {
        fireEvent.click(screen.getByLabelText('Sede Solicitante'))
      })
      const option = await screen.findByRole('option', { name })
      await act(async () => {
        fireEvent.pointerDown(option)
        fireEvent.click(option)
      })
    }

    test('pide los residuos elegibles con la sede elegida', async () => {
      render(<ServiceRequestWizard />)
      await screen.findByRole('heading', { name: 'Paso 1 de 6 — Información General' })
      await chooseBranch('Sede Principal')
      await goToStep2()

      await vi.waitFor(() =>
        expect(fetchEligibleWastesForCounterpartyMock).toHaveBeenCalledWith(3, expect.objectContaining({ branchId: 3 }))
      )
      expect(await screen.findByText('Aceite Lubricante Usado')).toBeInTheDocument()
    })

    test('al cambiar la sede recarga y marca los ítems que no aplican; bloquea guardar y enviar hasta quitarlos', async () => {
      render(<ServiceRequestWizard />)
      await goToStep2()
      fireEvent.click(await screen.findByRole('checkbox', { name: 'Seleccionar Aceite Lubricante Usado' }))
      await screen.findByText(/RESIDUOS SELECCIONADOS · 1 seleccionado/)

      // Vuelve al Paso 1 y elige una sede donde el residuo está excluido.
      fireEvent.click(screen.getByRole('button', { name: /Anterior/ }))
      await screen.findByRole('heading', { name: 'Paso 1 de 6 — Información General' })
      await chooseBranch('Sede Norte')

      await vi.waitFor(() =>
        expect(fetchEligibleWastesForCounterpartyMock).toHaveBeenCalledWith(3, expect.objectContaining({ branchId: 4 }))
      )
      const alert = await screen.findByText(/no aplica\(n\) en la sede «Sede Norte»/)
      expect(alert).toBeInTheDocument()
      expect(screen.getByRole('button', { name: 'Quitar Aceite Lubricante Usado de la solicitud' })).toBeInTheDocument()

      // Guardar queda bloqueado antes de llegar al backend.
      fireEvent.click(screen.getByRole('button', { name: 'Guardar Borrador' }))
      expect(await screen.findByText(/Quite los residuos que no aplican en la sede/)).toBeInTheDocument()
      expect(createServiceRequestMock).not.toHaveBeenCalled()

      // Enviar queda deshabilitado y la lista de verificación lo explica.
      for (let i = 0; i < 5; i++) {
        fireEvent.click(screen.getByRole('button', { name: /Siguiente/ }))
      }
      await screen.findByRole('heading', { name: 'Paso 6 de 6 — Confirmación y Envío' })
      expect(screen.getAllByText('Residuos aplican en la sede').length).toBeGreaterThan(0)
      expect(screen.getByRole('button', { name: /Enviar Solicitud/ })).toBeDisabled()

      // Al quitarlo, desaparece el aviso.
      fireEvent.click(screen.getByRole('button', { name: 'Quitar Aceite Lubricante Usado de la solicitud' }))
      expect(screen.queryByText(/no aplica\(n\) en la sede/)).not.toBeInTheDocument()
    })

    test('muestra el 422 de items.{i}.waste_id que devuelve el backend', async () => {
      createServiceRequestMock.mockRejectedValue(
        new ApiValidationError('Los datos proporcionados no son válidos.', {
          'items.0.waste_id': ['El residuo «Aceite Lubricante Usado» está excluido de la sede «Sede Principal».'],
        })
      )

      render(<ServiceRequestWizard />)
      await screen.findByRole('heading', { name: 'Paso 1 de 6 — Información General' })
      await chooseBranch('Sede Principal')
      await goToStep2()
      fireEvent.click(await screen.findByRole('checkbox', { name: 'Seleccionar Aceite Lubricante Usado' }))
      fireEvent.click(screen.getByRole('button', { name: 'Guardar Borrador' }))

      expect(
        await screen.findByText('El residuo «Aceite Lubricante Usado» está excluido de la sede «Sede Principal».')
      ).toBeInTheDocument()
    })

    // Revisión de código (spec 005): mientras la lista de la sede actual no
    // esté cargada con éxito, la verificación "Residuos aplican en la sede"
    // NO se da por cumplida -- ni cargando ni con error.
    async function addItemThenChooseNorte() {
      render(<ServiceRequestWizard />)
      await goToStep2()
      fireEvent.click(await screen.findByRole('checkbox', { name: 'Seleccionar Aceite Lubricante Usado' }))
      await screen.findByText(/RESIDUOS SELECCIONADOS · 1 seleccionado/)
      fireEvent.click(screen.getByRole('button', { name: /Anterior/ }))
      await screen.findByRole('heading', { name: 'Paso 1 de 6 — Información General' })
      await chooseBranch('Sede Norte')
    }

    async function expectSaveAndSubmitBlocked(saveMessage: RegExp) {
      fireEvent.click(screen.getByRole('button', { name: 'Guardar Borrador' }))
      expect(await screen.findByText(saveMessage)).toBeInTheDocument()
      expect(createServiceRequestMock).not.toHaveBeenCalled()

      for (let i = 0; i < 5; i++) {
        fireEvent.click(screen.getByRole('button', { name: /Siguiente/ }))
      }
      await screen.findByRole('heading', { name: 'Paso 6 de 6 — Confirmación y Envío' })
      for (const label of screen.getAllByText('Residuos aplican en la sede')) {
        expect(label.closest('li')).toHaveTextContent('○')
      }
      expect(screen.getByRole('button', { name: /Enviar Solicitud/ })).toBeDisabled()
    }

    test('mientras carga la lista de la sede nueva, bloquea guardar y enviar', async () => {
      fetchEligibleWastesForCounterpartyMock.mockImplementation(
        (_counterpartyId: number, params: { branchId?: number } = {}) =>
          params.branchId === 4 ? new Promise(() => {}) : Promise.resolve({ wastes: [eligibleWaste()] })
      )
      await addItemThenChooseNorte()

      expect(await screen.findByText(/Cargando residuos de la sede/)).toBeInTheDocument()
      await expectSaveAndSubmitBlocked(/espere a que termine la verificación de la sede/i)
    })

    test('si falla la carga de la sede nueva, muestra el error y bloquea guardar y enviar', async () => {
      fetchEligibleWastesForCounterpartyMock.mockImplementation(
        (_counterpartyId: number, params: { branchId?: number } = {}) =>
          params.branchId === 4
            ? Promise.reject(new Error('Error del servidor.'))
            : Promise.resolve({ wastes: [eligibleWaste()] })
      )
      await addItemThenChooseNorte()

      expect(await screen.findByText(/No se pudo verificar qué residuos aplican en la sede: Error del servidor\./)).toBeInTheDocument()
      await expectSaveAndSubmitBlocked(/No se puede guardar sin verificar los residuos de la sede/)
    })

    // Revisión de código (spec 005): la sede elegida es de la organización
    // anterior; mandarla con la nueva hacía que eligible-wastes respondiera 422.
    test('platform staff: cambiar de organización limpia la sede, el destinatario y los residuos', async () => {
      currentUser = {
        id: 1,
        is_platform_staff: true,
        permissions: ['service_requests.create', 'service_requests.update'],
        tenant_organization_id: 1,
      }
      searchOrganizationsMock.mockResolvedValue({
        ...emptyPage,
        data: [
          { id: 1, legal_name: 'Hospital Uno', tax_id: '800-1' },
          { id: 2, legal_name: 'Hospital Dos', tax_id: '800-2' },
        ],
      })

      render(<ServiceRequestWizard />)
      await screen.findByRole('heading', { name: 'Paso 1 de 6 — Información General' })
      fireEvent.focus(screen.getByLabelText('Organización'))
      fireEvent.click(await screen.findByRole('button', { name: /Hospital Uno/ }))
      await chooseBranch('Sede Principal')
      await goToStep2()
      fireEvent.click(await screen.findByRole('checkbox', { name: 'Seleccionar Aceite Lubricante Usado' }))
      await screen.findByText(/RESIDUOS SELECCIONADOS · 1 seleccionado/)

      fireEvent.click(screen.getByRole('button', { name: /Anterior/ }))
      await screen.findByRole('heading', { name: 'Paso 1 de 6 — Información General' })
      fireEvent.click(screen.getByRole('button', { name: 'Quitar' }))
      fireEvent.focus(screen.getByLabelText('Organización'))
      fireEvent.click(await screen.findByRole('button', { name: /Hospital Dos/ }))

      expect(screen.getByLabelText('Sede Solicitante')).toHaveTextContent('Selecciona una sede')

      fireEvent.click(screen.getByRole('button', { name: /Siguiente/ }))
      await screen.findByRole('heading', { name: 'Paso 2 de 6 — Selección de Residuos' })
      expect(screen.getByText(/RESIDUOS SELECCIONADOS · 0 seleccionado/)).toBeInTheDocument()
      expect(fetchEligibleWastesForCounterpartyMock).not.toHaveBeenCalledWith(
        3,
        expect.objectContaining({ organizationId: 2, branchId: 3 })
      )
    })
  })
  // ---------------------------------------------------------------------
  // Spec 011 (US3, US4, US6): condiciones al crear y al enviar.
  // ---------------------------------------------------------------------
  describe('condiciones de la Solicitud de Cargue (spec 011)', () => {
    async function selectUnitKg() {
      await act(async () => {
        fireEvent.click(screen.getByLabelText('Unidad'))
      })
      const unitOption = await screen.findByRole('option', { name: 'KG' })
      await act(async () => {
        fireEvent.pointerDown(unitOption)
        fireEvent.click(unitOption)
      })
    }

    // Paso 1 con sede y destinatario, Paso 2 con un residuo listo.
    async function fillUntilStep2(quantity = '850') {
      render(<ServiceRequestWizard />)
      await screen.findByRole('heading', { name: 'Paso 1 de 6 — Información General' })
      await selectBranch()
      await elegirDestinatario()
      fireEvent.click(screen.getByRole('button', { name: /Siguiente/ }))
      await screen.findByRole('heading', { name: 'Paso 2 de 6 — Selección de Residuos' })
      fireEvent.click(await screen.findByRole('checkbox', { name: 'Seleccionar Aceite Lubricante Usado' }))
      fireEvent.change(screen.getByLabelText('Cantidad'), { target: { value: quantity } })
      await selectUnitKg()
    }

    async function goToStep6() {
      for (let i = 0; i < 4; i++) {
        fireEvent.click(screen.getByRole('button', { name: /Siguiente/ }))
      }
      await screen.findByRole('heading', { name: 'Paso 6 de 6 — Confirmación y Envío' })
    }

    test('la casilla "Servicio exclusivo" del Paso 1 se envía y se ve en el resumen', async () => {
      render(<ServiceRequestWizard />)
      await screen.findByRole('heading', { name: 'Paso 1 de 6 — Información General' })
      const exclusive = screen.getByRole('checkbox', { name: /Servicio exclusivo/ })
      expect(exclusive).toHaveAttribute('aria-checked', 'false')
      fireEvent.click(exclusive)
      expect(exclusive).toHaveAttribute('aria-checked', 'true')

      await selectBranch()
      await elegirDestinatario()
      fireEvent.click(screen.getByRole('button', { name: /Siguiente/ }))
      await screen.findByRole('heading', { name: 'Paso 2 de 6 — Selección de Residuos' })
      fireEvent.click(await screen.findByRole('checkbox', { name: 'Seleccionar Aceite Lubricante Usado' }))
      fireEvent.change(screen.getByLabelText('Cantidad'), { target: { value: '850' } })
      await selectUnitKg()
      await goToStep6()

      expect(screen.getAllByText('Servicio exclusivo').length).toBeGreaterThan(0)
      expect(screen.getByText('Servicio:', { exact: false }).closest('p')).toHaveTextContent('Servicio: Exclusivo')

      fireEvent.click(screen.getByRole('button', { name: /Enviar Solicitud/ }))
      await vi.waitFor(() => expect(createServiceRequestMock).toHaveBeenCalled())
      expect(createServiceRequestMock.mock.calls[0][0]).toMatchObject({ is_exclusive_service: true })
    })

    test('sin marcar, se envía is_exclusive_service: false', async () => {
      await fillUntilStep2()
      fireEvent.click(screen.getByRole('button', { name: 'Guardar Borrador' }))

      await vi.waitFor(() => expect(createServiceRequestMock).toHaveBeenCalled())
      expect(createServiceRequestMock.mock.calls[0][0]).toMatchObject({ is_exclusive_service: false })
    })

    test('un destinatario con bloqueo de cartera se marca y no se puede escoger', async () => {
      fetchServiceRequestCounterpartiesMock.mockResolvedValue({
        counterparties: [
          { id: 3, legal_name: 'EcoGestor SAS', tax_id: '900123456-1', role: 'GESTOR', ready_wastes_count: 1, cartera_blocked: false },
          { id: 4, legal_name: 'Gestor Moroso SAS', tax_id: '900999999-1', role: 'SUBGESTOR', ready_wastes_count: 2, cartera_blocked: true },
        ],
      })

      render(<ServiceRequestWizard />)
      await screen.findByRole('heading', { name: 'Paso 1 de 6 — Información General' })
      fireEvent.click(await screen.findByRole('combobox', { name: /Destinatario de la Solicitud/ }))

      const blocked = await screen.findByRole('option', { name: /Gestor Moroso SAS/ })
      expect(blocked).toHaveTextContent(/Bloqueo de cartera/)
      expect(blocked).toHaveAttribute('aria-disabled', 'true')
      expect(screen.getByRole('option', { name: /EcoGestor SAS/ })).not.toHaveAttribute('aria-disabled', 'true')
    })

    test('la cantidad debe ser mayor que cero: lo avisa y bloquea guardar', async () => {
      await fillUntilStep2('0')

      expect(screen.getByText('La cantidad debe ser mayor que cero.')).toBeInTheDocument()
      expect(screen.getByLabelText('Cantidad')).toHaveAttribute('aria-invalid', 'true')

      fireEvent.click(screen.getByRole('button', { name: 'Guardar Borrador' }))
      expect(await screen.findByText(/Corrija las cantidades/)).toBeInTheDocument()
      expect(createServiceRequestMock).not.toHaveBeenCalled()
    })

    test('la fecha deseada no puede estar en el pasado', async () => {
      render(<ServiceRequestWizard />)
      await screen.findByRole('heading', { name: 'Paso 1 de 6 — Información General' })
      const dateInput = screen.getByLabelText('Fecha Deseada de Recolección')
      expect(dateInput).toHaveAttribute('min')

      fireEvent.change(dateInput, { target: { value: '2020-01-01' } })
      expect(screen.getByText('La fecha deseada de recolección no puede estar en el pasado.')).toBeInTheDocument()
      expect(dateInput).toHaveAttribute('aria-invalid', 'true')

      await selectBranch()
      await elegirDestinatario()
      fireEvent.click(screen.getByRole('button', { name: /Siguiente/ }))
      await screen.findByRole('heading', { name: 'Paso 2 de 6 — Selección de Residuos' })
      fireEvent.click(await screen.findByRole('checkbox', { name: 'Seleccionar Aceite Lubricante Usado' }))
      fireEvent.click(screen.getByRole('button', { name: 'Guardar Borrador' }))

      expect(await screen.findByText(/Corrija la Fecha Deseada de Recolección/)).toBeInTheDocument()
      expect(createServiceRequestMock).not.toHaveBeenCalled()
    })

    test('al enviar, muestra cada error por ítem que devuelve el backend', async () => {
      submitServiceRequestMock.mockRejectedValue(
        new ApiValidationError('Los datos proporcionados no son válidos.', {
          'items.0.waste_treatment_approval_id': ['«Aceite Lubricante Usado»: El tratamiento ya no está vigente.'],
          'items.0.measurement_unit_id': ['«Aceite Lubricante Usado»: La unidad de medida ya no está disponible.'],
          counterparty_organization_id: ['El destinatario tiene un bloqueo de cartera con su organización.'],
        })
      )

      await fillUntilStep2()
      await goToStep6()
      fireEvent.click(screen.getByRole('button', { name: /Enviar Solicitud/ }))

      expect(await screen.findByText('«Aceite Lubricante Usado»: El tratamiento ya no está vigente.')).toBeInTheDocument()
      expect(screen.getByText('«Aceite Lubricante Usado»: La unidad de medida ya no está disponible.')).toBeInTheDocument()
      expect(screen.getByText('El destinatario tiene un bloqueo de cartera con su organización.')).toBeInTheDocument()
      expect(pushMock).not.toHaveBeenCalled()
    })
    // Revisión de código (spec 011, FR-016/R5): el backend valida la fecha con
    // la zona de la organización Generadora; el cliente debe usar la misma.
    describe('zona horaria de "hoy"', () => {
      afterEach(() => {
        vi.useRealTimers()
      })

      test('tenant: usa organization_timezone de /api/user', async () => {
        // 12:00 UTC del 9 = 02:00 del 10 en Kiritimati (UTC+14).
        vi.useFakeTimers({ toFake: ['Date'] })
        vi.setSystemTime(new Date('2026-11-09T12:00:00Z'))
        currentUser = { ...currentUser!, organization_timezone: 'Pacific/Kiritimati' }

        render(<ServiceRequestWizard />)
        await screen.findByRole('heading', { name: 'Paso 1 de 6 — Información General' })

        expect(screen.getByLabelText('Fecha Deseada de Recolección')).toHaveAttribute('min', '2026-11-10')
        expect(fetchOrganizationMock).not.toHaveBeenCalled()
      })

      test('tenant con organization_timezone inválida usa America/Bogota', async () => {
        vi.useFakeTimers({ toFake: ['Date'] })
        vi.setSystemTime(new Date('2026-11-10T03:00:00Z'))
        currentUser = { ...currentUser!, organization_timezone: 'No/Existe' }

        render(<ServiceRequestWizard />)
        await screen.findByRole('heading', { name: 'Paso 1 de 6 — Información General' })

        expect(screen.getByLabelText('Fecha Deseada de Recolección')).toHaveAttribute('min', '2026-11-09')
      })

      test('tenant con organization_timezone null usa America/Bogota, no UTC', async () => {
        // 03:00 UTC del 10 = 22:00 del 9 en Bogotá.
        vi.useFakeTimers({ toFake: ['Date'] })
        vi.setSystemTime(new Date('2026-11-10T03:00:00Z'))
        currentUser = { ...currentUser!, organization_timezone: null }

        render(<ServiceRequestWizard />)
        await screen.findByRole('heading', { name: 'Paso 1 de 6 — Información General' })

        expect(screen.getByLabelText('Fecha Deseada de Recolección')).toHaveAttribute('min', '2026-11-09')
        expect(fetchOrganizationMock).not.toHaveBeenCalled()
      })

      test('platform staff: usa la zona de la organización elegida', async () => {
        // 12:00 UTC del 9 = 02:00 del 10 en Kiritimati (UTC+14).
        vi.useFakeTimers({ toFake: ['Date'] })
        vi.setSystemTime(new Date('2026-11-09T12:00:00Z'))
        currentUser = {
          id: 1,
          is_platform_staff: true,
          permissions: ['service_requests.create', 'service_requests.update'],
          tenant_organization_id: 1,
        }
        searchOrganizationsMock.mockResolvedValue({
          ...emptyPage,
          data: [{ id: 1, legal_name: 'Hospital Uno', tax_id: '800-1' }],
        })
        fetchOrganizationMock.mockResolvedValue({ organization: { id: 1, legal_name: 'Hospital Uno', timezone: 'Pacific/Kiritimati' } })

        render(<ServiceRequestWizard />)
        await screen.findByRole('heading', { name: 'Paso 1 de 6 — Información General' })
        fireEvent.focus(screen.getByLabelText('Organización'))
        fireEvent.click(await screen.findByRole('button', { name: /Hospital Uno/ }))

        await vi.waitFor(() => expect(fetchOrganizationMock).toHaveBeenCalledWith(1))
        await vi.waitFor(() =>
          expect(screen.getByLabelText('Fecha Deseada de Recolección')).toHaveAttribute('min', '2026-11-10')
        )
      })

      test('una zona inválida cae a America/Bogota sin romper la pantalla', async () => {
        vi.useFakeTimers({ toFake: ['Date'] })
        vi.setSystemTime(new Date('2026-11-10T03:00:00Z'))
        currentUser = {
          id: 1,
          is_platform_staff: true,
          permissions: ['service_requests.create', 'service_requests.update'],
          tenant_organization_id: 1,
        }
        searchOrganizationsMock.mockResolvedValue({
          ...emptyPage,
          data: [{ id: 1, legal_name: 'Hospital Uno', tax_id: '800-1' }],
        })
        fetchOrganizationMock.mockResolvedValue({ organization: { id: 1, legal_name: 'Hospital Uno', timezone: 'No/Existe' } })

        render(<ServiceRequestWizard />)
        await screen.findByRole('heading', { name: 'Paso 1 de 6 — Información General' })
        fireEvent.focus(screen.getByLabelText('Organización'))
        fireEvent.click(await screen.findByRole('button', { name: /Hospital Uno/ }))

        await vi.waitFor(() => expect(fetchOrganizationMock).toHaveBeenCalled())
        expect(screen.getByLabelText('Fecha Deseada de Recolección')).toHaveAttribute('min', '2026-11-09')
      })
    })

    test('el 422 del servidor en la fecha deseada se muestra en el campo', async () => {
      const dateMessage = 'La fecha deseada de recolección ya pasó. Actualícela o déjela vacía antes de enviar la solicitud.'
      submitServiceRequestMock.mockRejectedValue(
        new ApiValidationError('Los datos proporcionados no son válidos.', {
          requested_collection_date: [dateMessage],
          'items.0.measurement_unit_id': ['«Aceite Lubricante Usado»: La unidad de medida ya no está disponible.'],
        })
      )

      await fillUntilStep2()
      await goToStep6()
      fireEvent.click(screen.getByRole('button', { name: /Enviar Solicitud/ }))
      await screen.findByText('«Aceite Lubricante Usado»: La unidad de medida ya no está disponible.')

      for (let i = 0; i < 5; i++) {
        fireEvent.click(screen.getByRole('button', { name: /Anterior/ }))
      }
      await screen.findByRole('heading', { name: 'Paso 1 de 6 — Información General' })

      const dateInput = screen.getByLabelText('Fecha Deseada de Recolección')
      expect(dateInput).toHaveAttribute('aria-invalid', 'true')
      const describedBy = dateInput.getAttribute('aria-describedby') ?? ''
      const fieldMessages = describedBy
        .split(' ')
        .map((id) => document.getElementById(id)?.textContent ?? '')
        .join(' ')
      expect(fieldMessages).toContain(dateMessage)

      // Al cambiar la fecha, el error del servidor deja de aplicar.
      fireEvent.change(dateInput, { target: { value: '2099-08-01' } })
      expect(screen.getByLabelText('Fecha Deseada de Recolección')).not.toHaveAttribute('aria-invalid')
    })
  })
})
