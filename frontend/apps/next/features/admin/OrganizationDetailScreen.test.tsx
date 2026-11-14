import { act, fireEvent, render, screen, within } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { OrganizationDetailScreen } from './OrganizationDetailScreen'

const pushMock = vi.fn()

vi.mock('next/navigation', () => ({
  useRouter: () => ({ push: pushMock }),
}))

const fetchOrganizationMock = vi.fn()
const fetchCountriesMock = vi.fn()
const fetchOrganizationStatusesMock = vi.fn()
const fetchBusinessRolesMock = vi.fn()
const setOrganizationGestorOperatingModeMock = vi.fn()
const setOrganizationUnloadToleranceMock = vi.fn()
const updateOrganizationMock = vi.fn()
const activateOrganizationMock = vi.fn()
const deactivateOrganizationMock = vi.fn()
const fetchOrganizationBranchesMock = vi.fn()
const fetchOrganizationContactsMock = vi.fn()
const createOrganizationContactMock = vi.fn()
const revokeOrganizationContactMock = vi.fn()
const searchContactsMock = vi.fn()
const fetchOrganizationUsersMock = vi.fn()
const fetchOrganizationActivityMock = vi.fn()
const assignBusinessRoleToOrganizationMock = vi.fn()
const revokeBusinessRoleFromOrganizationMock = vi.fn()
const setPrimaryBusinessRoleForOrganizationMock = vi.fn()
const setBranchPrimaryMock = vi.fn()

vi.mock('app/features/admin/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/api')>()
  return {
    ...actual,
    fetchOrganization: (...args: unknown[]) => fetchOrganizationMock(...args),
    fetchCountries: (...args: unknown[]) => fetchCountriesMock(...args),
    fetchOrganizationStatuses: (...args: unknown[]) => fetchOrganizationStatusesMock(...args),
    fetchBusinessRoles: (...args: unknown[]) => fetchBusinessRolesMock(...args),
    setOrganizationGestorOperatingMode: (...args: unknown[]) => setOrganizationGestorOperatingModeMock(...args),
    setOrganizationUnloadTolerance: (...args: unknown[]) => setOrganizationUnloadToleranceMock(...args),
    updateOrganization: (...args: unknown[]) => updateOrganizationMock(...args),
    activateOrganization: (...args: unknown[]) => activateOrganizationMock(...args),
    deactivateOrganization: (...args: unknown[]) => deactivateOrganizationMock(...args),
    fetchOrganizationBranches: (...args: unknown[]) => fetchOrganizationBranchesMock(...args),
    fetchOrganizationContacts: (...args: unknown[]) => fetchOrganizationContactsMock(...args),
    createOrganizationContact: (...args: unknown[]) => createOrganizationContactMock(...args),
    revokeOrganizationContact: (...args: unknown[]) => revokeOrganizationContactMock(...args),
    searchContacts: (...args: unknown[]) => searchContactsMock(...args),
    fetchOrganizationUsers: (...args: unknown[]) => fetchOrganizationUsersMock(...args),
    fetchOrganizationActivity: (...args: unknown[]) => fetchOrganizationActivityMock(...args),
    assignBusinessRoleToOrganization: (...args: unknown[]) => assignBusinessRoleToOrganizationMock(...args),
    revokeBusinessRoleFromOrganization: (...args: unknown[]) => revokeBusinessRoleFromOrganizationMock(...args),
    setPrimaryBusinessRoleForOrganization: (...args: unknown[]) => setPrimaryBusinessRoleForOrganizationMock(...args),
    setBranchPrimary: (...args: unknown[]) => setBranchPrimaryMock(...args),
  }
})

const defaultUseRequireAuthResult = { user: { id: 1, is_platform_staff: true }, isLoading: false, isAuthorized: true }

const useRequireAuthMock = vi.fn<
  (permission?: string, options?: { requirePlatformStaff?: boolean }) => {
    user: { id: number; is_platform_staff?: boolean } | null
    isLoading: boolean
    isAuthorized: boolean
  }
>(() => defaultUseRequireAuthResult)

vi.mock('app/provider/auth', () => ({
  useRequireAuth: (permission?: string, options?: { requirePlatformStaff?: boolean }) =>
    useRequireAuthMock(permission, options),
}))

function organizationDetail(overrides: Partial<Record<string, unknown>> = {}) {
  return {
    id: 7,
    uuid: 'org-7',
    legal_name: 'EcoRecicla S.A.S.',
    trade_name: 'EcoRecicla',
    tax_id: '900123456',
    tax_id_type: 'NIT',
    email: 'contacto@ecorecicla.co',
    phone: null,
    website: null,
    organization_status_id: 2,
    registration_date: '2026-01-01',
    is_active: true,
    is_platform_tenant: false,
    observations: null,
    created_at: '2026-07-01T00:00:00Z',
    created_by: { id: 1, username: 'admin' },
    updated_at: '2026-07-01T00:00:00Z',
    updated_by: null,
    economic_activity_code: null,
    economic_activity_name: null,
    environmental_authority: null,
    environmental_registration: null,
    billing_email: null,
    support_email: null,
    timezone: 'America/Bogota',
    country_code: 'CO',
    currency_code: 'COP',
    company_size: null,
    employee_count: null,
    customer_since: null,
    risk_level: 'bajo',
    custom_fields_enabled: true,
    storage_quota_gb: 10,
    contract_expiration_date: null,
    parent_organization_id: null,
    status: {
      id: 2,
      code: 'ACT',
      name: 'ACTIVA',
      color_hex: '#228b33',
      description: null,
      sort_order: 2,
      is_initial: false,
      is_final: false,
      allows_operation: true,
      requires_document_validation: false,
      requires_commercial_approval: false,
      is_suspended: false,
      icon: null,
      is_active: true,
    },
    type: ['Generador'],
    // Único tipo activo por defecto -- el backend lo garantiza como primario
    // (ver RN de "Tipo de Organización Primario", 2026-09-28).
    primary_business_role_id: 1,
    primary_branch: null,
    branches_count: 2,
    contacts_count: 3,
    users_count: 1,
    branch_treatments_count: 1,
    linked_subgestores_count: 1,
    gestor_operates_in_platform: null,
    ...overrides,
  }
}

