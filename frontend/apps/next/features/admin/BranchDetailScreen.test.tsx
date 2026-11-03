import { act, fireEvent, render, screen, within } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { BranchDetailScreen } from './BranchDetailScreen'

const fetchBranchMock = vi.fn()
const fetchBranchTypesMock = vi.fn()
const fetchCountriesMock = vi.fn()
const fetchDepartmentsMock = vi.fn()
const fetchMunicipalitiesMock = vi.fn()
const fetchLocalitiesMock = vi.fn()
const updateBranchMock = vi.fn()
const activateBranchMock = vi.fn()
const deactivateBranchMock = vi.fn()
const fetchBranchUsersMock = vi.fn()
const fetchBranchContactsMock = vi.fn()
const fetchBranchActivityMock = vi.fn()
const fetchBranchLocationsMock = vi.fn()
const fetchBranchTreatmentsMock = vi.fn()
const pushMock = vi.fn()

vi.mock('next/navigation', () => ({
  useRouter: () => ({ push: pushMock }),
}))

vi.mock('app/features/admin/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/api')>()
  return {
    ...actual,
    fetchBranch: (...args: unknown[]) => fetchBranchMock(...args),
    fetchBranchTypes: (...args: unknown[]) => fetchBranchTypesMock(...args),
    fetchCountries: (...args: unknown[]) => fetchCountriesMock(...args),
    fetchDepartments: (...args: unknown[]) => fetchDepartmentsMock(...args),
    fetchMunicipalities: (...args: unknown[]) => fetchMunicipalitiesMock(...args),
    fetchLocalities: (...args: unknown[]) => fetchLocalitiesMock(...args),
    updateBranch: (...args: unknown[]) => updateBranchMock(...args),
    activateBranch: (...args: unknown[]) => activateBranchMock(...args),
    deactivateBranch: (...args: unknown[]) => deactivateBranchMock(...args),
    fetchBranchUsers: (...args: unknown[]) => fetchBranchUsersMock(...args),
    fetchBranchContacts: (...args: unknown[]) => fetchBranchContactsMock(...args),
    fetchBranchActivity: (...args: unknown[]) => fetchBranchActivityMock(...args),
    fetchBranchLocations: (...args: unknown[]) => fetchBranchLocationsMock(...args),
    fetchBranchTreatments: (...args: unknown[]) => fetchBranchTreatmentsMock(...args),
  }
})

const useRequireAuthMock = vi.fn((_permission?: string) => ({ user: { id: 1 }, isLoading: false, isAuthorized: true }))

vi.mock('app/provider/auth', () => ({
  useRequireAuth: (permission?: string) => useRequireAuthMock(permission),
  // `BranchLocationsPanel` (tab "Muelles") usa `useAuth()` directamente para
  // gatear sus propios controles de escritura -- se deriva del mismo mock de
  // `useRequireAuth` para no duplicar el estado de `user` en 2 mocks.
  useAuth: () => useRequireAuthMock(),
}))

const emptyPage = { data: [], current_page: 1, last_page: 1, total: 0, per_page: 15 }

function branchDetail(overrides: Partial<Record<string, unknown>> = {}) {
  return {
    id: 10,
    uuid: 'branch-10',
    tenant_organization_id: 1,
    organization_id: 1,
    branch_type_id: 1,
    code: 'S-001',
    name: 'Planta Norte',
    status: 'ACTIVE',
    // Dirección completa (obligatoria desde 2026-11-02): Agua de Dios no tiene
    // localidades, así que la localidad no aplica.
    country_id: 1,
    department_id: 5,
    municipality_id: 20,
    locality_id: null,
    is_primary: false,
    address: 'Calle 1 # 2-3',
    phone: null,
    email: null,
    environmental_license: null,
    license_expiration_date: null,
    operational_capacity_kg: null,
    operational_capacity_liters: null,
    operational_capacity_m3: null,
    observations: null,
    is_active: true,
    created_at: '2026-07-01T00:00:00Z',
    updated_at: '2026-07-01T00:00:00Z',
    organization: { id: 1, legal_name: 'EcoRecicla S.A.S.' },
    branch_type: { id: 1, uuid: 'bt-1', code: 'OPS', name: 'Operativa', category: 'A', is_logistics: false, is_storage: false, is_treatment: false, is_dispatch: false, sort_order: 1, is_active: true, created_at: '', updated_at: '' },
    country: { id: 1, uuid: 'c-1', iso_code: 'CO', name: 'Colombia', is_active: true, created_at: '', updated_at: '' },
    department: null,
    municipality: null,
    locality: null,
    created_by: { id: 1, username: 'admin' },
    updated_by: null,
    users_count: 4,
    ...overrides,
  }
}

