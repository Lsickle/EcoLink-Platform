import { act, fireEvent, render, screen } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { ApiValidationError } from 'app/features/admin/api'
import { CreateBranchForm } from './CreateBranchForm'

const createBranchMock = vi.fn()
const fetchBranchTypesMock = vi.fn()
const fetchCountriesMock = vi.fn()
const fetchDepartmentsMock = vi.fn()
const fetchMunicipalitiesMock = vi.fn()
const fetchLocalitiesMock = vi.fn()
const searchOrganizationsMock = vi.fn()
const fetchOrganizationMock = vi.fn()
const searchGeocodingMock = vi.fn()
const pushMock = vi.fn()
let searchParams = new URLSearchParams()

vi.mock('app/features/admin/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/api')>()
  return {
    ...actual,
    createBranch: (...args: unknown[]) => createBranchMock(...args),
    fetchBranchTypes: (...args: unknown[]) => fetchBranchTypesMock(...args),
    fetchCountries: (...args: unknown[]) => fetchCountriesMock(...args),
    fetchDepartments: (...args: unknown[]) => fetchDepartmentsMock(...args),
    fetchMunicipalities: (...args: unknown[]) => fetchMunicipalitiesMock(...args),
    fetchLocalities: (...args: unknown[]) => fetchLocalitiesMock(...args),
    searchOrganizations: (...args: unknown[]) => searchOrganizationsMock(...args),
    fetchOrganization: (...args: unknown[]) => fetchOrganizationMock(...args),
    searchGeocoding: (...args: unknown[]) => searchGeocodingMock(...args),
  }
})

// Spec 012b (T058): el mapa se prueba por props y callbacks.
vi.mock('@/features/admin/maps/GeoMap', async () => {
  const { GeoMapMock } = await import('../../test/mocks/GeoMapMock')
  return { GeoMap: GeoMapMock }
})

vi.mock('next/navigation', () => ({
  useRouter: () => ({ push: pushMock }),
  useSearchParams: () => searchParams,
}))

let currentUser: { id: number; is_platform_staff: boolean; organization_business_roles?: string[] } | null = { id: 1, is_platform_staff: false }

vi.mock('app/provider/auth', () => ({
  useAuth: () => ({ user: currentUser, isLoading: false, refresh: vi.fn(), logout: vi.fn() }),
  useRequireAuth: () => ({ isAuthorized: true, user: currentUser, isLoading: false }),
}))

const emptyPage = { data: [], current_page: 1, last_page: 1, total: 0, per_page: 15 }

// Selects encadenados (País -> Departamento -> Municipio -> Localidad)
// requieren `pointerdown` además de `click` para que Base UI Select
// (`@base-ui/react/select`) confirme la selección de forma confiable en
// jsdom cuando se abre un segundo Select justo después de cerrar el
// anterior -- mismo patrón ya usado en LocalitiesListScreen.test.tsx.
async function selectOption(option: HTMLElement) {
  await act(async () => {
    fireEvent.pointerDown(option)
    fireEvent.click(option)
  })
}

const aguaDeDios = { id: 20, uuid: 'm-20', department_id: 5, codigo_dane: '25001', name: 'Agua de Dios', is_active: true, created_at: '', updated_at: '' }

// País, departamento y municipio son obligatorios desde 2026-11-02 (decisión
// del usuario). País ya queda en Colombia por defecto; esto elige el resto.
async function fillGeography() {
  await vi.waitFor(() => expect(fetchDepartmentsMock).toHaveBeenCalled())
  fireEvent.click(await screen.findByRole('combobox', { name: /departamento/i }))
  await selectOption(await screen.findByRole('option', { name: 'Cundinamarca' }))
  fireEvent.click(await screen.findByRole('combobox', { name: /municipio/i }))
  await selectOption(await screen.findByRole('option', { name: 'Agua de Dios' }))
  await vi.waitFor(() => expect(fetchLocalitiesMock).toHaveBeenCalled())
}

// Formulario en secciones (decisión del usuario, 2026-11-02): "Datos básicos"
// y "Ubicación" a la vista; código, contacto, licencia, capacidad y
// observaciones en un acordeón cerrado (BranchFormSections.tsx).
function openSection(title: string) {
  fireEvent.click(screen.getByRole('button', { name: new RegExp(`^${title}`) }))
}