const emptyPage = { data: [], current_page: 1, last_page: 1, total: 0, per_page: 15 }

describe('OrganizationDetailScreen', () => {
  beforeEach(() => {
    fetchOrganizationMock.mockResolvedValue({ organization: organizationDetail() })
    fetchCountriesMock.mockResolvedValue({
      data: [{ id: 1, uuid: 'c-1', iso_code: 'CO', name: 'Colombia', is_active: true, created_at: '', updated_at: '' }],
      current_page: 1,
      last_page: 1,
      total: 1,
      per_page: 300,
    })
    fetchOrganizationStatusesMock.mockResolvedValue({
      data: [
        { id: 2, code: 'ACT', name: 'ACTIVA', color_hex: '#228b33', sort_order: 2, is_active: true },
        { id: 3, code: 'SUS', name: 'SUSPENDIDA', color_hex: '#c57d10', sort_order: 3, is_active: true },
      ],
    })
    fetchBusinessRolesMock.mockResolvedValue({
      data: [
        { id: 1, code: 'GENERATOR', name: 'Generador', description: null, sort_order: 1, is_active: true, can_treat_waste: false },
        { id: 2, code: 'GESTOR', name: 'Gestor', description: null, sort_order: 2, is_active: true, can_treat_waste: true },
      ],
    })
    fetchOrganizationBranchesMock.mockResolvedValue(emptyPage)
    fetchOrganizationContactsMock.mockResolvedValue(emptyPage)
    fetchOrganizationUsersMock.mockResolvedValue(emptyPage)
    fetchOrganizationActivityMock.mockResolvedValue(emptyPage)
    searchContactsMock.mockResolvedValue(emptyPage)
  })

  afterEach(() => {
    fetchOrganizationMock.mockReset()
    fetchCountriesMock.mockReset()
    fetchOrganizationStatusesMock.mockReset()
    fetchBusinessRolesMock.mockReset()
    updateOrganizationMock.mockReset()
    activateOrganizationMock.mockReset()
    deactivateOrganizationMock.mockReset()
    fetchOrganizationBranchesMock.mockReset()
    fetchOrganizationContactsMock.mockReset()
    createOrganizationContactMock.mockReset()
    revokeOrganizationContactMock.mockReset()
    searchContactsMock.mockReset()
    fetchOrganizationUsersMock.mockReset()
    fetchOrganizationActivityMock.mockReset()
    assignBusinessRoleToOrganizationMock.mockReset()
    revokeBusinessRoleFromOrganizationMock.mockReset()
    setPrimaryBusinessRoleForOrganizationMock.mockReset()
    setBranchPrimaryMock.mockReset()
    useRequireAuthMock.mockClear()
    // `mockClear()` solo limpia el historial de llamadas, no una
    // implementación ya fijada con `mockReturnValue()` -- se restaura
    // explícitamente el default aquí para que un override de un test (ej.
    // "is_platform_staff: false") no se filtre al siguiente test.
    useRequireAuthMock.mockReturnValue(defaultUseRequireAuthResult)
    pushMock.mockReset()
  })

  test('requires platform staff via useRequireAuth, without a specific permission', async () => {
    render(<OrganizationDetailScreen organizationId={7} />)
    await screen.findByText('EcoRecicla S.A.S.')

    expect(useRequireAuthMock).toHaveBeenCalledWith(undefined, { requirePlatformStaff: true })
  })

  // Formato legible (spec 002-normalizacion-nit): se guarda `900123456`.
  test('shows the NIT with dots and its check digit', async () => {
    render(<OrganizationDetailScreen organizationId={7} />)

    const title = await screen.findByText('EcoRecicla S.A.S.')
    const headerCard = title.closest('[data-slot="card"]') as HTMLElement
    expect(within(headerCard).getByText('900.123.456-8')).toBeInTheDocument()
  })

  test('shows the header with real status badge and type badges', async () => {
    render(<OrganizationDetailScreen organizationId={7} />)

    const title = await screen.findByText('EcoRecicla S.A.S.')
    const headerCard = title.closest('[data-slot="card"]') as HTMLElement
    expect(within(headerCard).getByText('ACTIVA')).toBeInTheDocument()
    expect(within(headerCard).getByText('Generador')).toBeInTheDocument()
  })

  test('shows the sidebar summary with real branches/people/users counts', async () => {
    render(<OrganizationDetailScreen organizationId={7} />)

    await screen.findByText('EcoRecicla S.A.S.')
    const summaryHeading = screen.getByText('Resumen')
    const summaryCard = summaryHeading.closest('[data-slot="card"]') as HTMLElement
    expect(within(summaryCard).getByText('Sucursales')).toBeInTheDocument()
    expect(within(summaryCard).getByText('2')).toBeInTheDocument()
    expect(within(summaryCard).getByText('Contactos')).toBeInTheDocument()
    expect(within(summaryCard).getByText('3')).toBeInTheDocument()
  })

  // Botón de entrada a la pantalla nueva de gestión de módulos del sidebar
  // (reorganización del sidebar en 7 grupos temáticos, 2026-09-28) --
  // visible solo si el usuario es platform staff. Esta pantalla YA está
  // gateada por `requirePlatformStaff: true` (ver test de arriba), así que
  // en la práctica siempre se cumple -- se implementa igual el chequeo
  // explícito por consistencia con lo pedido y por si el gate de la pantalla
  // cambiara en el futuro.
  test('shows "Gestionar módulos habilitados" and navigates to the new screen when the user is platform staff', async () => {
    useRequireAuthMock.mockReturnValue({
      user: { id: 1, is_platform_staff: true },
      isLoading: false,
      isAuthorized: true,
    })
    render(<OrganizationDetailScreen organizationId={7} />)
    await screen.findByText('EcoRecicla S.A.S.')

    const button = screen.getByRole('button', { name: 'Gestionar módulos habilitados' })
    fireEvent.click(button)

    expect(pushMock).toHaveBeenCalledWith('/admin/organizations/7/sidebar-modules')
  })

  test('hides "Gestionar módulos habilitados" when the user is not platform staff', async () => {
    useRequireAuthMock.mockReturnValue({
      user: { id: 1, is_platform_staff: false },
      isLoading: false,
      isAuthorized: true,
    })
    render(<OrganizationDetailScreen organizationId={7} />)
    await screen.findByText('EcoRecicla S.A.S.')

    expect(screen.queryByRole('button', { name: 'Gestionar módulos habilitados' })).not.toBeInTheDocument()
  })

  test('toggles active state', async () => {
    deactivateOrganizationMock.mockResolvedValueOnce({ organization: { ...organizationDetail(), is_active: false } })
    render(<OrganizationDetailScreen organizationId={7} />)
    await screen.findByText('EcoRecicla S.A.S.')

    fireEvent.click(screen.getByRole('button', { name: 'Inactivar' }))

    await screen.findByRole('button', { name: 'Activar' })
    expect(deactivateOrganizationMock).toHaveBeenCalledWith(7)
  })

  test('assigns a business role via checkbox (Tipos de Organización)', async () => {
    assignBusinessRoleToOrganizationMock.mockResolvedValueOnce({ message: 'ok' })
    render(<OrganizationDetailScreen organizationId={7} />)
    await screen.findByText('EcoRecicla S.A.S.')

    const gestorCheckbox = await screen.findByRole('checkbox', { name: 'Gestor' })
    expect(gestorCheckbox).not.toBeChecked()

    fireEvent.click(gestorCheckbox)

    await act(async () => {})
    expect(assignBusinessRoleToOrganizationMock).toHaveBeenCalledWith(7, 2)
  })

  test('revokes an already-assigned business role via checkbox', async () => {
    revokeBusinessRoleFromOrganizationMock.mockResolvedValueOnce({ message: 'ok' })
    render(<OrganizationDetailScreen organizationId={7} />)
    await screen.findByText('EcoRecicla S.A.S.')

    const generatorCheckbox = await screen.findByRole('checkbox', { name: 'Generador' })
    expect(generatorCheckbox).toBeChecked()

    fireEvent.click(generatorCheckbox)

    await act(async () => {})
    expect(revokeBusinessRoleFromOrganizationMock).toHaveBeenCalledWith(7, 1)
  })

  test('lazy-loads the Sucursales tab data only once opened', async () => {
    render(<OrganizationDetailScreen organizationId={7} />)
    await screen.findByText('EcoRecicla S.A.S.')

    expect(fetchOrganizationBranchesMock).toHaveBeenCalledWith(7, { perPage: 15 })
    expect(fetchOrganizationContactsMock).not.toHaveBeenCalled()
  })

  test('lazy-loads the Contactos tab only when selected', async () => {
    render(<OrganizationDetailScreen organizationId={7} />)
    await screen.findByText('EcoRecicla S.A.S.')

    const tabs = screen.getByRole('tablist')
    fireEvent.click(within(tabs).getByRole('tab', { name: 'Contactos' }))

    await act(async () => {})
    expect(fetchOrganizationContactsMock).toHaveBeenCalledWith(7, { perPage: 15 })
  })

  test('saves changes from the Información General form', async () => {
    updateOrganizationMock.mockResolvedValueOnce({ organization: organizationDetail({ legal_name: 'EcoRecicla Actualizada' }) })
    render(<OrganizationDetailScreen organizationId={7} />)
    await screen.findByText('EcoRecicla S.A.S.')

    fireEvent.change(screen.getByLabelText('Razón Social'), { target: { value: 'EcoRecicla Actualizada' } })
    fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }))

    await screen.findByText('Cambios guardados.')
    expect(updateOrganizationMock).toHaveBeenCalledWith(7, expect.objectContaining({ legal_name: 'EcoRecicla Actualizada' }))
  })

  // `organizations.risk_level` tiene DEFAULT 'BAJO' en la migración: una
  // organización que no nació por `store()` llega en mayúscula, y el backend
  // valida contra 'bajo'/'medio'/... -- el formulario debe normalizar al cargar.
  // Nivel de riesgo OPCIONAL (decisión del usuario, 2026-11-02): sin valor se
  // muestra "Sin especificar" (antes caía en "bajo") y se guarda NULL.
  // Misma estructura que el formulario de creación (decisión del usuario,
  // 2026-11-02): "Datos básicos" + secciones en acordeón compartidas
  // (OrganizationAdditionalSections.tsx), cada una con su resumen.
  describe('secciones de información adicional', () => {
    test('arrancan cerradas y resumen los datos de la organización', async () => {
      fetchOrganizationMock.mockResolvedValue({
        organization: organizationDetail({ phone: '6015550000', customer_since: '2026-01-15', contract_expiration_date: '2027-01-15' }),
      })
      render(<OrganizationDetailScreen organizationId={7} />)
      await screen.findByText('EcoRecicla S.A.S.')

      expect(screen.getByText('Datos básicos')).toBeInTheDocument()
      expect(screen.queryByLabelText(/Teléfono/)).not.toBeInTheDocument()
      expect(screen.getByRole('button', { name: /^Contacto/ })).toHaveTextContent('6015550000')
      const commercial = screen.getByRole('button', { name: /^Comercial/ })
      expect(commercial).toHaveTextContent('ACTIVA')
      expect(commercial).toHaveTextContent('15/01/2026')
      expect(commercial).toHaveTextContent('15/01/2027')
      expect(screen.getByRole('button', { name: /^Otros/ })).toHaveTextContent('Organización activa')
    })

    // El detalle no tenía "Cliente Desde" aunque la creación sí lo pedía.
    test('muestra y guarda "Cliente Desde"', async () => {
      fetchOrganizationMock.mockResolvedValue({ organization: organizationDetail({ customer_since: '2026-01-15' }) })
      updateOrganizationMock.mockResolvedValueOnce({ organization: organizationDetail({ customer_since: '2026-02-01' }) })
      render(<OrganizationDetailScreen organizationId={7} />)
      await screen.findByText('EcoRecicla S.A.S.')

      fireEvent.click(screen.getByRole('button', { name: /^Comercial/ }))
      expect(screen.getByLabelText(/Cliente Desde/)).toHaveValue('2026-01-15')
      fireEvent.change(screen.getByLabelText(/Cliente Desde/), { target: { value: '2026-02-01' } })
      fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }))

      await screen.findByText('Cambios guardados.')
      expect(updateOrganizationMock).toHaveBeenCalledWith(7, expect.objectContaining({ customer_since: '2026-02-01' }))
    })
  })

  // Convención de etiquetas (2026-11-03): al editar, Razón Social sigue siendo
  // obligatoria; el correo vuelve a ser opcional (OrganizationController::
  // update() lo devuelve a `nullable`).
  test('marca con * los obligatorios de la edición y no los opcionales', async () => {
    fetchOrganizationMock.mockResolvedValue({ organization: organizationDetail() })
    render(<OrganizationDetailScreen organizationId={7} />)
    await screen.findByText('EcoRecicla S.A.S.')

    expect(screen.getByText('Razón Social', { selector: 'label' })).toHaveAttribute('data-required')
    expect(screen.getByLabelText('Razón Social')).toHaveAttribute('aria-required', 'true')
    expect(screen.getByText('Correo Electrónico', { selector: 'label' })).not.toHaveAttribute('data-required')
    fireEvent.click(screen.getByRole('button', { name: /^Configuración regional/ }))
    expect(screen.getByText('Moneda', { selector: 'label' })).toHaveAttribute('data-required')
    fireEvent.click(screen.getByRole('button', { name: /^Contacto/ }))
    expect(screen.getByText('Sitio Web', { selector: 'label' })).not.toHaveAttribute('data-required')
  })

  // Vaciar un campo opcional y guardar debe BORRARLO: antes se mandaba
  // `undefined`, que JSON omite, y el backend conservaba el valor anterior.
  test('vaciar campos opcionales los borra al guardar (envía null)', async () => {
    fetchOrganizationMock.mockResolvedValue({
      organization: organizationDetail({ website: 'https://eco.co', employee_count: 40, observations: 'Nota', parent_organization_id: 3 }),
    })
    updateOrganizationMock.mockResolvedValueOnce({ organization: organizationDetail() })
    render(<OrganizationDetailScreen organizationId={7} />)
    await screen.findByText('EcoRecicla S.A.S.')

    fireEvent.click(screen.getByRole('button', { name: /^Identificación comercial/ }))
    fireEvent.change(screen.getByLabelText(/Nombre Comercial/), { target: { value: '' } })
    fireEvent.change(screen.getByLabelText(/Número de Empleados/), { target: { value: '' } })
    fireEvent.click(screen.getByRole('button', { name: /^Contacto/ }))
    fireEvent.change(screen.getByLabelText(/Sitio Web/), { target: { value: '' } })
    fireEvent.click(screen.getByRole('button', { name: /^Otros/ }))
    fireEvent.change(screen.getByLabelText(/Observaciones/), { target: { value: '' } })
    fireEvent.click(screen.getByRole('button', { name: /^Comercial/ }))
    fireEvent.click(screen.getByRole('button', { name: 'Quitar' }))
    fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }))

    await screen.findByText('Cambios guardados.')
    expect(updateOrganizationMock).toHaveBeenCalledWith(
      7,
      expect.objectContaining({
        trade_name: null,
        employee_count: null,
        website: null,
        observations: null,
        parent_organization_id: null,
      })
    )
  })

  test('sin nivel de riesgo muestra "Sin especificar" y guarda null', async () => {
    fetchOrganizationMock.mockResolvedValue({ organization: organizationDetail({ risk_level: null }) })
    updateOrganizationMock.mockResolvedValueOnce({ organization: organizationDetail({ risk_level: null }) })
    render(<OrganizationDetailScreen organizationId={7} />)
    await screen.findByText('EcoRecicla S.A.S.')

    fireEvent.click(screen.getByRole('button', { name: /^Comercial/ }))
    expect(screen.getByRole('combobox', { name: /Nivel de Riesgo/ })).toHaveTextContent('Sin especificar')
    const riskCard = screen.getByText('Riesgo actual').closest('[data-slot="card"]') as HTMLElement
    expect(within(riskCard).getByText('Sin especificar')).toBeInTheDocument()
    expect(within(riskCard).queryByText('bajo')).not.toBeInTheDocument()

    fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }))

    await screen.findByText('Cambios guardados.')
    expect(updateOrganizationMock).toHaveBeenCalledWith(7, expect.objectContaining({ risk_level: null }))
  })

  test('normaliza un risk_level en mayúscula antes de guardar', async () => {
    fetchOrganizationMock.mockResolvedValue({ organization: organizationDetail({ risk_level: 'BAJO' }) })
    updateOrganizationMock.mockResolvedValueOnce({ organization: organizationDetail() })
    render(<OrganizationDetailScreen organizationId={7} />)
    await screen.findByText('EcoRecicla S.A.S.')

    fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }))

    await screen.findByText('Cambios guardados.')
    expect(updateOrganizationMock).toHaveBeenCalledWith(7, expect.objectContaining({ risk_level: 'bajo' }))
  })

  test('navigates to /admin/branches/new with organizationId when "Crear Sucursal" is clicked (Sucursales tab)', async () => {
    render(<OrganizationDetailScreen organizationId={7} />)
    await screen.findByText('EcoRecicla S.A.S.')

    fireEvent.click(screen.getByRole('button', { name: '+ Crear Sucursal' }))

    expect(pushMock).toHaveBeenCalledWith('/admin/branches/new?organizationId=7')
  })

  // Sucursal principal (decisión del usuario, 2026-11-02): se elige desde esta
  // pestaña, con el mismo control de estrella que los Tipos de Organización.
  describe('sucursal principal', () => {
    function tabBranch(overrides: Partial<Record<string, unknown>> = {}) {
      return {
        id: 42, uuid: 'branch-42', organization_id: 7, branch_type_id: 1, code: null, name: 'Planta Norte',
        status: 'ACTIVE', address: null, phone: null, email: null, environmental_license: null,
        license_expiration_date: null, operational_capacity_kg: null, operational_capacity_liters: null,
        operational_capacity_m3: null, is_active: true, is_primary: false, created_at: '2026-07-01T00:00:00Z',
        branch_type: null, municipality: null, department: null,
        ...overrides,
      }
    }

    test('marca la principal y ofrece marcar como principal solo a las demás activas', async () => {
      fetchOrganizationBranchesMock.mockResolvedValueOnce({
        ...emptyPage,
        data: [
          tabBranch({ id: 1, name: 'Sede Principal', is_primary: true }),
          tabBranch({ id: 2, name: 'Sede Secundaria' }),
          tabBranch({ id: 3, name: 'Sede Inactiva', is_active: false }),
        ],
      })
      render(<OrganizationDetailScreen organizationId={7} />)

      const principalRow = (await screen.findByText('Sede Principal')).closest('tr') as HTMLElement
      expect(within(principalRow).getByText('Principal')).toBeInTheDocument()
      const secondaryRow = screen.getByText('Sede Secundaria').closest('tr') as HTMLElement
      expect(within(secondaryRow).getByRole('button', { name: 'Marcar como principal' })).toBeInTheDocument()
      const inactiveRow = screen.getByText('Sede Inactiva').closest('tr') as HTMLElement
      expect(within(inactiveRow).queryByRole('button', { name: 'Marcar como principal' })).not.toBeInTheDocument()
    })

    test('marcar otra como principal llama a setBranchPrimary y mueve la marca', async () => {
      fetchOrganizationBranchesMock.mockResolvedValueOnce({
        ...emptyPage,
        data: [tabBranch({ id: 1, name: 'Sede Principal', is_primary: true }), tabBranch({ id: 2, name: 'Sede Secundaria' })],
      })
      setBranchPrimaryMock.mockResolvedValueOnce({ branch: tabBranch({ id: 2, name: 'Sede Secundaria', is_primary: true }) })
      render(<OrganizationDetailScreen organizationId={7} />)

      const secondaryRow = (await screen.findByText('Sede Secundaria')).closest('tr') as HTMLElement
      fireEvent.click(within(secondaryRow).getByRole('button', { name: 'Marcar como principal' }))

      await vi.waitFor(() => expect(within(secondaryRow).getByText('Principal')).toBeInTheDocument())
      expect(setBranchPrimaryMock).toHaveBeenCalledWith(2)
      expect(pushMock).not.toHaveBeenCalled()
      const principalRow = screen.getByText('Sede Principal').closest('tr') as HTMLElement
      expect(within(principalRow).getByRole('button', { name: 'Marcar como principal' })).toBeInTheDocument()
      // La Ciudad Principal de la ficha sale de la principal: se recarga.
      expect(fetchOrganizationMock).toHaveBeenCalledTimes(2)
    })
  })

  test('navigates to /admin/branches/{id} when a Sucursales row is clicked', async () => {
    fetchOrganizationBranchesMock.mockResolvedValueOnce({
      ...emptyPage,
      data: [
        {
          id: 42,
          uuid: 'branch-42',
          organization_id: 7,
          branch_type_id: 1,
          code: 'S-001',
          name: 'Planta Norte',
          status: 'ACTIVE',
          address: null,
          phone: null,
          email: null,
          environmental_license: null,
          license_expiration_date: null,
          operational_capacity_kg: null,
          operational_capacity_liters: null,
          operational_capacity_m3: null,
          is_active: true,
          created_at: '2026-07-01T00:00:00Z',
          branch_type: null,
        },
      ],
    })
    render(<OrganizationDetailScreen organizationId={7} />)
    await screen.findByText('EcoRecicla S.A.S.')

    fireEvent.click(await screen.findByText('Planta Norte'))

    expect(pushMock).toHaveBeenCalledWith('/admin/branches/42')
  })

  test('creates a new contact from the Contactos tab', async () => {
    createOrganizationContactMock.mockResolvedValueOnce({ organization_contact: { id: 1 } })
    fetchOrganizationContactsMock.mockResolvedValue(emptyPage)
    render(<OrganizationDetailScreen organizationId={7} />)
    await screen.findByText('EcoRecicla S.A.S.')

    fireEvent.click(within(screen.getByRole('tablist')).getByRole('tab', { name: 'Contactos' }))
    fireEvent.click(await screen.findByRole('button', { name: '+ Crear Contacto' }))

    fireEvent.change(screen.getByLabelText('Número de Documento'), { target: { value: '123456' } })
    fireEvent.change(screen.getByLabelText('Nombres'), { target: { value: 'Ana' } })
    fireEvent.change(screen.getByLabelText('Apellidos'), { target: { value: 'Pérez' } })
    fireEvent.click(screen.getByRole('button', { name: 'Crear Contacto' }))

    await act(async () => {})
    expect(createOrganizationContactMock).toHaveBeenCalledWith(
      7,
      expect.objectContaining({ document_type: 'CC', document_number: '123456', first_name: 'Ana', last_name: 'Pérez' })
    )
  })

  // timeout ampliado -- el debounce real de 300ms de searchContacts() (más
  // el polling de findByRole) puede exceder el default de 5000ms bajo
  // contención de CPU al correr la suite completa en paralelo (flake visto
  // en CI local, no relacionado con la lógica del test).
  test(
    'links an existing contact via searchContacts() from the Contactos tab',
    async () => {
      searchContactsMock.mockResolvedValueOnce({
        ...emptyPage,
        data: [{ id: 9, first_name: 'Carlos', last_name: 'Gómez', document_number: '999', email: null }],
      })
      createOrganizationContactMock.mockResolvedValueOnce({ organization_contact: { id: 2 } })
      render(<OrganizationDetailScreen organizationId={7} />)
      await screen.findByText('EcoRecicla S.A.S.')

      fireEvent.click(within(screen.getByRole('tablist')).getByRole('tab', { name: 'Contactos' }))
      fireEvent.click(await screen.findByRole('button', { name: 'Vincular Contacto Existente' }))
      fireEvent.change(screen.getByLabelText('Buscar contacto'), { target: { value: 'Carlos' } })

      const resultButton = await screen.findByRole('button', { name: /Carlos Gómez/ }, { timeout: 2000 })
      fireEvent.click(resultButton)

      fireEvent.click(screen.getByRole('button', { name: 'Vincular' }))

      await act(async () => {})
      expect(createOrganizationContactMock).toHaveBeenCalledWith(7, expect.objectContaining({ existing_contact_id: 9 }))
    },
    10000
  )

  test('revokes a contact with confirmation from the Contactos tab', async () => {
    fetchOrganizationContactsMock.mockResolvedValue({
      ...emptyPage,
      data: [
        {
          id: 5,
          uuid: 'contact-5',
          document_type: 'CC',
          document_number: '111',
          first_name: 'Luis',
          middle_name: null,
          last_name: 'Ramírez',
          second_last_name: null,
          full_name: 'Luis Ramírez',
          email: null,
          phone: null,
          is_active: true,
          created_at: '2026-07-01T00:00:00Z',
          has_user_account: false,
          organization_contact_id: 55,
          position_title: 'Comercial',
          relationship_type: 'Empleado',
          is_primary: false,
          branch_id: null,
          start_date: null,
          link_is_active: true,
        },
      ],
    })
    revokeOrganizationContactMock.mockResolvedValueOnce({ organization_contact: { id: 55 } })
    render(<OrganizationDetailScreen organizationId={7} />)
    await screen.findByText('EcoRecicla S.A.S.')

    fireEvent.click(within(screen.getByRole('tablist')).getByRole('tab', { name: 'Contactos' }))
    fireEvent.click(await screen.findByRole('button', { name: 'Revocar contacto Luis Ramírez' }))
    fireEvent.click(screen.getByRole('button', { name: 'Confirmar' }))

    await act(async () => {})
    expect(revokeOrganizationContactMock).toHaveBeenCalledWith(7, 55)
  })

  // Spec 015 (T034, US5, FR-009, contracts §3): tolerancia de descargue junto
  // al modo operativo, del rol que trata residuos y del rol SUBGESTOR.
  describe('tolerancia de descargue', () => {
    beforeEach(() => setOrganizationUnloadToleranceMock.mockReset())

    test('la del Gestor se ve junto al modo operativo y se guarda', async () => {
      fetchOrganizationMock.mockResolvedValue({
        organization: organizationDetail({ type: ['Gestor'], gestor_operates_in_platform: true, gestor_unload_tolerance_percent: '2.00' }),
      })
      setOrganizationUnloadToleranceMock.mockResolvedValue({ unload_tolerance_percent: '2.50' })
      render(<OrganizationDetailScreen organizationId={5} />)
      const input = (await screen.findByLabelText('Tolerancia de descargue del Gestor (%)')) as HTMLInputElement
      expect(input.value).toBe('2')
      fireEvent.change(input, { target: { value: '2.5' } })
      fireEvent.click(screen.getByRole('button', { name: 'Guardar tolerancia del Gestor' }))
      await vi.waitFor(() => expect(setOrganizationUnloadToleranceMock).toHaveBeenCalledWith(7, 2, 2.5))
      expect(await screen.findByText('Tolerancia guardada: 2,5 %.')).toBeInTheDocument()
    })

    test('sin configurar avisa que se aplica 0 % y rechaza valores fuera de 0-100', async () => {
      fetchOrganizationMock.mockResolvedValue({
        organization: organizationDetail({ type: ['Gestor'], gestor_operates_in_platform: false, gestor_unload_tolerance_percent: null }),
      })
      render(<OrganizationDetailScreen organizationId={5} />)
      const input = await screen.findByLabelText('Tolerancia de descargue del Gestor (%)')
      expect(screen.getByText(/Sin configurar: se aplica 0 %/)).toBeInTheDocument()
      fireEvent.change(input, { target: { value: '120' } })
      fireEvent.click(screen.getByRole('button', { name: 'Guardar tolerancia del Gestor' }))
      expect(await screen.findByText('Escriba un porcentaje entre 0 y 100, con máximo 2 decimales.')).toBeInTheDocument()
      expect(setOrganizationUnloadToleranceMock).not.toHaveBeenCalled()
    })

    test('el Subgestor tiene su propia tolerancia (aclaración 10)', async () => {
      fetchBusinessRolesMock.mockResolvedValue({
        data: [
          { id: 2, code: 'GESTOR', name: 'Gestor', description: null, sort_order: 2, is_active: true, can_treat_waste: true },
          { id: 4, code: 'SUBGESTOR', name: 'Subgestor', description: null, sort_order: 3, is_active: true, can_treat_waste: false },
        ],
      })
      fetchOrganizationMock.mockResolvedValue({
        organization: organizationDetail({ type: ['Subgestor'], gestor_operates_in_platform: null, subgestor_unload_tolerance_percent: '1.00' }),
      })
      setOrganizationUnloadToleranceMock.mockResolvedValue({ unload_tolerance_percent: null })
      render(<OrganizationDetailScreen organizationId={5} />)
      const input = await screen.findByLabelText('Tolerancia de descargue del Subgestor (%)')
      expect(screen.queryByLabelText('Tolerancia de descargue del Gestor (%)')).not.toBeInTheDocument()
      fireEvent.change(input, { target: { value: '' } })
      fireEvent.click(screen.getByRole('button', { name: 'Guardar tolerancia del Subgestor' }))
      await vi.waitFor(() => expect(setOrganizationUnloadToleranceMock).toHaveBeenCalledWith(7, 4, null))
    })

    test('no aparece en una organización que no trata residuos ni es Subgestor', async () => {
      fetchOrganizationMock.mockResolvedValue({ organization: organizationDetail({ type: ['Generador'], gestor_operates_in_platform: null }) })
      render(<OrganizationDetailScreen organizationId={5} />)
      await screen.findByText('Tipos de Organización')
      expect(screen.queryByLabelText(/Tolerancia de descargue/)).not.toBeInTheDocument()
    })
  })

  // Interruptor Gestor operativo vs. de referencia (Fase 2, 2026-08-15).
  // Gobierna las dos barreras del cruce: a un Gestor de referencia no se le
  // solicita evaluación, y sobre uno operativo no se delega.
  describe('modalidad del Gestor', () => {
    test('no aparece si la organización no trata residuos', async () => {
      // `gestor_operates_in_platform: null` = la marca no le aplica.
      fetchOrganizationMock.mockResolvedValue({
        organization: organizationDetail({ type: ['Generador'], gestor_operates_in_platform: null }),
      })

      render(<OrganizationDetailScreen organizationId={5} />)
      await screen.findByText('Tipos de Organización')

      expect(screen.queryByRole('checkbox', { name: 'Este Gestor opera dentro de EcoLink' })).not.toBeInTheDocument()
    })

    test('un Gestor operativo aparece marcado, con su explicación', async () => {
      fetchOrganizationMock.mockResolvedValue({
        organization: organizationDetail({ type: ['Gestor'], gestor_operates_in_platform: true }),
      })

      render(<OrganizationDetailScreen organizationId={5} />)
      await screen.findByText('Tipos de Organización')

      expect(screen.getByRole('checkbox', { name: 'Este Gestor opera dentro de EcoLink' })).toBeChecked()
      expect(screen.getByText(/resuelven aquí las evaluaciones/i)).toBeInTheDocument()
    })

    test('desmarcarlo lo convierte en Gestor de referencia', async () => {
      fetchOrganizationMock.mockResolvedValue({
        organization: organizationDetail({ type: ['Gestor'], gestor_operates_in_platform: true }),
      })
      setOrganizationGestorOperatingModeMock.mockResolvedValue({ operates_in_platform: false })

      render(<OrganizationDetailScreen organizationId={5} />)
      await screen.findByText('Tipos de Organización')

      fireEvent.click(screen.getByRole('checkbox', { name: 'Este Gestor opera dentro de EcoLink' }))

      // Se aplica sobre el rol que TRATA residuos (id 2), no sobre el primero
      // asignado ni sobre un código asumido.
      await vi.waitFor(() => expect(setOrganizationGestorOperatingModeMock).toHaveBeenCalledWith(7, 2, false))

      expect(await screen.findByText(/Gestor de referencia/i)).toBeInTheDocument()
      expect(screen.getByText(/no se le pueden solicitar evaluaciones/i)).toBeInTheDocument()
    })
  })

  // ---------------------------------------------------------------------
  // Checklist de alta de un Gestor DE REFERENCIA (2026-08-18).
  //
  // Su registro son cuatro pasos repartidos en pantallas distintas, y los hace
  // EcoLink porque el Gestor no tiene usuarios aquí. Cuando alguno faltaba,
  // nada lo decía: el alta a medias solo se descubría del OTRO lado, cuando un
  // Subgestor abría el selector de asignación delegada y salía vacío.
  // ---------------------------------------------------------------------
  describe('checklist de alta del Gestor de referencia', () => {
    const referenceGestor = (overrides: Record<string, unknown> = {}) =>
      organizationDetail({
        type: ['Gestor'],
        gestor_operates_in_platform: false,
        branches_count: 0,
        branch_treatments_count: 0,
        linked_subgestores_count: 0,
        ...overrides,
      })

    test('enumera los tres requisitos que faltan', async () => {
      fetchOrganizationMock.mockResolvedValue({ organization: referenceGestor() })

      render(<OrganizationDetailScreen organizationId={7} />)

      expect(await screen.findByText('Faltan pasos para poder usar este Gestor')).toBeInTheDocument()
      expect(screen.getByText('Sede registrada')).toBeInTheDocument()
      expect(screen.getByText('Tratamiento registrado')).toBeInTheDocument()
      expect(screen.getByText('Subgestor vinculado')).toBeInTheDocument()
    })

    // El punto del checklist: decir por qué importa, no solo que falta.
    test('explica la consecuencia de dejarlo a medias', async () => {
      fetchOrganizationMock.mockResolvedValue({ organization: referenceGestor() })

      render(<OrganizationDetailScreen organizationId={7} />)
      await screen.findByText('Faltan pasos para poder usar este Gestor')

      expect(screen.getByText(/ningún Subgestor podrá registrarle una asignación delegada/i)).toBeInTheDocument()
    })

    test('cada paso pendiente lleva a la pantalla que lo resuelve, con la organización ya elegida', async () => {
      fetchOrganizationMock.mockResolvedValue({ organization: referenceGestor() })

      render(<OrganizationDetailScreen organizationId={7} />)
      await screen.findByText('Faltan pasos para poder usar este Gestor')

      fireEvent.click(screen.getByRole('button', { name: 'Registrar sede' }))
      expect(pushMock).toHaveBeenCalledWith('/admin/branches/new?organizationId=7')

      fireEvent.click(screen.getByRole('button', { name: 'Registrar tratamiento' }))
      expect(pushMock).toHaveBeenCalledWith('/admin/branch-treatments/new?organizationId=7')

      fireEvent.click(screen.getByRole('button', { name: 'Vincular Subgestor' }))
      expect(pushMock).toHaveBeenCalledWith('/admin/subgestor-gestor-relationships')
    })

    // Lo ya hecho se marca, pero sin botón: no hay nada que resolver ahí.
    test('marca lo ya cumplido y solo ofrece acción sobre lo pendiente', async () => {
      fetchOrganizationMock.mockResolvedValue({ organization: referenceGestor({ branches_count: 1 }) })

      render(<OrganizationDetailScreen organizationId={7} />)
      await screen.findByText('Faltan pasos para poder usar este Gestor')

      expect(screen.queryByRole('button', { name: 'Registrar sede' })).not.toBeInTheDocument()
      expect(screen.getByRole('button', { name: 'Registrar tratamiento' })).toBeInTheDocument()
    })

    test('desaparece cuando el alta queda completa', async () => {
      fetchOrganizationMock.mockResolvedValue({
        organization: referenceGestor({ branches_count: 1, branch_treatments_count: 1, linked_subgestores_count: 1 }),
      })

      render(<OrganizationDetailScreen organizationId={7} />)
      await screen.findByText('Tipos de Organización')

      expect(screen.queryByText('Faltan pasos para poder usar este Gestor')).not.toBeInTheDocument()
    })

    // A un Gestor OPERATIVO no le aplica: sus propios usuarios registran sus
    // sedes y tratamientos, EcoLink no tiene por qué completárselo.
    test('no aparece para un Gestor operativo, aunque le falte todo', async () => {
      fetchOrganizationMock.mockResolvedValue({
        organization: referenceGestor({ gestor_operates_in_platform: true }),
      })

      render(<OrganizationDetailScreen organizationId={7} />)
      await screen.findByText('Tipos de Organización')

      expect(screen.queryByText('Faltan pasos para poder usar este Gestor')).not.toBeInTheDocument()
    })
  })

  // Tipo de Organización Primario (2026-09-28) -- cuando una organización
  // tiene varios tipos ACTIVOS a la vez, uno es el primario
  // (`primary_business_role_id`, matcheado contra el catálogo de
  // fetchBusinessRoles()). Usado en el sidebar combinado con el rol del
  // usuario (ver roleLabel.ts) -- aquí se cierra el gap de que antes no
  // había forma de verlo ni cambiarlo desde el admin.
  describe('tipo de organización primario', () => {
    test('distingue visualmente el tipo primario cuando hay 2+ tipos activos', async () => {
      fetchOrganizationMock.mockResolvedValue({
        organization: organizationDetail({ type: ['Generador', 'Gestor'], primary_business_role_id: 2 }),
      })

      render(<OrganizationDetailScreen organizationId={7} />)
      await screen.findByText('EcoRecicla S.A.S.')

      const gestorCheckbox = await screen.findByRole('checkbox', { name: 'Gestor' })
      const gestorRow = gestorCheckbox.closest('div') as HTMLElement
      expect(within(gestorRow).getByText('Principal')).toBeInTheDocument()

      const generadorCheckbox = screen.getByRole('checkbox', { name: 'Generador' })
      const generadorRow = generadorCheckbox.closest('div') as HTMLElement
      expect(within(generadorRow).queryByText('Principal')).not.toBeInTheDocument()
      expect(within(generadorRow).getByRole('button', { name: 'Marcar como principal' })).toBeInTheDocument()
    })

    test('marcar como principal un tipo que no es el actual llama a setPrimaryBusinessRoleForOrganization', async () => {
      setPrimaryBusinessRoleForOrganizationMock.mockResolvedValueOnce({ message: 'ok' })
      fetchOrganizationMock.mockResolvedValue({
        organization: organizationDetail({ type: ['Generador', 'Gestor'], primary_business_role_id: 2 }),
      })

      render(<OrganizationDetailScreen organizationId={7} />)
      await screen.findByText('EcoRecicla S.A.S.')

      fireEvent.click(await screen.findByRole('button', { name: 'Marcar como principal' }))

      await act(async () => {})
      expect(setPrimaryBusinessRoleForOrganizationMock).toHaveBeenCalledWith(7, 1)
    })

    test('no muestra el control de principal cuando solo hay un tipo activo', async () => {
      render(<OrganizationDetailScreen organizationId={7} />)
      await screen.findByText('EcoRecicla S.A.S.')

      // `span`: la marca del tipo, no el encabezado "Principal" de la tabla
      // de Sucursales (sin sucursales en este fixture, no hay estrellas ahí).
      expect(screen.queryByText('Principal', { selector: 'span' })).not.toBeInTheDocument()
      expect(screen.queryByRole('button', { name: 'Marcar como principal' })).not.toBeInTheDocument()
    })
  })
})