describe('BranchDetailScreen', () => {
  beforeEach(() => {
    fetchBranchMock.mockResolvedValue({ branch: branchDetail() })
    fetchBranchTypesMock.mockResolvedValue({
      ...emptyPage,
      data: [{ id: 1, uuid: 'bt-1', code: 'OPS', name: 'Operativa', category: 'A', is_logistics: false, is_storage: false, is_treatment: false, is_dispatch: false, sort_order: 1, is_active: true, created_at: '', updated_at: '' }],
    })
    fetchCountriesMock.mockResolvedValue({ ...emptyPage, data: [{ id: 1, uuid: 'c-1', iso_code: 'CO', name: 'Colombia', is_active: true, created_at: '', updated_at: '' }] })
    fetchDepartmentsMock.mockResolvedValue({ ...emptyPage, data: [{ id: 5, uuid: 'd-5', country_id: 1, dane_code: '11', name: 'Cundinamarca', is_active: true, created_at: '', updated_at: '' }] })
    fetchMunicipalitiesMock.mockResolvedValue({
      ...emptyPage,
      data: [{ id: 20, uuid: 'm-20', department_id: 5, codigo_dane: '25001', name: 'Agua de Dios', is_active: true, created_at: '', updated_at: '' }],
    })
    fetchLocalitiesMock.mockResolvedValue(emptyPage)
    fetchBranchUsersMock.mockResolvedValue(emptyPage)
    fetchBranchContactsMock.mockResolvedValue(emptyPage)
    fetchBranchActivityMock.mockResolvedValue(emptyPage)
    fetchBranchTreatmentsMock.mockResolvedValue({ ...emptyPage, kpis: { total: 0, active: 0, inactive: 0 } })
    fetchBranchLocationsMock.mockResolvedValue(emptyPage)
  })

  afterEach(() => {
    fetchBranchMock.mockReset()
    fetchBranchTypesMock.mockReset()
    fetchCountriesMock.mockReset()
    fetchDepartmentsMock.mockReset()
    fetchMunicipalitiesMock.mockReset()
    fetchLocalitiesMock.mockReset()
    updateBranchMock.mockReset()
    activateBranchMock.mockReset()
    deactivateBranchMock.mockReset()
    fetchBranchUsersMock.mockReset()
    fetchBranchContactsMock.mockReset()
    fetchBranchActivityMock.mockReset()
    fetchBranchLocationsMock.mockReset()
    useRequireAuthMock.mockClear()
  })

  test('requires the branches.read permission via useRequireAuth', async () => {
    render(<BranchDetailScreen branchId={10} />)
    await screen.findByText('Planta Norte')

    expect(useRequireAuthMock).toHaveBeenCalledWith('branches.read')
  })

  test('shows the header with status badge, branch type badge and organization', async () => {
    render(<BranchDetailScreen branchId={10} />)

    const title = await screen.findByText('Planta Norte')
    const headerCard = title.closest('[data-slot="card"]') as HTMLElement
    expect(within(headerCard).getByText('Activa')).toBeInTheDocument()
    expect(within(headerCard).getByText('Operativa')).toBeInTheDocument()
    expect(within(headerCard).getByText(/EcoRecicla S\.A\.S\./)).toBeInTheDocument()
  })

  test('shows the sidebar summary with the real users_count', async () => {
    render(<BranchDetailScreen branchId={10} />)

    await screen.findByText('Planta Norte')
    const summaryHeading = screen.getByText('Resumen')
    const summaryCard = summaryHeading.closest('[data-slot="card"]') as HTMLElement
    expect(within(summaryCard).getByText('Usuarios')).toBeInTheDocument()
    expect(within(summaryCard).getByText('4')).toBeInTheDocument()
  })

  test('toggles active state', async () => {
    deactivateBranchMock.mockResolvedValueOnce({ branch: { ...branchDetail(), is_active: false, status: 'INACTIVE' } })
    render(<BranchDetailScreen branchId={10} />)
    await screen.findByText('Planta Norte')

    fireEvent.click(screen.getByRole('button', { name: 'Inactivar' }))

    await screen.findByRole('button', { name: 'Activar' })
    expect(deactivateBranchMock).toHaveBeenCalledWith(10)
  })

  // La sede tiene un solo control visible, "Sucursal activa": `status` se
  // deriva de `is_active` en el backend y no se pide ni se envía (decisión del
  // usuario, 2026-11-02, UX-12 abierto).
  test('no muestra el select de Estado y no envía status al guardar', async () => {
    updateBranchMock.mockResolvedValueOnce({ branch: branchDetail() })
    render(<BranchDetailScreen branchId={10} />)
    await screen.findByText('Planta Norte')

    expect(screen.queryByLabelText('Estado')).not.toBeInTheDocument()
    expect(screen.getByRole('checkbox', { name: 'Sucursal activa' })).toBeInTheDocument()

    fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }))

    await screen.findByText('Cambios guardados.')
    expect(updateBranchMock.mock.calls[0][1]).not.toHaveProperty('status')
  })

  // Sucursal principal (decisión del usuario, 2026-11-02): checkbox junto a
  // "Sucursal activa". La principal no se desmarca (se marca otra) y una
  // sede inactiva no puede serlo.
  describe('sucursal principal', () => {
    test('la principal aparece marcada y bloqueada', async () => {
      fetchBranchMock.mockResolvedValue({ branch: branchDetail({ is_primary: true }) })
      render(<BranchDetailScreen branchId={10} />)
      await screen.findByText('Planta Norte')

      const checkbox = screen.getByRole('checkbox', { name: 'Sucursal principal' })
      expect(checkbox).toHaveAttribute('aria-checked', 'true')
      expect(checkbox).toHaveAttribute('aria-disabled', 'true')
      expect(screen.getByText(/marca otra sucursal como principal/i)).toBeInTheDocument()
    })

    test('marcar una sede no principal envía is_primary al guardar', async () => {
      updateBranchMock.mockResolvedValueOnce({ branch: branchDetail({ is_primary: true }) })
      render(<BranchDetailScreen branchId={10} />)
      await screen.findByText('Planta Norte')

      fireEvent.click(screen.getByRole('checkbox', { name: 'Sucursal principal' }))
      fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }))

      await screen.findByText('Cambios guardados.')
      expect(updateBranchMock).toHaveBeenCalledWith(10, expect.objectContaining({ is_primary: true }))
    })

    test('sin marcarla no envía is_primary', async () => {
      updateBranchMock.mockResolvedValueOnce({ branch: branchDetail() })
      render(<BranchDetailScreen branchId={10} />)
      await screen.findByText('Planta Norte')

      fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }))

      await screen.findByText('Cambios guardados.')
      expect(updateBranchMock.mock.calls[0][1]).not.toHaveProperty('is_primary')
    })

    test('una sede inactiva no puede marcarse como principal', async () => {
      fetchBranchMock.mockResolvedValue({ branch: branchDetail({ is_active: false, status: 'INACTIVE' }) })
      render(<BranchDetailScreen branchId={10} />)
      await screen.findByText('Planta Norte')

      expect(screen.getByRole('checkbox', { name: 'Sucursal principal' })).toHaveAttribute('aria-disabled', 'true')
    })
  })

  // Mismas secciones que la creación (decisión del usuario, 2026-11-02):
  // "Datos básicos" y "Ubicación" a la vista, lo opcional en un acordeón.
  describe('secciones', () => {
    test('Datos básicos y Ubicación a la vista; lo opcional cerrado y resumido', async () => {
      fetchBranchMock.mockResolvedValue({ branch: branchDetail({ code: 'S-001', phone: '6015550000' }) })
      render(<BranchDetailScreen branchId={10} />)
      await screen.findByText('Planta Norte')

      expect(screen.getByText('Datos básicos')).toBeInTheDocument()
      expect(screen.getByText('Ubicación')).toBeInTheDocument()
      expect(screen.queryByLabelText(/Teléfono/)).not.toBeInTheDocument()
      const contact = screen.getByRole('button', { name: /^Identificación y contacto/ })
      expect(contact).toHaveTextContent('Código S-001')
      expect(contact).toHaveTextContent('6015550000')
    })

    // Antes el detalle mostraba siempre licencia y capacidad, aunque la
    // creación (y el backend) solo las aplican según el tipo de organización.
    test('un Generador no ve licencia ambiental ni capacidad', async () => {
      fetchBranchMock.mockResolvedValue({
        branch: branchDetail({ organization: { id: 1, legal_name: 'EcoRecicla S.A.S.', business_role_codes: ['GENERATOR'] } }),
      })
      render(<BranchDetailScreen branchId={10} />)
      await screen.findByText('Planta Norte')

      expect(screen.queryByRole('button', { name: /^Licencia ambiental/ })).not.toBeInTheDocument()
      expect(screen.queryByRole('button', { name: /^Capacidad operativa/ })).not.toBeInTheDocument()
    })

    test('un Gestor ve licencia ambiental y capacidad', async () => {
      fetchBranchMock.mockResolvedValue({
        branch: branchDetail({ organization: { id: 1, legal_name: 'EcoRecicla S.A.S.', business_role_codes: ['GESTOR'] } }),
      })
      render(<BranchDetailScreen branchId={10} />)
      await screen.findByText('Planta Norte')

      expect(screen.getByRole('button', { name: /^Licencia ambiental/ })).toBeInTheDocument()
      expect(screen.getByRole('button', { name: /^Capacidad operativa/ })).toBeInTheDocument()
    })
  })

  test('el badge del encabezado sigue a is_active, no a status', async () => {
    fetchBranchMock.mockResolvedValue({ branch: branchDetail({ status: 'SUSPENDED', is_active: true }) })
    render(<BranchDetailScreen branchId={10} />)

    const title = await screen.findByText('Planta Norte')
    const headerCard = title.closest('[data-slot="card"]') as HTMLElement
    expect(within(headerCard).getByText('Activa')).toBeInTheDocument()
    expect(within(headerCard).queryByText('Suspendida')).not.toBeInTheDocument()
  })

  test('cascades País -> Departamento, loading departments for the branch country', async () => {
    render(<BranchDetailScreen branchId={10} />)
    await screen.findByText('Planta Norte')

    expect(fetchDepartmentsMock).toHaveBeenCalledWith(expect.objectContaining({ countryId: 1 }))
  })

  test('lazy-loads the Usuarios tab data only once opened', async () => {
    render(<BranchDetailScreen branchId={10} />)
    await screen.findByText('Planta Norte')

    expect(fetchBranchUsersMock).toHaveBeenCalledWith(10, { perPage: 15 })
    expect(fetchBranchContactsMock).not.toHaveBeenCalled()
  })

  test('lazy-loads the Contactos tab only when selected', async () => {
    render(<BranchDetailScreen branchId={10} />)
    await screen.findByText('Planta Norte')

    const tabs = screen.getByRole('tablist')
    fireEvent.click(within(tabs).getByRole('tab', { name: 'Contactos' }))

    await act(async () => {})
    expect(fetchBranchContactsMock).toHaveBeenCalledWith(10, { perPage: 15 })
  })

  test('saves changes from the Información General form', async () => {
    updateBranchMock.mockResolvedValueOnce({ branch: branchDetail({ name: 'Planta Norte Actualizada' }) })
    render(<BranchDetailScreen branchId={10} />)
    await screen.findByText('Planta Norte')

    fireEvent.change(screen.getByLabelText('Nombre'), { target: { value: 'Planta Norte Actualizada' } })
    fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }))

    await screen.findByText('Cambios guardados.')
    expect(updateBranchMock).toHaveBeenCalledWith(10, expect.objectContaining({ name: 'Planta Norte Actualizada' }))
  })

  // `BranchController::update()` toma el valor GUARDADO para cualquier campo
  // geográfico ausente del payload: si "Sin especificar" se omitiera, una
  // localidad de Bogotá ya guardada seguiría viva al cambiar de municipio y el
  // backend respondería "La localidad indicada no pertenece al municipio
  // seleccionado". Vaciar un nivel tiene que viajar como `null` explícito.
  test('envía locality_id null explícito cuando el municipio no tiene localidades', async () => {
    updateBranchMock.mockResolvedValueOnce({ branch: branchDetail() })
    render(<BranchDetailScreen branchId={10} />)
    await screen.findByText('Planta Norte')

    fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }))

    await screen.findByText('Cambios guardados.')
    expect(updateBranchMock).toHaveBeenCalledWith(
      10,
      expect.objectContaining({ country_id: 1, department_id: 5, municipality_id: 20, locality_id: null }),
    )
  })

  // Dirección completa OBLIGATORIA también al editar (decisión del usuario,
  // 2026-11-02): país, departamento, municipio, localidad cuando el municipio
  // tiene, y dirección. Una sede vieja incompleta no se guarda hasta
  // completarla.
  describe('dirección obligatoria', () => {
    test('una sede incompleta no se guarda y señala cada campo faltante', async () => {
      fetchBranchMock.mockResolvedValue({
        branch: branchDetail({ department_id: null, municipality_id: null, address: null }),
      })
      render(<BranchDetailScreen branchId={10} />)
      await screen.findByText('Planta Norte')

      fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }))

      expect(await screen.findByText('Selecciona un departamento.')).toBeInTheDocument()
      expect(screen.getByText('Selecciona un municipio.')).toBeInTheDocument()
      expect(screen.getByText('Ingresa una dirección.')).toBeInTheDocument()
      expect(updateBranchMock).not.toHaveBeenCalled()
    })

    test('exige localidad si el municipio tiene localidades', async () => {
      fetchBranchMock.mockResolvedValue({ branch: branchDetail({ municipality_id: 30 }) })
      fetchMunicipalitiesMock.mockResolvedValue({
        ...emptyPage,
        data: [{ id: 30, uuid: 'm-30', department_id: 5, codigo_dane: '11001', name: 'Bogotá D.C.', is_active: true, created_at: '', updated_at: '' }],
      })
      fetchLocalitiesMock.mockResolvedValue({
        ...emptyPage,
        data: [{ id: 40, uuid: 'l-40', municipality_id: 30, name: 'Chapinero', is_active: true, created_at: '', updated_at: '' }],
      })
      render(<BranchDetailScreen branchId={10} />)
      await screen.findByText('Planta Norte')
      await screen.findByRole('combobox', { name: 'Localidad' })
      expect(screen.getByText('Localidad', { selector: 'label' })).toHaveAttribute('data-required')

      fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }))

      expect(await screen.findByText('Selecciona una localidad.')).toBeInTheDocument()
      expect(updateBranchMock).not.toHaveBeenCalled()
    })

    test('la localidad no aparece si el municipio no tiene localidades', async () => {
      render(<BranchDetailScreen branchId={10} />)
      await screen.findByText('Planta Norte')
      await vi.waitFor(() => expect(fetchLocalitiesMock).toHaveBeenCalled())

      expect(screen.queryByRole('combobox', { name: /Localidad/ })).not.toBeInTheDocument()
    })

    test('país, departamento, municipio y dirección se marcan como obligatorios (*)', async () => {
      render(<BranchDetailScreen branchId={10} />)
      await screen.findByText('Planta Norte')

      for (const label of ['País', 'Departamento', 'Municipio', 'Dirección', 'Nombre', 'Tipo de Sucursal']) {
        expect(screen.getByText(label, { selector: 'label' })).toHaveAttribute('data-required')
      }
      expect(screen.getByLabelText('Nombre')).toHaveAttribute('aria-required', 'true')
      // Sin localidades en el municipio, la Localidad ni se pinta ni se exige.
      expect(screen.queryByText('Localidad', { selector: 'label' })).not.toBeInTheDocument()
      fireEvent.click(screen.getByRole('button', { name: /^Identificación y contacto/ }))
      expect(screen.getByText('Teléfono', { selector: 'label' })).not.toHaveAttribute('data-required')
    })
  })

  test('hides the "Muelles" tab without branch_locations.read', async () => {
    render(<BranchDetailScreen branchId={10} />)
    await screen.findByText('Planta Norte')

    expect(screen.queryByRole('tab', { name: 'Muelles' })).not.toBeInTheDocument()
  })

  test('shows the "Muelles" tab and lists its docks when the actor has branch_locations.read', async () => {
    useRequireAuthMock.mockImplementation(() => ({
      user: { id: 1, permissions: ['branches.read', 'branch_locations.read'] },
      isLoading: false,
      isAuthorized: true,
    }))
    fetchBranchLocationsMock.mockResolvedValue({
      ...emptyPage,
      data: [{ id: 8, uuid: 'bl-8', tenant_organization_id: 1, branch_id: 10, code: 'M1', name: 'Muelle 1', is_active: true, created_at: '', updated_at: '' }],
    })
    render(<BranchDetailScreen branchId={10} />)
    await screen.findByText('Planta Norte')

    const tabs = screen.getByRole('tablist')
    fireEvent.click(within(tabs).getByRole('tab', { name: 'Muelles' }))

    expect(await screen.findByText('M1')).toBeInTheDocument()
    expect(fetchBranchLocationsMock).toHaveBeenCalledWith(expect.objectContaining({ branchId: 10 }))
  })

  // Pestaña "Tratamientos" (2026-08-18). Antes solo existía el listado global
  // del sidebar: registrar un tratamiento obligaba a salir de la sede y volver
  // a buscar organización y sede a mano. Era el paso que más fácil se olvidaba
  // al dar de alta un Gestor de referencia, y sin él no hay nada que asignarle
  // a un residuo.
  describe('pestaña Tratamientos', () => {
    const withTreatmentPermissions = (permissions: string[]) =>
      useRequireAuthMock.mockImplementation(() => ({
        user: { id: 1, permissions: ['branches.read', ...permissions] },
        isLoading: false,
        isAuthorized: true,
      }))

    test('no aparece sin branch_treatments.read', async () => {
      render(<BranchDetailScreen branchId={10} />)
      await screen.findByText('Planta Norte')

      expect(screen.queryByRole('tab', { name: 'Tratamientos' })).not.toBeInTheDocument()
    })

    test('lista los tratamientos de ESTA sede, no los de toda la organización', async () => {
      withTreatmentPermissions(['branch_treatments.read'])
      fetchBranchTreatmentsMock.mockResolvedValue({
        ...emptyPage,
        kpis: { total: 1, active: 1, inactive: 0 },
        data: [
          {
            id: 3,
            uuid: 'bt-3',
            organization_id: 1,
            branch_id: 10,
            treatment_id: 4,
            internal_code: 'TR-01',
            operational_name: 'Celda de seguridad',
            is_active: true,
            treatment: { id: 4, code: 'D5', name: 'Relleno de seguridad' },
          },
        ],
      })

      render(<BranchDetailScreen branchId={10} />)
      await screen.findByText('Planta Norte')
      fireEvent.click(within(screen.getByRole('tablist')).getByRole('tab', { name: 'Tratamientos' }))

      expect(await screen.findByText('TR-01')).toBeInTheDocument()
      expect(screen.getByText('Relleno de seguridad')).toBeInTheDocument()
      expect(fetchBranchTreatmentsMock).toHaveBeenCalledWith(expect.objectContaining({ branchId: 10 }))
    })

    test('dice que no hay tratamientos en vez de dejar la tabla vacía', async () => {
      withTreatmentPermissions(['branch_treatments.read'])

      render(<BranchDetailScreen branchId={10} />)
      await screen.findByText('Planta Norte')
      fireEvent.click(within(screen.getByRole('tablist')).getByRole('tab', { name: 'Tratamientos' }))

      expect(await screen.findByText('Esta sucursal no tiene tratamientos registrados.')).toBeInTheDocument()
    })

    // Leer no habilita crear: es el mismo criterio del resto del proyecto.
    test('el botón de crear exige branch_treatments.create', async () => {
      withTreatmentPermissions(['branch_treatments.read'])

      render(<BranchDetailScreen branchId={10} />)
      await screen.findByText('Planta Norte')
      fireEvent.click(within(screen.getByRole('tablist')).getByRole('tab', { name: 'Tratamientos' }))
      await screen.findByText('Esta sucursal no tiene tratamientos registrados.')

      expect(screen.queryByRole('button', { name: '+ Nuevo Tratamiento' })).not.toBeInTheDocument()
    })

    // Lleva organización Y sede: sin eso el formulario obliga a buscarlas otra
    // vez, que es justo lo que hacía que este paso se olvidara.
    test('crear lleva la organización y la sede ya elegidas', async () => {
      withTreatmentPermissions(['branch_treatments.read', 'branch_treatments.create'])

      render(<BranchDetailScreen branchId={10} />)
      await screen.findByText('Planta Norte')
      fireEvent.click(within(screen.getByRole('tablist')).getByRole('tab', { name: 'Tratamientos' }))

      fireEvent.click(await screen.findByRole('button', { name: '+ Nuevo Tratamiento' }))

      expect(pushMock).toHaveBeenCalledWith('/admin/branch-treatments/new?organizationId=1&branchId=10')
    })
  })
})