function fillCode(value: string) {
  openSection('Identificación y contacto')
  fireEvent.change(screen.getByLabelText(/código/i), { target: { value } })
}

describe('CreateBranchForm', () => {
  beforeEach(() => {
    currentUser = { id: 1, is_platform_staff: false }
    searchParams = new URLSearchParams()
    fetchBranchTypesMock.mockResolvedValue({
      ...emptyPage,
      data: [{ id: 1, uuid: 'bt-1', code: 'OPS', name: 'Operativa', category: 'A', is_logistics: false, is_storage: false, is_treatment: false, is_dispatch: false, sort_order: 1, is_active: true, created_at: '', updated_at: '' }],
    })
    fetchCountriesMock.mockResolvedValue({ ...emptyPage, data: [{ id: 1, uuid: 'c-1', iso_code: 'CO', name: 'Colombia', is_active: true, created_at: '', updated_at: '' }] })
    fetchDepartmentsMock.mockResolvedValue({ ...emptyPage, data: [{ id: 5, uuid: 'd-5', country_id: 1, dane_code: '11', name: 'Cundinamarca', is_active: true, created_at: '', updated_at: '' }] })
    fetchMunicipalitiesMock.mockResolvedValue({ ...emptyPage, data: [aguaDeDios] })
    fetchLocalitiesMock.mockResolvedValue(emptyPage)
    searchOrganizationsMock.mockResolvedValue(emptyPage)
    fetchOrganizationMock.mockResolvedValue({
      organization: { id: 1, legal_name: 'Organización de prueba', tax_id: '900000000-1' },
    })
  })

  afterEach(() => {
    createBranchMock.mockReset()
    fetchBranchTypesMock.mockReset()
    fetchCountriesMock.mockReset()
    fetchDepartmentsMock.mockReset()
    fetchMunicipalitiesMock.mockReset()
    fetchLocalitiesMock.mockReset()
    searchOrganizationsMock.mockReset()
    fetchOrganizationMock.mockReset()
    searchGeocodingMock.mockReset()
    pushMock.mockReset()
  })

  // Spec 012b (US1, FR-002, FR-007, T058): punto opcional al crear.
  describe('ubicación en el mapa (spec 012b)', () => {
    async function fillRequired() {
      render(<CreateBranchForm />)
      await screen.findByLabelText('Nombre')
      await fillGeography()
      fireEvent.change(screen.getByLabelText('Nombre'), { target: { value: 'Planta Norte' } })
      fireEvent.change(screen.getByLabelText('Dirección'), { target: { value: 'Calle 1 # 2-3' } })
      fireEvent.click(screen.getByRole('combobox', { name: /tipo de sucursal/i }))
      fireEvent.click(await screen.findByRole('option', { name: 'Operativa' }))
    }

    test('sin ubicación la sede se crea igual y el POST no lleva location', async () => {
      createBranchMock.mockResolvedValueOnce({ branch: { id: 99 } })
      await fillRequired()
      fireEvent.click(screen.getByRole('button', { name: 'Crear Sucursal' }))
      await vi.waitFor(() => expect(createBranchMock).toHaveBeenCalled())
      expect(createBranchMock.mock.calls[0][0]).not.toHaveProperty('location')
      expect(searchGeocodingMock).not.toHaveBeenCalled()
    })

    test('sugiere con searchGeocoding (solo con botón) y envía el punto elegido en location', async () => {
      searchGeocodingMock.mockResolvedValueOnce({
        data: {
          candidates: [{ latitude: 4.3, longitude: -74.67, label: 'Calle 1, Agua de Dios' }],
          municipality_center: { latitude: 4.37, longitude: -74.66 },
          warnings: [],
          attribution: 'Búsqueda: © colaboradores de OpenStreetMap (Nominatim)',
        },
      })
      createBranchMock.mockResolvedValueOnce({ branch: { id: 99 } })
      await fillRequired()
      fireEvent.click(screen.getByRole('button', { name: 'Sugerir punto en el mapa' }))
      await vi.waitFor(() => expect(searchGeocodingMock).toHaveBeenCalledWith({ address: 'Calle 1 # 2-3', municipalityId: 20, departmentId: 5 }))
      await screen.findByText('Búsqueda: © colaboradores de OpenStreetMap (Nominatim)')
      fireEvent.click(screen.getByRole('button', { name: 'simular arrastre' }))
      fireEvent.click(screen.getByRole('button', { name: 'Crear Sucursal' }))
      await vi.waitFor(() => expect(createBranchMock).toHaveBeenCalled())
      expect(createBranchMock.mock.calls[0][0].location).toEqual({ latitude: 4.7, longitude: -74.1, acknowledge_warnings: false })
    })

    test('las advertencias del 422 se muestran y se reenvía con acknowledge_warnings', async () => {
      const warning = { code: 'FAR_FROM_MUNICIPALITY', distance_km: 60, message: 'El punto está a 60 km de Agua de Dios.' }
      createBranchMock
        .mockRejectedValueOnce(
          new ApiValidationError('Revise las advertencias de la ubicación antes de confirmarla.', { location: [warning.message] }, { location: { warnings: [warning] } })
        )
        .mockResolvedValueOnce({ branch: { id: 99 } })
      await fillRequired()
      fireEvent.click(screen.getByRole('button', { name: 'Marcar el punto a mano' }))
      fireEvent.click(screen.getByRole('button', { name: 'simular clic en el mapa' }))
      fireEvent.click(screen.getByRole('button', { name: 'Crear Sucursal' }))
      expect(await screen.findByText('El punto está a 60 km de Agua de Dios.')).toBeInTheDocument()
      fireEvent.click(screen.getByRole('button', { name: 'Crear con este punto de todos modos' }))
      await vi.waitFor(() => expect(createBranchMock).toHaveBeenCalledTimes(2))
      expect(createBranchMock.mock.calls[1][0].location).toEqual({ latitude: 4.65, longitude: -74.05, acknowledge_warnings: true })
      await vi.waitFor(() => expect(pushMock).toHaveBeenCalledWith('/admin/branches/99'))
    })

    test('sin dirección o municipio no se puede sugerir', async () => {
      render(<CreateBranchForm />)
      await screen.findByLabelText('Nombre')
      expect(screen.getByRole('button', { name: 'Sugerir punto en el mapa' })).toBeDisabled()
    })
  })

  test('hides the "Organización dueña" selector for a non-platform-staff actor', async () => {
    render(<CreateBranchForm />)
    await screen.findByLabelText('Nombre')

    expect(screen.queryByLabelText('Organización dueña')).not.toBeInTheDocument()
  })

  test('shows the "Organización dueña" selector for platform staff', async () => {
    currentUser = { id: 1, is_platform_staff: true }
    render(<CreateBranchForm />)

    expect(await screen.findByLabelText('Organización dueña')).toBeInTheDocument()
  })

  test('requires a name and branch type before submitting', async () => {
    render(<CreateBranchForm />)
    await screen.findByLabelText('Nombre')

    fireEvent.click(screen.getByRole('button', { name: 'Crear Sucursal' }))

    expect(await screen.findByText('Ingresa un nombre.')).toBeInTheDocument()
    expect(createBranchMock).not.toHaveBeenCalled()
  })

  test('creates a branch for a non-platform-staff actor without organization_id', async () => {
    createBranchMock.mockResolvedValueOnce({ branch: { id: 99 } })
    render(<CreateBranchForm />)
    await screen.findByLabelText('Nombre')
    await fillGeography()

    fireEvent.change(screen.getByLabelText('Nombre'), { target: { value: 'Planta Norte' } })
    fireEvent.change(screen.getByLabelText('Dirección'), { target: { value: 'Calle 1 # 2-3' } })
    fillCode('S-001')
    fireEvent.click(screen.getByRole('combobox', { name: /tipo de sucursal/i }))
    fireEvent.click(await screen.findByRole('option', { name: 'Operativa' }))
    fireEvent.click(screen.getByRole('button', { name: 'Crear Sucursal' }))

    await vi.waitFor(() => expect(createBranchMock).toHaveBeenCalled())
    expect(createBranchMock).toHaveBeenCalledWith(expect.not.objectContaining({ organization_id: expect.anything() }))
    expect(pushMock).toHaveBeenCalledWith('/admin/branches/99')
  })

  // Punto 5 del lote de correcciones (2026-08-09) -- `code` es opcional
  // (esquema-bd: `branches.code VARCHAR(50) NULL`, backend ya migrado a
  // `nullable`). Se envía `undefined`, no `''`, para no chocar contra el
  // índice único parcial (múltiples NULL sí conviven, múltiples '' no).
  test('creates a branch without filling "Código" (optional)', async () => {
    createBranchMock.mockResolvedValueOnce({ branch: { id: 100 } })
    render(<CreateBranchForm />)
    await screen.findByLabelText('Nombre')
    await fillGeography()

    fireEvent.change(screen.getByLabelText('Nombre'), { target: { value: 'Planta Sur' } })
    fireEvent.change(screen.getByLabelText('Dirección'), { target: { value: 'Calle 1 # 2-3' } })
    fireEvent.click(screen.getByRole('combobox', { name: /tipo de sucursal/i }))
    fireEvent.click(await screen.findByRole('option', { name: 'Operativa' }))
    fireEvent.click(screen.getByRole('button', { name: 'Crear Sucursal' }))

    await vi.waitFor(() => expect(createBranchMock).toHaveBeenCalled())
    const [payload] = createBranchMock.mock.calls[0]
    expect(payload.code).toBeUndefined()
    expect(pushMock).toHaveBeenCalledWith('/admin/branches/100')
  })

  // Punto 4 del lote de correcciones -- el label debe mostrar el nombre real
  // de la organización (vía fetchOrganization()), no el placeholder
  // "Organización #N" que nunca se reemplazaba.
  test('pre-fills the organization from the organizationId query param for platform staff, resolving the real name', async () => {
    currentUser = { id: 1, is_platform_staff: true }
    searchParams = new URLSearchParams('organizationId=7')
    fetchOrganizationMock.mockResolvedValueOnce({
      organization: { id: 7, legal_name: 'EcoRecicla S.A.S.', tax_id: '900123456-1' },
    })
    render(<CreateBranchForm />)

    expect(await screen.findByText('EcoRecicla S.A.S. (900123456-1)')).toBeInTheDocument()
    expect(screen.queryByText('Organización #7')).not.toBeInTheDocument()
    expect(fetchOrganizationMock).toHaveBeenCalledWith(7)
  })

  test('does not break the form when fetchOrganization fails for the ?organizationId= query param', async () => {
    currentUser = { id: 1, is_platform_staff: true }
    searchParams = new URLSearchParams('organizationId=7')
    fetchOrganizationMock.mockRejectedValueOnce(new Error('not found'))
    render(<CreateBranchForm />)

    await screen.findByLabelText('Nombre')
    // Sin organización preseleccionada -- el resto del formulario sigue
    // usable (selector "Organización dueña" visible, sin valor).
    expect(await screen.findByLabelText('Organización dueña')).toBeInTheDocument()
  })

  test('shows the backend validation error on a duplicate code', async () => {
    createBranchMock.mockRejectedValueOnce(
      new ApiValidationError('The given data was invalid.', { code: ['Ya existe una sucursal con este código en la organización.'] })
    )
    render(<CreateBranchForm />)
    await screen.findByLabelText('Nombre')
    await fillGeography()

    fireEvent.change(screen.getByLabelText('Nombre'), { target: { value: 'Planta Norte' } })
    fireEvent.change(screen.getByLabelText('Dirección'), { target: { value: 'Calle 1 # 2-3' } })
    fillCode('S-001')
    fireEvent.click(screen.getByRole('combobox', { name: /tipo de sucursal/i }))
    fireEvent.click(await screen.findByRole('option', { name: 'Operativa' }))
    fireEvent.click(screen.getByRole('button', { name: 'Crear Sucursal' }))

    expect(await screen.findByText('Ya existe una sucursal con este código en la organización.')).toBeInTheDocument()
  })

  // Punto 6 del lote de correcciones -- "Tipo de Sucursal" por defecto
  // "Administrativa" (code ADM), sin pisar una selección ya hecha por el
  // usuario.
  test('defaults "Tipo de Sucursal" to Administrativa (ADM) once branchTypes load', async () => {
    fetchBranchTypesMock.mockResolvedValueOnce({
      ...emptyPage,
      data: [
        { id: 1, uuid: 'bt-1', code: 'OPS', name: 'Operativa', category: 'A', is_logistics: false, is_storage: false, is_treatment: false, is_dispatch: false, sort_order: 1, is_active: true, created_at: '', updated_at: '' },
        { id: 2, uuid: 'bt-2', code: 'ADM', name: 'Administrativa', category: 'A', is_logistics: false, is_storage: false, is_treatment: false, is_dispatch: false, sort_order: 2, is_active: true, created_at: '', updated_at: '' },
      ],
    })
    render(<CreateBranchForm />)
    await screen.findByLabelText('Nombre')

    expect(await screen.findByRole('combobox', { name: /tipo de sucursal/i })).toHaveTextContent('Administrativa')
  })

  // Punto 7 del lote de correcciones -- mismo criterio de punto 3
  // (CreateOrganizationForm), pero aquí el default visual previo era "Sin
  // especificar".
  test('defaults "País" to Colombia once countries load', async () => {
    render(<CreateBranchForm />)
    await screen.findByLabelText('Nombre')

    expect(await screen.findByRole('combobox', { name: /país/i })).toHaveTextContent('Colombia')
  })

  // Punto 8 del lote de correcciones -- reordenamiento CLIENT-SIDE de
  // Departamento: "BOGOTÁ D.C." primero, luego "CUNDINAMARCA", resto en el
  // orden ya devuelto por el backend (alfabético). Sin opción "Sin
  // especificar": el departamento es obligatorio desde 2026-11-02.
  test('reorders "Departamento" so BOGOTÁ D.C. and CUNDINAMARCA appear first', async () => {
    fetchDepartmentsMock.mockResolvedValue({
      ...emptyPage,
      data: [
        { id: 1, uuid: 'd-1', country_id: 1, dane_code: '05', name: 'ANTIOQUIA', is_active: true, created_at: '', updated_at: '' },
        { id: 2, uuid: 'd-2', country_id: 1, dane_code: '25', name: 'CUNDINAMARCA', is_active: true, created_at: '', updated_at: '' },
        { id: 3, uuid: 'd-3', country_id: 1, dane_code: '11', name: 'BOGOTÁ D.C.', is_active: true, created_at: '', updated_at: '' },
        { id: 4, uuid: 'd-4', country_id: 1, dane_code: '76', name: 'VALLE DEL CAUCA', is_active: true, created_at: '', updated_at: '' },
      ],
    })
    render(<CreateBranchForm />)
    await screen.findByLabelText('Nombre')
    // País ya queda en Colombia por defecto (punto 7) -- dispara la carga
    // de departamentos sin ninguna interacción manual.
    await vi.waitFor(() => expect(fetchDepartmentsMock).toHaveBeenCalled())

    fireEvent.click(await screen.findByRole('combobox', { name: /departamento/i }))
    const options = await screen.findAllByRole('option')
    expect(options.map((option) => option.textContent)).toEqual([
      'BOGOTÁ D.C.',
      'CUNDINAMARCA',
      'ANTIOQUIA',
      'VALLE DEL CAUCA',
    ])
  })

  test('exige departamento y municipio: sin ellos no se envía nada al backend', async () => {
    render(<CreateBranchForm />)
    await screen.findByLabelText('Nombre')
    await vi.waitFor(() => expect(fetchDepartmentsMock).toHaveBeenCalled())

    fireEvent.change(screen.getByLabelText('Nombre'), { target: { value: 'Planta Norte' } })
    fireEvent.change(screen.getByLabelText('Dirección'), { target: { value: 'Calle 1 # 2-3' } })
    fireEvent.click(screen.getByRole('button', { name: 'Crear Sucursal' }))

    expect(await screen.findByText('Selecciona un departamento.')).toBeInTheDocument()
    expect(screen.getByText('Selecciona un municipio.')).toBeInTheDocument()
    expect(createBranchMock).not.toHaveBeenCalled()
  })

  test('exige país', async () => {
    fetchCountriesMock.mockResolvedValue(emptyPage)
    render(<CreateBranchForm />)
    await screen.findByLabelText('Nombre')

    fireEvent.click(screen.getByRole('button', { name: 'Crear Sucursal' }))

    expect(await screen.findByText('Selecciona un país.')).toBeInTheDocument()
    expect(createBranchMock).not.toHaveBeenCalled()
  })

  test('país, departamento, municipio y dirección se marcan como obligatorios (*)', async () => {
    render(<CreateBranchForm />)
    await screen.findByLabelText('Nombre')

    for (const label of ['País', 'Departamento', 'Municipio', 'Dirección']) {
      expect(screen.getByText(label, { selector: 'label' })).toHaveAttribute('data-required')
    }
    for (const label of ['Nombre', 'Tipo de Sucursal']) {
      expect(screen.getByText(label, { selector: 'label' })).toHaveAttribute('data-required')
    }
    expect(screen.getByLabelText('Nombre')).toHaveAttribute('aria-required', 'true')
    // La localidad no se pinta (ni se exige) si el municipio no tiene.
    expect(screen.queryByText('Localidad', { selector: 'label' })).not.toBeInTheDocument()
    openSection('Identificación y contacto')
    expect(screen.getByText('Teléfono', { selector: 'label' })).not.toHaveAttribute('data-required')
    expect(screen.queryByText(/\(opcional\)/)).not.toBeInTheDocument()
  })

  // Punto 10 del lote de correcciones -- Localidad solo visible/obligatoria
  // cuando el municipio elegido SÍ tiene localidades (dato real, no
  // comparación de string "Bogotá").
  test('hides "Localidad" when the selected municipality has no localities', async () => {
    fetchMunicipalitiesMock.mockResolvedValue({
      ...emptyPage,
      data: [{ id: 20, uuid: 'm-20', department_id: 5, codigo_dane: '25001', name: 'Agua de Dios', is_active: true, created_at: '', updated_at: '' }],
    })
    fetchLocalitiesMock.mockResolvedValue(emptyPage)
    createBranchMock.mockResolvedValueOnce({ branch: { id: 60 } })
    render(<CreateBranchForm />)
    await screen.findByLabelText('Nombre')
    // País ya queda en Colombia por defecto (punto 7) -- habilita el combo
    // de Departamento antes de interactuar con él.
    await vi.waitFor(() => expect(fetchDepartmentsMock).toHaveBeenCalled())

    fireEvent.click(await screen.findByRole('combobox', { name: /departamento/i }))
    await selectOption(await screen.findByRole('option', { name: 'Cundinamarca' }))
    fireEvent.click(await screen.findByRole('combobox', { name: /municipio/i }))
    await selectOption(await screen.findByRole('option', { name: 'Agua de Dios' }))

    await vi.waitFor(() => expect(fetchLocalitiesMock).toHaveBeenCalled())
    expect(screen.queryByLabelText(/Localidad/)).not.toBeInTheDocument()

    fireEvent.change(screen.getByLabelText('Nombre'), { target: { value: 'Planta Norte' } })
    fireEvent.change(screen.getByLabelText('Dirección'), { target: { value: 'Calle 1 # 2-3' } })
    fillCode('S-001')
    fireEvent.click(screen.getByRole('combobox', { name: /tipo de sucursal/i }))
    fireEvent.click(await screen.findByRole('option', { name: 'Operativa' }))
    fireEvent.click(screen.getByRole('button', { name: 'Crear Sucursal' }))

    await vi.waitFor(() => expect(createBranchMock).toHaveBeenCalled())
  })

  test('requires "Localidad" and blocks submit when the selected municipality has localities', async () => {
    fetchMunicipalitiesMock.mockResolvedValue({
      ...emptyPage,
      data: [{ id: 30, uuid: 'm-30', department_id: 5, codigo_dane: '11001', name: 'Bogotá D.C.', is_active: true, created_at: '', updated_at: '' }],
    })
    fetchLocalitiesMock.mockResolvedValue({
      ...emptyPage,
      data: [{ id: 40, uuid: 'l-40', municipality_id: 30, name: 'Chapinero', is_active: true, created_at: '', updated_at: '' }],
    })
    render(<CreateBranchForm />)
    await screen.findByLabelText('Nombre')
    // País ya queda en Colombia por defecto (punto 7) -- habilita el combo
    // de Departamento antes de interactuar con él.
    await vi.waitFor(() => expect(fetchDepartmentsMock).toHaveBeenCalled())

    fireEvent.click(await screen.findByRole('combobox', { name: /departamento/i }))
    await selectOption(await screen.findByRole('option', { name: 'Cundinamarca' }))
    fireEvent.click(await screen.findByRole('combobox', { name: /municipio/i }))
    await selectOption(await screen.findByRole('option', { name: 'Bogotá D.C.' }))

    const localityCombobox = await screen.findByRole('combobox', { name: 'Localidad' })
    expect(localityCombobox).toBeInTheDocument()
    // Obligatorio dinámico: el * aparece solo cuando el municipio tiene localidades.
    expect(screen.getByText('Localidad', { selector: 'label' })).toHaveAttribute('data-required')
    expect(localityCombobox).toHaveAttribute('aria-required', 'true')

    fireEvent.change(screen.getByLabelText('Nombre'), { target: { value: 'Planta Norte' } })
    fireEvent.change(screen.getByLabelText('Dirección'), { target: { value: 'Calle 1 # 2-3' } })
    fillCode('S-001')
    fireEvent.click(screen.getByRole('combobox', { name: /tipo de sucursal/i }))
    fireEvent.click(await screen.findByRole('option', { name: 'Operativa' }))
    fireEvent.click(screen.getByRole('button', { name: 'Crear Sucursal' }))

    expect(await screen.findByText('Selecciona una localidad.')).toBeInTheDocument()
    expect(createBranchMock).not.toHaveBeenCalled()

    fireEvent.click(localityCombobox)
    await selectOption(await screen.findByRole('option', { name: 'Chapinero' }))
    createBranchMock.mockResolvedValueOnce({ branch: { id: 70 } })
    fireEvent.click(screen.getByRole('button', { name: 'Crear Sucursal' }))

    await vi.waitFor(() => expect(createBranchMock).toHaveBeenCalled())
  })

  // Punto 11 del lote de correcciones -- Capacidad Operativa por unidad
  // (KG/Litros/M³), 3 campos numéricos opcionales e independientes.
  test('submits operational capacity as 3 independent optional fields (kg/liters/m3)', async () => {
    // Los campos de capacidad solo aplican a GESTOR/SUBGESTOR (2026-08-14).
    currentUser = { id: 1, is_platform_staff: false, organization_business_roles: ['GESTOR'] }
    createBranchMock.mockResolvedValueOnce({ branch: { id: 99 } })
    render(<CreateBranchForm />)
    await screen.findByLabelText('Nombre')
    await fillGeography()

    fireEvent.change(screen.getByLabelText('Nombre'), { target: { value: 'Planta Norte' } })
    fireEvent.change(screen.getByLabelText('Dirección'), { target: { value: 'Calle 1 # 2-3' } })
    fillCode('S-001')
    fireEvent.click(screen.getByRole('combobox', { name: /tipo de sucursal/i }))
    fireEvent.click(await screen.findByRole('option', { name: 'Operativa' }))

    openSection('Capacidad operativa')
    fireEvent.change(screen.getByLabelText(/Capacidad Operativa \(Litros\)/), { target: { value: '500' } })

    fireEvent.click(screen.getByRole('button', { name: 'Crear Sucursal' }))

    await vi.waitFor(() => expect(createBranchMock).toHaveBeenCalled())
    const payload = createBranchMock.mock.calls[0][0]
    expect(payload.operational_capacity_liters).toBe(500)
    expect(payload.operational_capacity_kg).toBeUndefined()
    expect(payload.operational_capacity_m3).toBeUndefined()
  })

  // Pedidos del usuario (2026-08-14) sobre el formulario de creación.

  test('la dirección es obligatoria: sin ella no se envía nada al backend', async () => {
    render(<CreateBranchForm />)
    await screen.findByLabelText('Nombre')

    fireEvent.change(screen.getByLabelText('Nombre'), { target: { value: 'Planta Norte' } })
    fireEvent.click(screen.getByRole('button', { name: 'Crear Sucursal' }))

    expect(await screen.findByText('Ingresa una dirección.')).toBeInTheDocument()
    expect(createBranchMock).not.toHaveBeenCalled()
  })

  // "Estado" y "Sucursal activa" confundían al crear: una sede siempre nace
  // activa. Se retiran de la UI y el backend lo fuerza; ambos se siguen
  // editando desde el detalle de la sede.
  test('no pregunta "Estado" ni "Sucursal activa" al crear', async () => {
    render(<CreateBranchForm />)
    await screen.findByLabelText('Nombre')

    expect(screen.queryByLabelText('Estado')).not.toBeInTheDocument()
    expect(screen.queryByLabelText('Sucursal activa')).not.toBeInTheDocument()
  })

  test('el payload de creación no manda status ni is_active', async () => {
    createBranchMock.mockResolvedValueOnce({ branch: { id: 101 } })
    render(<CreateBranchForm />)
    await screen.findByLabelText('Nombre')
    await fillGeography()

    fireEvent.change(screen.getByLabelText('Nombre'), { target: { value: 'Planta Norte' } })
    fireEvent.change(screen.getByLabelText('Dirección'), { target: { value: 'Calle 1 # 2-3' } })
    fireEvent.click(screen.getByRole('combobox', { name: /tipo de sucursal/i }))
    fireEvent.click(await screen.findByRole('option', { name: 'Operativa' }))
    fireEvent.click(screen.getByRole('button', { name: 'Crear Sucursal' }))

    await vi.waitFor(() => expect(createBranchMock).toHaveBeenCalled())
    const payload = createBranchMock.mock.calls[0][0]
    expect(payload).not.toHaveProperty('status')
    expect(payload).not.toHaveProperty('is_active')
  })

  // Campos que dependen del ROL DE NEGOCIO de la organización dueña
  // (confirmado por el usuario, 2026-08-14). El backend aplica la misma regla
  // y descarta lo que no corresponda, así que mostrarlos sería enseñar campos
  // que no se van a guardar.

  test('un GENERADOR no ve licencia ambiental ni capacidad', async () => {
    currentUser = { id: 1, is_platform_staff: false, organization_business_roles: ['GENERATOR'] }
    render(<CreateBranchForm />)
    await screen.findByLabelText('Nombre')

    expect(screen.queryByRole('button', { name: /^Licencia ambiental/ })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /^Capacidad operativa/ })).not.toBeInTheDocument()
  })

  test('un SUBGESTOR ve capacidad pero NO licencia ambiental', async () => {
    currentUser = { id: 1, is_platform_staff: false, organization_business_roles: ['SUBGESTOR'] }
    render(<CreateBranchForm />)
    await screen.findByLabelText('Nombre')

    expect(screen.getByRole('button', { name: /^Capacidad operativa/ })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /^Licencia ambiental/ })).not.toBeInTheDocument()
  })

  test('un GESTOR ve licencia ambiental y capacidad', async () => {
    currentUser = { id: 1, is_platform_staff: false, organization_business_roles: ['GESTOR'] }
    render(<CreateBranchForm />)
    await screen.findByLabelText('Nombre')

    expect(screen.getByRole('button', { name: /^Licencia ambiental/ })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: /^Capacidad operativa/ })).toBeInTheDocument()
  })

  // Caso señalado por el usuario: la relación organización-rol es N:N, basta
  // con tener AL MENOS UNO de los roles que habilitan cada grupo.
  test('una organización GENERADOR + GESTOR ve ambos grupos de campos', async () => {
    currentUser = { id: 1, is_platform_staff: false, organization_business_roles: ['GENERATOR', 'GESTOR'] }
    render(<CreateBranchForm />)
    await screen.findByLabelText('Nombre')

    expect(screen.getByRole('button', { name: /^Licencia ambiental/ })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: /^Capacidad operativa/ })).toBeInTheDocument()
  })

  describe('secciones', () => {
    test('a la vista solo Datos básicos y Ubicación; lo opcional arranca cerrado', async () => {
      render(<CreateBranchForm />)
      await screen.findByLabelText('Nombre')

      expect(screen.getByText('Datos básicos')).toBeInTheDocument()
      expect(screen.getByText('Ubicación')).toBeInTheDocument()
      expect(screen.getByLabelText('Dirección')).toBeInTheDocument()
      expect(screen.queryByLabelText(/código/i)).not.toBeInTheDocument()
      expect(screen.getByRole('button', { name: /^Identificación y contacto/ })).toHaveTextContent('Sin datos')
      expect(screen.getByRole('button', { name: /^Observaciones/ })).toBeInTheDocument()
    })

    test('un correo inválido abre su sección para mostrar el error', async () => {
      render(<CreateBranchForm />)
      await screen.findByLabelText('Nombre')
      openSection('Identificación y contacto')
      fireEvent.change(screen.getByLabelText(/^Correo/), { target: { value: 'no-es-correo' } })
      openSection('Identificación y contacto')
      expect(screen.queryByLabelText(/^Correo/)).not.toBeInTheDocument()

      fireEvent.click(screen.getByRole('button', { name: 'Crear Sucursal' }))

      expect(await screen.findByText('Ingresa un correo válido.')).toBeInTheDocument()
      expect(createBranchMock).not.toHaveBeenCalled()
    })
  })
})
