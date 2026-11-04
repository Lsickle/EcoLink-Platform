import { fireEvent, render, screen } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { WasteWizard } from './WasteWizard'

const fetchWasteMock = vi.fn()
const fetchWasteFilesMock = vi.fn()
const createWasteMock = vi.fn()
const updateWasteMock = vi.fn()
const submitWasteMock = vi.fn()
const syncWasteWasteStreamsMock = vi.fn()
const syncWasteUnCodesMock = vi.fn()
const syncWasteHazardCharacteristicsMock = vi.fn()
const uploadFileMock = vi.fn()
const fetchWasteCategoriesMock = vi.fn()
const fetchPhysicalStatesMock = vi.fn()
const fetchWasteStreamsMock = vi.fn()
const fetchUnCodesMock = vi.fn()
const fetchHazardCharacteristicsMock = vi.fn()
const fetchBranchesMock = vi.fn()
const fetchMeasurementUnitsMock = vi.fn()
const fetchGenerationFrequenciesMock = vi.fn()
const fetchWastePreapprovedMatchesMock = vi.fn()
const usePreapprovedTreatmentMatchMock = vi.fn()
const searchOrganizationsMock = vi.fn()
const pushMock = vi.fn()
const fetchNextWasteCodeMock = vi.fn()

vi.mock('app/features/admin/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/api')>()
  return {
    ...actual,
    fetchWaste: (...args: unknown[]) => fetchWasteMock(...args),
    fetchWasteFiles: (...args: unknown[]) => fetchWasteFilesMock(...args),
    createWaste: (...args: unknown[]) => createWasteMock(...args),
    updateWaste: (...args: unknown[]) => updateWasteMock(...args),
    submitWaste: (...args: unknown[]) => submitWasteMock(...args),
    syncWasteWasteStreams: (...args: unknown[]) => syncWasteWasteStreamsMock(...args),
    syncWasteUnCodes: (...args: unknown[]) => syncWasteUnCodesMock(...args),
    syncWasteHazardCharacteristics: (...args: unknown[]) => syncWasteHazardCharacteristicsMock(...args),
    uploadFile: (...args: unknown[]) => uploadFileMock(...args),
    fetchWasteCategories: (...args: unknown[]) => fetchWasteCategoriesMock(...args),
    fetchPhysicalStates: (...args: unknown[]) => fetchPhysicalStatesMock(...args),
    fetchWasteStreams: (...args: unknown[]) => fetchWasteStreamsMock(...args),
    fetchUnCodes: (...args: unknown[]) => fetchUnCodesMock(...args),
    fetchHazardCharacteristics: (...args: unknown[]) => fetchHazardCharacteristicsMock(...args),
    fetchBranches: (...args: unknown[]) => fetchBranchesMock(...args),
    fetchMeasurementUnits: (...args: unknown[]) => fetchMeasurementUnitsMock(...args),
    fetchGenerationFrequencies: (...args: unknown[]) => fetchGenerationFrequenciesMock(...args),
    fetchWastePreapprovedMatches: (...args: unknown[]) => fetchWastePreapprovedMatchesMock(...args),
    usePreapprovedTreatmentMatch: (...args: unknown[]) => usePreapprovedTreatmentMatchMock(...args),
    searchOrganizations: (...args: unknown[]) => searchOrganizationsMock(...args),
    fetchNextWasteCode: (...args: unknown[]) => fetchNextWasteCodeMock(...args),
  }
})

vi.mock('next/navigation', () => ({
  useRouter: () => ({ push: pushMock }),
}))

let currentUser: { id: number; is_platform_staff: boolean; permissions: string[] } | null = {
  id: 1,
  is_platform_staff: false,
  permissions: ['wastes.create', 'wastes.update'],
}

vi.mock('app/provider/auth', () => ({
  useAuth: () => ({ user: currentUser, isLoading: false, refresh: vi.fn(), logout: vi.fn() }),
  useRequireAuth: () => ({ isAuthorized: true, user: currentUser, isLoading: false }),
}))

const emptyPage = { data: [], current_page: 1, last_page: 1, total: 0, per_page: 15 }

function catalogItem(overrides: Partial<Record<string, unknown>> = {}) {
  return { is_system: true, is_active: true, created_at: '', updated_at: '', description: null, ...overrides }
}

describe('WasteWizard', () => {
  beforeEach(() => {
    currentUser = { id: 1, is_platform_staff: false, permissions: ['wastes.create', 'wastes.update'] }

    fetchWasteCategoriesMock.mockResolvedValue({
      ...emptyPage,
      data: [catalogItem({ id: 1, uuid: 'wc-1', code: 'INDUSTRIAL', name: 'Industrial' })],
    })
    fetchPhysicalStatesMock.mockResolvedValue({
      ...emptyPage,
      data: [{ id: 1, uuid: 'ps-1', code: 'LIQUID', name: 'Líquido', is_system: true, is_active: true, created_at: '', updated_at: '' }],
    })
    fetchWasteStreamsMock.mockImplementation((params: { tipo?: 'Y' | 'A' }) => {
      if (params?.tipo === 'A') {
        return Promise.resolve({
          ...emptyPage,
          data: [{ id: 10, uuid: 'ws-10', tenant_organization_id: null, code: 'A3020', name: 'Residuos minerales', description: null, tipo: 'A', requires_manifest: true, requires_special_transport: false, is_system: true, is_active: true, metadata: null, created_at: '', updated_at: '' }],
        })
      }
      return Promise.resolve({
        ...emptyPage,
        data: [{ id: 1, uuid: 'ws-1', tenant_organization_id: null, code: 'Y8', name: 'Aceites minerales', description: null, tipo: 'Y', requires_manifest: true, requires_special_transport: false, is_system: true, is_active: true, metadata: null, created_at: '', updated_at: '' }],
      })
    })
    fetchUnCodesMock.mockResolvedValue({
      ...emptyPage,
      data: [{ id: 5, uuid: 'un-5', tenant_organization_id: null, code: 'UN3082', name: 'Peligroso ambiental', hazard_class: null, packing_group: null, is_system: true, is_active: true, metadata: null, created_at: '', updated_at: '' }],
    })
    fetchHazardCharacteristicsMock.mockResolvedValue({
      ...emptyPage,
      data: [{ id: 2, uuid: 'hc-2', code: 'TOXICO', name: 'Tóxico', risk_level: 7, description: null, is_system: true, is_active: true, created_at: '', updated_at: '' }],
    })
    fetchBranchesMock.mockResolvedValue({
      ...emptyPage,
      data: [{ id: 3, uuid: 'br-3', tenant_organization_id: 1, organization_id: 1, branch_type_id: 1, code: null, name: 'Sede Principal', status: 'ACTIVE', country_id: null, department_id: null, municipality_id: null, locality_id: null, address: null, phone: null, email: null, environmental_license: null, license_expiration_date: null, operational_capacity_kg: null, operational_capacity_liters: null, operational_capacity_m3: null, observations: null, is_active: true, created_at: '', updated_at: '', created_by: null, updated_by: null }],
      kpis: { total: 1, active: 1, inactive: 0, suspended: 0 },
    })
    fetchMeasurementUnitsMock.mockResolvedValue({
      ...emptyPage,
      data: [{ id: 1, uuid: 'mu-1', code: 'KG', name: 'Kilogramo', is_system: true, is_active: true, created_at: '', updated_at: '' }],
    })
    fetchGenerationFrequenciesMock.mockResolvedValue({
      ...emptyPage,
      data: [{ id: 1, uuid: 'gf-1', code: 'MONTHLY', name: 'Mensual', is_system: true, is_active: true, created_at: '', updated_at: '' }],
    })
    syncWasteWasteStreamsMock.mockResolvedValue({ waste: { waste_danger: null } })
    syncWasteUnCodesMock.mockResolvedValue({ waste: { waste_danger: null } })
    syncWasteHazardCharacteristicsMock.mockResolvedValue({ waste: { waste_danger: null } })
    updateWasteMock.mockResolvedValue({ waste: { id: 50 } })
    fetchWastePreapprovedMatchesMock.mockResolvedValue({ matches: [] })
    fetchNextWasteCodeMock.mockResolvedValue({ code: 'RES-0004' })
    searchOrganizationsMock.mockResolvedValue({
      data: [
        { id: 1, legal_name: 'EcoRecicla S.A.S.', tax_id: '900123456-1' },
        { id: 2, legal_name: 'Hospital San José', tax_id: '800987654-2' },
      ],
      current_page: 1,
      last_page: 1,
      total: 2,
      per_page: 50,
    })
  })

  afterEach(() => {
    vi.clearAllMocks()
  })

  test('creates the waste on "Siguiente" from Paso 1 and advances to Paso 2', async () => {
    createWasteMock.mockResolvedValue({ waste: { id: 50, name: 'Aceite Lubricante Usado' } })
    render(<WasteWizard />)

    await screen.findByRole('heading', { name: 'Paso 1 de 3 — Identificación y Caracterización' })
    fireEvent.change(screen.getByLabelText('Nombre del Residuo'), { target: { value: 'Aceite Lubricante Usado' } })
    fireEvent.click(screen.getByRole('button', { name: /Siguiente/ }))

    await vi.waitFor(() => {
      expect(createWasteMock).toHaveBeenCalledWith(expect.objectContaining({ name: 'Aceite Lubricante Usado' }))
    })
    await screen.findByRole('heading', { name: 'Paso 2 de 3 — Información de Generación' })
  })

  // Convención 2026-11-03: `*` (data-required) solo en lo que bloquea guardar/enviar.
  test('marca con `*` los campos que exigen el guardado y el envío, y deja sin marca los opcionales', async () => {
    createWasteMock.mockResolvedValue({ waste: { id: 50, name: 'Aceite Lubricante Usado' } })
    render(<WasteWizard />)
    await screen.findByRole('heading', { name: 'Paso 1 de 3 — Identificación y Caracterización' })

    expect(screen.getByText('Nombre del Residuo', { selector: 'label' })).toHaveAttribute('data-required')
    expect(screen.getByLabelText('Nombre del Residuo')).toHaveAttribute('aria-required', 'true')
    expect(screen.getByText('Sede Generadora', { selector: 'label' })).toHaveAttribute('data-required')
    expect(screen.getByText('Categoría de Residuo', { selector: 'label' })).toHaveAttribute('data-required')
    expect(screen.getByText('CORRIENTES REGULATORIAS')).toHaveAttribute('data-required')
    expect(screen.getByText('Descripción Técnica', { selector: 'label' })).not.toHaveAttribute('data-required')
    expect(screen.getByText('Estado Físico', { selector: 'label' })).not.toHaveAttribute('data-required')
    // Al crear, el código vacío lo asigna el backend (RN-047): sin `*` hasta guardar.
    expect(screen.getByText('Código Interno', { selector: 'label' })).not.toHaveAttribute('data-required')

    fireEvent.change(screen.getByLabelText('Nombre del Residuo'), { target: { value: 'Aceite Lubricante Usado' } })
    fireEvent.click(screen.getByRole('button', { name: /Siguiente/ }))
    await screen.findByRole('heading', { name: 'Paso 2 de 3 — Información de Generación' })

    expect(screen.getByText('Frecuencia de Generación', { selector: 'label' })).toHaveAttribute('data-required')
    expect(screen.getByText('Cantidad estimada', { selector: 'label' })).toHaveAttribute('data-required')
    expect(screen.getByText('Unidad', { selector: 'label' })).toHaveAttribute('data-required')
    expect(screen.getByText('Referencia Interna', { selector: 'label' })).not.toHaveAttribute('data-required')
    expect(screen.getByText('Observaciones Operativas', { selector: 'label' })).not.toHaveAttribute('data-required')
    expect(screen.queryByText(/opcional/i)).not.toBeInTheDocument()

    fireEvent.click(screen.getByRole('button', { name: /Siguiente/ }))
    await screen.findByRole('heading', { name: 'Paso 3 de 3 — Evidencias y Documentos' })
    expect(screen.getByText('FOTOGRAFÍAS DEL RESIDUO')).toHaveAttribute('data-required')
    expect(screen.getByText('FICHA DE SEGURIDAD (SDS)')).not.toHaveAttribute('data-required')
  })

  // Ficha de seguridad obligatoria para un residuo PELIGROSO (decisión del
  // usuario, 2026-11-03): corriente Y/A o característica de peligrosidad. Mismo
  // criterio que `Waste::isHazardous()` en el backend, que también la exige al
  // declarar.
  test('con una característica de peligrosidad, la ficha de seguridad es obligatoria y entra en la validación final', async () => {
    createWasteMock.mockResolvedValue({ waste: { id: 50, name: 'Aceite Lubricante Usado' } })
    render(<WasteWizard />)

    await screen.findByRole('heading', { name: 'Paso 1 de 3 — Identificación y Caracterización' })
    fireEvent.change(screen.getByLabelText('Nombre del Residuo'), { target: { value: 'Aceite Lubricante Usado' } })
    fireEvent.click(await screen.findByRole('checkbox', { name: /Tóxico/ }))
    fireEvent.click(screen.getByRole('button', { name: /Siguiente/ }))
    await screen.findByRole('heading', { name: 'Paso 2 de 3 — Información de Generación' })
    fireEvent.click(screen.getByRole('button', { name: /Siguiente/ }))
    await screen.findByRole('heading', { name: 'Paso 3 de 3 — Evidencias y Documentos' })

    expect(screen.getByText('FICHA DE SEGURIDAD (SDS)')).toHaveAttribute('data-required')
    expect(screen.getByText(/Obligatoria: el residuo es peligroso/)).toBeInTheDocument()
    expect(screen.getByText('Ficha de seguridad SDS (residuo peligroso)')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: /Enviar Declaración/ })).toBeDisabled()
  })

  test('"Residuo Existente" and "Residuo Preaprobado" cards are disabled with a "Próximamente" hint', async () => {
    render(<WasteWizard />)
    await screen.findByRole('heading', { name: 'Paso 1 de 3 — Identificación y Caracterización' })

    expect(screen.getByRole('radio', { name: /Residuo Existente/ })).toBeDisabled()
    expect(screen.getByRole('radio', { name: /Residuo Preaprobado/ })).toBeDisabled()
  })

  // Paso 1 fusionado (Identificación + Caracterización, RN transversal de
  // este lote de UI): Corrientes Regulatorias y Características de
  // Peligrosidad ya no viven en un paso aparte -- se muestran junto al resto
  // de la identificación del residuo, sin necesitar un "Siguiente" previo.
  test('Paso 1 fusionado: muestra Corrientes Regulatorias y Características de Peligrosidad sin navegación previa', async () => {
    render(<WasteWizard />)
    await screen.findByRole('heading', { name: 'Paso 1 de 3 — Identificación y Caracterización' })

    expect(screen.getByText('CORRIENTES REGULATORIAS')).toBeInTheDocument()
    expect(screen.getByRole('combobox', { name: '+ Agregar Y' })).toBeInTheDocument()
    expect(screen.getByRole('combobox', { name: '+ Agregar A' })).toBeInTheDocument()
    expect(screen.getByRole('combobox', { name: '+ Agregar UN' })).toBeInTheDocument()
    expect(screen.getByText('CARACTERÍSTICAS DE PELIGROSIDAD')).toBeInTheDocument()
    expect(await screen.findByText('Tóxico')).toBeInTheDocument()
  })

  // Corrientes/Peligrosidad ya no requieren un "Siguiente" previo -- se
  // interactúa directo sobre el Paso 1 fusionado.
  test('Paso 1: agregar una corriente Y sincroniza al hacer click en "Siguiente"', async () => {
    createWasteMock.mockResolvedValue({ waste: { id: 50, name: 'Aceite Lubricante Usado' } })
    syncWasteWasteStreamsMock.mockResolvedValue({ waste: { id: 50, waste_hazard_characteristics: [], waste_danger: null } })
    updateWasteMock.mockResolvedValue({ waste: { id: 50 } })
    render(<WasteWizard />)

    await screen.findByRole('heading', { name: 'Paso 1 de 3 — Identificación y Caracterización' })
    fireEvent.change(screen.getByLabelText('Nombre del Residuo'), { target: { value: 'Aceite Lubricante Usado' } })

    fireEvent.click(screen.getByRole('combobox', { name: '+ Agregar Y' }))
    const option = await screen.findByRole('option', { name: /Y8/ })
    fireEvent.click(option)

    fireEvent.click(screen.getByRole('button', { name: /Siguiente/ }))

    await vi.waitFor(() => {
      expect(syncWasteWasteStreamsMock).toHaveBeenCalledWith(50, [1])
    })
    await screen.findByRole('heading', { name: 'Paso 2 de 3 — Información de Generación' })
  })

  // Cambio 2 (declaración de residuos): en el Paso 2 solo se pide cantidad
  // estimada + unidad + frecuencia de generación -- "Fecha de Generación" y
  // "Peso Promedio" no tienen sentido en el acto de DECLARAR el residuo (no
  // se ha generado todavía), y ambas columnas son nullable en el backend.
  // Sede se movió al Paso 1 (junto a Organización) -- ya no vive aquí.
  test('Paso 2: ya no pide "Fecha de Generación" ni "Peso Promedio", y Sede ya no está aquí', async () => {
    createWasteMock.mockResolvedValue({ waste: { id: 50, name: 'Aceite Lubricante Usado' } })
    render(<WasteWizard />)

    await screen.findByRole('heading', { name: 'Paso 1 de 3 — Identificación y Caracterización' })
    fireEvent.change(screen.getByLabelText('Nombre del Residuo'), { target: { value: 'Aceite Lubricante Usado' } })
    fireEvent.click(screen.getByRole('button', { name: /Siguiente/ }))
    await screen.findByRole('heading', { name: 'Paso 2 de 3 — Información de Generación' })

    expect(screen.queryByLabelText(/Fecha de Generación/)).not.toBeInTheDocument()
    expect(screen.queryByLabelText(/Peso Promedio/)).not.toBeInTheDocument()
    expect(screen.queryByLabelText('Sede Generadora')).not.toBeInTheDocument()
    expect(screen.getByLabelText(/Referencia Interna/)).toBeInTheDocument()

    await vi.waitFor(() => {
      expect(createWasteMock).toHaveBeenCalled()
    })
    const [payload] = createWasteMock.mock.calls[0]
    expect(payload).not.toHaveProperty('generation_date')
    expect(payload).not.toHaveProperty('average_weight')
  })

  function preapprovedMatch(overrides: Partial<Record<string, unknown>> = {}) {
    return {
      id: 42,
      organization_id: 2,
      branch_treatment_id: 11,
      technical_status: 'APPROVED',
      commercial_status: 'APPROVED',
      unit_price: '200.00',
      currency: 'COP',
      billing_unit: 'KG',
      is_active: true,
      organization: { id: 2, legal_name: 'EcoGestor SAS' },
      branch_treatment: {
        id: 11,
        operational_name: 'Horno 2',
        branch_id: 8,
        treatment_id: 4,
        max_capacity: null,
        capacity_unit: 'KG',
        treatment: { id: 4, uuid: 'treat-4', code: 'RECY', name: 'Reciclaje' },
        branch: { id: 8, name: 'Planta Sur' },
      },
      ...overrides,
    }
  }

  test('Paso 1: agregar la primera corriente auto-guarda el borrador y revisa tratamientos preaprobados', async () => {
    createWasteMock.mockResolvedValue({ waste: { id: 50, name: 'Aceite Lubricante Usado' } })
    syncWasteWasteStreamsMock.mockResolvedValue({ waste: { id: 50, waste_hazard_characteristics: [], waste_danger: null } })
    fetchWastePreapprovedMatchesMock.mockResolvedValue({ matches: [preapprovedMatch()] })

    render(<WasteWizard />)
    await screen.findByRole('heading', { name: 'Paso 1 de 3 — Identificación y Caracterización' })
    fireEvent.change(screen.getByLabelText('Nombre del Residuo'), { target: { value: 'Aceite Lubricante Usado' } })

    fireEvent.click(screen.getByRole('combobox', { name: '+ Agregar Y' }))
    const option = await screen.findByRole('option', { name: /Y8/ })
    fireEvent.click(option)

    await vi.waitFor(() => {
      expect(fetchWastePreapprovedMatchesMock).toHaveBeenCalledWith(50)
    })
    expect(await screen.findByText('Tratamiento Preaprobado Detectado')).toBeInTheDocument()
    expect(screen.getByText(/Reciclaje/)).toBeInTheDocument()
  })

  test('Paso 1: no muestra la tarjeta cuando no hay tratamientos preaprobados', async () => {
    createWasteMock.mockResolvedValue({ waste: { id: 50, name: 'Aceite Lubricante Usado' } })
    render(<WasteWizard />)
    await screen.findByRole('heading', { name: 'Paso 1 de 3 — Identificación y Caracterización' })
    fireEvent.change(screen.getByLabelText('Nombre del Residuo'), { target: { value: 'Aceite Lubricante Usado' } })

    fireEvent.click(screen.getByRole('combobox', { name: '+ Agregar Y' }))
    const option = await screen.findByRole('option', { name: /Y8/ })
    fireEvent.click(option)

    await vi.waitFor(() => {
      expect(fetchWastePreapprovedMatchesMock).toHaveBeenCalled()
    })
    expect(screen.queryByText('Tratamiento Preaprobado Detectado')).not.toBeInTheDocument()
  })

  test('Paso 1: "Usar este tratamiento" calls usePreapprovedTreatmentMatch and shows the pending-confirmation message', async () => {
    createWasteMock.mockResolvedValue({ waste: { id: 50, name: 'Aceite Lubricante Usado' } })
    fetchWastePreapprovedMatchesMock.mockResolvedValue({ matches: [preapprovedMatch()] })
    usePreapprovedTreatmentMatchMock.mockResolvedValue({ treatment_approval: { id: 100 } })

    render(<WasteWizard />)
    await screen.findByRole('heading', { name: 'Paso 1 de 3 — Identificación y Caracterización' })
    fireEvent.change(screen.getByLabelText('Nombre del Residuo'), { target: { value: 'Aceite Lubricante Usado' } })

    fireEvent.click(screen.getByRole('combobox', { name: '+ Agregar Y' }))
    const option = await screen.findByRole('option', { name: /Y8/ })
    fireEvent.click(option)

    await screen.findByText('Tratamiento Preaprobado Detectado')
    fireEvent.click(screen.getByRole('button', { name: 'Usar este tratamiento' }))

    await vi.waitFor(() => {
      expect(usePreapprovedTreatmentMatchMock).toHaveBeenCalledWith(50, 42)
    })
    expect(await screen.findByText(/debe confirmarla/i)).toBeInTheDocument()
  })

  // Riesgo menor cubierto en la fusión del Paso 1: Corrientes/Peligrosidad y
  // Organización conviven ahora en la misma página, sin orden forzado. Si un
  // platform staff agrega una corriente ANTES de elegir organización, el
  // efecto de "Tratamiento Preaprobado Detectado" debe esperar a que la
  // organización esté resuelta antes de marcar el chequeo como "gastado"
  // (`preapprovedCheckedRef`) -- de lo contrario, el chequeo quedaría
  // consumido para siempre en esa sesión aunque el usuario elija la
  // organización después.
  test('Paso 1 (platform staff): agregar una corriente antes de elegir Organización no deja "gastado" el chequeo de preaprobados', async () => {
    currentUser = { id: 1, is_platform_staff: true, permissions: ['wastes.create', 'wastes.update'] }
    createWasteMock.mockResolvedValue({ waste: { id: 50, name: '' } })
    syncWasteWasteStreamsMock.mockResolvedValue({ waste: { id: 50, waste_hazard_characteristics: [], waste_danger: null } })
    fetchWastePreapprovedMatchesMock.mockResolvedValue({ matches: [preapprovedMatch()] })

    render(<WasteWizard />)
    await screen.findByRole('heading', { name: 'Paso 1 de 3 — Identificación y Caracterización' })

    fireEvent.click(screen.getByRole('combobox', { name: '+ Agregar Y' }))
    const option = await screen.findByRole('option', { name: /Y8/ })
    fireEvent.click(option)

    // Sin organización todavía: el guard debe impedir que `persistCore()` se
    // dispare (y por lo tanto que el chequeo se marque como hecho).
    expect(createWasteMock).not.toHaveBeenCalled()

    const input = screen.getByLabelText('Organización')
    fireEvent.focus(input)
    fireEvent.click(await screen.findByText(/Hospital San José/))

    await vi.waitFor(() => {
      expect(fetchWastePreapprovedMatchesMock).toHaveBeenCalledWith(50)
    })
    expect(await screen.findByText('Tratamiento Preaprobado Detectado')).toBeInTheDocument()
  })

  test('resumes an existing draft: loads the waste and prefills Step 1 fields', async () => {
    fetchWasteMock.mockResolvedValue({
      waste: {
        id: 77,
        organization_id: 1,
        branch_id: null,
        waste_category_id: 1,
        code: 'RES-0077',
        name: 'Solvente Usado',
        description: 'Solvente de limpieza',
        status: 'BR',
        waste_danger: null,
        waste_type_id: 1,
        physical_state_id: 1,
        measurement_unit_id: 1,
        average_weight: null,
        generation_frequency_id: null,
        requires_special_transport: false,
        requires_special_ppe: false,
        requires_sds: false,
        requires_characterization: false,
        quantity: null,
        generation_date: null,
        internal_reference: null,
        operational_notes: null,
        is_active: true,
        organization: { id: 1, legal_name: 'Hospital San José' },
        branch: null,
        waste_category: catalogItem({ id: 1, uuid: 'wc-1', code: 'INDUSTRIAL', name: 'Industrial' }),
        waste_type: catalogItem({ id: 1, uuid: 'wt-1', code: 'OPERATIONAL', name: 'Operacional' }),
        physical_state: { id: 1, uuid: 'ps-1', code: 'LIQUID', name: 'Líquido', is_system: true, is_active: true, created_at: '', updated_at: '' },
        measurement_unit: { id: 1, uuid: 'mu-1', code: 'KG', name: 'Kilogramo', is_system: true, is_active: true, created_at: '', updated_at: '' },
        generation_frequency: null,
        operational_status: catalogItem({ id: 1, uuid: 'os-1', code: 'ACTIVE', name: 'Activo' }),
        waste_stream_assignments: [],
        waste_un_codes: [],
        waste_hazard_characteristics: [],
        created_by: { id: 1, username: 'admin' },
        updated_by: { id: 1, username: 'admin' },
      },
    })
    fetchWasteFilesMock.mockResolvedValue({ files: {} })

    render(<WasteWizard wasteId={77} />)

    await vi.waitFor(() => {
      expect(fetchWasteMock).toHaveBeenCalledWith(77)
    })
    expect(await screen.findByDisplayValue('Solvente Usado')).toBeInTheDocument()
  })

  // Preselección de Categoría de Residuo/Estado Físico (agiliza la captura,
  // sin RN de negocio asociada -- pedido explícito de UX). Códigos
  // verificados contra los seeders reales (`WasteCategorySeeder`/
  // `PhysicalStateSeeder`): 'APROVECHABLE' y 'SOLIDO' (sin tilde).
  test('Paso 1: preselecciona la Categoría "Aprovechable" al crear un residuo nuevo', async () => {
    fetchWasteCategoriesMock.mockResolvedValue({
      ...emptyPage,
      data: [
        catalogItem({ id: 1, uuid: 'wc-1', code: 'INDUSTRIAL', name: 'Industrial' }),
        catalogItem({ id: 2, uuid: 'wc-2', code: 'APROVECHABLE', name: 'Aprovechable' }),
      ],
    })
    render(<WasteWizard />)
    await screen.findByRole('heading', { name: 'Paso 1 de 3 — Identificación y Caracterización' })

    expect(await screen.findByRole('combobox', { name: 'Categoría de Residuo' })).toHaveTextContent('Aprovechable')
  })

  test('Paso 1: preselecciona el Estado Físico "Sólido" al crear un residuo nuevo', async () => {
    fetchPhysicalStatesMock.mockResolvedValue({
      ...emptyPage,
      data: [
        { id: 1, uuid: 'ps-1', code: 'LIQUID', name: 'Líquido', is_system: true, is_active: true, created_at: '', updated_at: '' },
        { id: 2, uuid: 'ps-2', code: 'SOLIDO', name: 'Sólido', is_system: true, is_active: true, created_at: '', updated_at: '' },
      ],
    })
    render(<WasteWizard />)
    await screen.findByRole('heading', { name: 'Paso 1 de 3 — Identificación y Caracterización' })

    expect(await screen.findByRole('combobox', { name: 'Estado Físico' })).toHaveTextContent('Sólido')
  })

  test('al reanudar un borrador con Categoría/Estado Físico ya asignados, no se sobreescriben con los defaults', async () => {
    fetchWasteCategoriesMock.mockResolvedValue({
      ...emptyPage,
      data: [
        catalogItem({ id: 1, uuid: 'wc-1', code: 'INDUSTRIAL', name: 'Industrial' }),
        catalogItem({ id: 2, uuid: 'wc-2', code: 'APROVECHABLE', name: 'Aprovechable' }),
      ],
    })
    fetchPhysicalStatesMock.mockResolvedValue({
      ...emptyPage,
      data: [
        { id: 1, uuid: 'ps-1', code: 'LIQUID', name: 'Líquido', is_system: true, is_active: true, created_at: '', updated_at: '' },
        { id: 2, uuid: 'ps-2', code: 'SOLIDO', name: 'Sólido', is_system: true, is_active: true, created_at: '', updated_at: '' },
      ],
    })
    fetchWasteMock.mockResolvedValue({
      waste: {
        id: 77,
        organization_id: 1,
        branch_id: null,
        waste_category_id: 1,
        code: 'RES-0077',
        name: 'Solvente Usado',
        description: 'Solvente de limpieza',
        status: 'BR',
        waste_danger: null,
        waste_type_id: 1,
        physical_state_id: 1,
        measurement_unit_id: 1,
        average_weight: null,
        generation_frequency_id: null,
        requires_special_transport: false,
        requires_special_ppe: false,
        requires_sds: false,
        requires_characterization: false,
        quantity: null,
        generation_date: null,
        internal_reference: null,
        operational_notes: null,
        is_active: true,
        organization: { id: 1, legal_name: 'Hospital San José' },
        branch: null,
        waste_category: catalogItem({ id: 1, uuid: 'wc-1', code: 'INDUSTRIAL', name: 'Industrial' }),
        waste_type: catalogItem({ id: 1, uuid: 'wt-1', code: 'OPERATIONAL', name: 'Operacional' }),
        physical_state: { id: 1, uuid: 'ps-1', code: 'LIQUID', name: 'Líquido', is_system: true, is_active: true, created_at: '', updated_at: '' },
        measurement_unit: { id: 1, uuid: 'mu-1', code: 'KG', name: 'Kilogramo', is_system: true, is_active: true, created_at: '', updated_at: '' },
        generation_frequency: null,
        operational_status: catalogItem({ id: 1, uuid: 'os-1', code: 'ACTIVE', name: 'Activo' }),
        waste_stream_assignments: [],
        waste_un_codes: [],
        waste_hazard_characteristics: [],
        created_by: { id: 1, username: 'admin' },
        updated_by: { id: 1, username: 'admin' },
      },
    })
    fetchWasteFilesMock.mockResolvedValue({ files: {} })

    render(<WasteWizard wasteId={77} />)

    expect(await screen.findByDisplayValue('Solvente Usado')).toBeInTheDocument()
    expect(await screen.findByRole('combobox', { name: 'Categoría de Residuo' })).toHaveTextContent('Industrial')
    expect(screen.getByRole('combobox', { name: 'Estado Físico' })).toHaveTextContent('Líquido')
  })

  test('"Guardar Borrador" persists without advancing the step', async () => {
    createWasteMock.mockResolvedValue({ waste: { id: 50, name: 'Aceite Lubricante Usado' } })
    render(<WasteWizard />)

    await screen.findByRole('heading', { name: 'Paso 1 de 3 — Identificación y Caracterización' })
    fireEvent.change(screen.getByLabelText('Nombre del Residuo'), { target: { value: 'Aceite Lubricante Usado' } })
    fireEvent.click(screen.getByRole('button', { name: 'Guardar Borrador' }))

    await vi.waitFor(() => {
      expect(createWasteMock).toHaveBeenCalled()
    })
    expect(screen.getByRole('heading', { name: 'Paso 1 de 3 — Identificación y Caracterización' })).toBeInTheDocument()
  })

  test('shows the "Organización" selector only for platform staff', async () => {
    currentUser = { id: 1, is_platform_staff: true, permissions: ['wastes.create', 'wastes.update'] }
    render(<WasteWizard />)
    await screen.findByRole('heading', { name: 'Paso 1 de 3 — Identificación y Caracterización' })

    expect(screen.getByLabelText('Organización')).toBeInTheDocument()
  })

  // Sede se mueve al Paso 1, justo después de Organización (decisión
  // explícita del usuario -- ver plan de este lote): Organización nunca sale
  // del Paso 1 porque el wizard exige elegirla antes de poder avanzar
  // (gate en `persistCore()`).
  test('Paso 1 (platform staff): Sede Generadora aparece inmediatamente después de Organización', async () => {
    currentUser = { id: 1, is_platform_staff: true, permissions: ['wastes.create', 'wastes.update'] }
    const { container } = render(<WasteWizard />)
    await screen.findByRole('heading', { name: 'Paso 1 de 3 — Identificación y Caracterización' })

    expect(screen.getByLabelText('Organización')).toBeInTheDocument()
    expect(screen.getByLabelText('Sede Generadora')).toBeInTheDocument()

    const html = container.innerHTML
    const organizacionIndex = html.indexOf('Organización')
    const sedeIndex = html.indexOf('Sede Generadora')
    const codigoInternoIndex = html.indexOf('Código Interno')

    expect(organizacionIndex).toBeGreaterThan(-1)
    expect(sedeIndex).toBeGreaterThan(organizacionIndex)
    expect(codigoInternoIndex).toBeGreaterThan(sedeIndex)
  })

  // La organización de un residuo es INMUTABLE tras declararlo: el update
  // nunca la manda (`UpdateWastePayload` la omite) y el backend además la
  // descarta. Antes el selector se renderizaba igual que al crear, así que
  // platform staff podía cambiarla, guardar sin error y no pasaba nada -- un
  // no-op silencioso. Ahora se muestra bloqueada, SIN "Quitar" (que era la
  // otra vía para vaciarla y volver al buscador).
  test('al EDITAR, la organización se muestra bloqueada y sin botón "Quitar"', async () => {
    currentUser = { id: 1, is_platform_staff: true, permissions: ['wastes.create', 'wastes.update'] }
    fetchWasteMock.mockResolvedValue({
      waste: {
        id: 77,
        organization_id: 1,
        organization: { id: 1, legal_name: 'Hospital San José' },
        branch_id: null,
        waste_category_id: 1,
        code: 'RES-0077',
        name: 'Solvente Usado',
        description: 'Solvente de limpieza',
        status: 'BR',
        waste_danger: null,
        waste_type_id: 1,
        physical_state_id: 1,
        measurement_unit_id: 1,
        average_weight: null,
        generation_frequency_id: null,
        waste_stream_assignments: [],
        waste_un_codes: [],
        waste_hazard_characteristics: [],
        created_by: { id: 1, username: 'admin' },
        updated_by: { id: 1, username: 'admin' },
      },
    })
    fetchWasteFilesMock.mockResolvedValue({ files: {} })

    render(<WasteWizard wasteId={77} />)

    expect(await screen.findByText('Hospital San José')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Quitar' })).not.toBeInTheDocument()
    expect(screen.getByText(/no se puede cambiar después de declarar/i)).toBeInTheDocument()
    // Tampoco se pide el catálogo: no hay nada que elegir.
    expect(searchOrganizationsMock).not.toHaveBeenCalled()
  })

  test('al CREAR, la organización sigue siendo editable (con "Quitar")', async () => {
    currentUser = { id: 1, is_platform_staff: true, permissions: ['wastes.create', 'wastes.update'] }
    render(<WasteWizard />)
    await screen.findByRole('heading', { name: 'Paso 1 de 3 — Identificación y Caracterización' })

    const input = screen.getByLabelText('Organización')
    fireEvent.focus(input)
    fireEvent.click(await screen.findByText(/Hospital San José/))

    expect(await screen.findByRole('button', { name: 'Quitar' })).toBeInTheDocument()
    expect(screen.queryByText(/no se puede cambiar después de declarar/i)).not.toBeInTheDocument()
  })

  test('hides the "Organización" selector for a tenant actor', async () => {
    render(<WasteWizard />)
    await screen.findByRole('heading', { name: 'Paso 1 de 3 — Identificación y Caracterización' })

    expect(screen.queryByLabelText('Organización')).not.toBeInTheDocument()
  })

  // OrganizationQuickSelect (RN: catálogo de organizaciones acotado, ver su
  // docblock) reemplaza a OrganizationSearchSelect en este paso -- carga el
  // catálogo completo UNA vez (sin `q`) y filtra en memoria, sin disparar
  // una petición nueva por cada tecla.
  test('"Organización" (platform staff): loads the catalog once and filters in memory without extra network calls', async () => {
    currentUser = { id: 1, is_platform_staff: true, permissions: ['wastes.create', 'wastes.update'] }
    render(<WasteWizard />)
    await screen.findByRole('heading', { name: 'Paso 1 de 3 — Identificación y Caracterización' })

    await vi.waitFor(() => expect(searchOrganizationsMock).toHaveBeenCalledTimes(1))
    expect(searchOrganizationsMock).toHaveBeenCalledWith(expect.objectContaining({ perPage: 50 }))
    expect(searchOrganizationsMock.mock.calls[0][0]).not.toHaveProperty('q')

    const input = screen.getByLabelText('Organización')
    fireEvent.focus(input)
    fireEvent.change(input, { target: { value: 'hospital' } })

    expect(await screen.findByText(/Hospital San José/)).toBeInTheDocument()
    expect(screen.queryByText(/EcoRecicla/)).not.toBeInTheDocument()
    // Ninguna tecla adicional debe volver a llamar al backend.
    expect(searchOrganizationsMock).toHaveBeenCalledTimes(1)

    fireEvent.click(screen.getByText(/Hospital San José/))
    expect(screen.getByText('Hospital San José')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Quitar' })).toBeInTheDocument()

    fireEvent.click(screen.getByRole('button', { name: 'Quitar' }))
    expect(screen.getByLabelText('Organización')).toHaveValue('')
  })

  // El Paso 5 (viejo "Confirmación y Envío") desaparece como paso de
  // navegación -- su checklist "VALIDACIÓN FINAL" y el texto legal exacto
  // (Decreto 1076 de 2015) migran al final del nuevo Paso 3 (Evidencias y
  // Documentos), antes de la botonera.
  test('Paso 3: muestra "VALIDACIÓN FINAL" y el texto legal antes del botón de envío', async () => {
    createWasteMock.mockResolvedValue({ waste: { id: 50, name: 'Aceite Lubricante Usado' } })
    const { container } = render(<WasteWizard />)

    await screen.findByRole('heading', { name: 'Paso 1 de 3 — Identificación y Caracterización' })
    fireEvent.change(screen.getByLabelText('Nombre del Residuo'), { target: { value: 'Aceite Lubricante Usado' } })
    fireEvent.click(screen.getByRole('button', { name: /Siguiente/ }))
    await screen.findByRole('heading', { name: 'Paso 2 de 3 — Información de Generación' })
    fireEvent.click(screen.getByRole('button', { name: /Siguiente/ }))
    await screen.findByRole('heading', { name: 'Paso 3 de 3 — Evidencias y Documentos' })

    expect(screen.getByText('VALIDACIÓN FINAL')).toBeInTheDocument()
    expect(
      screen.getByText(/Declaro bajo juramento que la información consignada en este formulario es verídica y completa/)
    ).toBeInTheDocument()
    expect(screen.getByText(/Decreto 1076 de 2015/)).toBeInTheDocument()
    expect(screen.getByRole('button', { name: /Enviar Declaración/ })).toBeInTheDocument()

    const html = container.innerHTML
    const validacionIndex = html.indexOf('VALIDACIÓN FINAL')
    const legalIndex = html.indexOf('Decreto 1076 de 2015')
    const submitIndex = html.indexOf('Enviar Declaración')

    expect(validacionIndex).toBeGreaterThan(-1)
    expect(legalIndex).toBeGreaterThan(validacionIndex)
    expect(submitIndex).toBeGreaterThan(legalIndex)
  })

  // El grid de resumen del viejo Paso 5 (Categoría/Sede/Frecuencia) se
  // integra al panel lateral "Resumen de Declaración", visible en todos los
  // pasos.
  test('Panel lateral: muestra Categoría/Sede/Frecuencia una vez llenados', async () => {
    createWasteMock.mockResolvedValue({ waste: { id: 50, name: 'Aceite Lubricante Usado' } })
    render(<WasteWizard />)
    await screen.findByRole('heading', { name: 'Paso 1 de 3 — Identificación y Caracterización' })

    fireEvent.click(screen.getByRole('combobox', { name: 'Categoría de Residuo' }))
    fireEvent.click(await screen.findByRole('option', { name: 'Industrial' }))

    fireEvent.click(screen.getByRole('combobox', { name: 'Sede Generadora' }))
    fireEvent.click(await screen.findByRole('option', { name: 'Sede Principal' }))

    fireEvent.change(screen.getByLabelText('Nombre del Residuo'), { target: { value: 'Aceite Lubricante Usado' } })
    fireEvent.click(screen.getByRole('button', { name: /Siguiente/ }))
    await screen.findByRole('heading', { name: 'Paso 2 de 3 — Información de Generación' })

    fireEvent.click(screen.getByRole('combobox', { name: 'Frecuencia de Generación' }))
    fireEvent.click(await screen.findByRole('option', { name: 'Mensual' }))

    const panel = screen.getByText('INFORMACIÓN DEL RESIDUO').closest('div') as HTMLElement
    expect(panel).toHaveTextContent('Categoría')
    expect(panel).toHaveTextContent('Industrial')
    expect(panel).toHaveTextContent('Sede')
    expect(panel).toHaveTextContent('Sede Principal')
    expect(panel).toHaveTextContent('Frecuencia')
    expect(panel).toHaveTextContent('Mensual')
  })

  // Bug de staging (NOTAS-PRUEBAS-STAGING.md, "Residuos / Residuos
  // Preaprobados"): las 3 zonas de carga del Paso 3 invitaban a
  // arrastrar-soltar pero no tenían handlers de drag-and-drop -- al soltar
  // un archivo el navegador ejecutaba su acción por defecto (abrirlo en una
  // pestaña nueva) en vez de adjuntarlo.
  // RN-047: el sistema PROPONE el código interno y el usuario puede
  // cambiarlo (decisión del usuario, 2026-11-03, opción 3).
  describe('Código interno (RN-047)', () => {
    function draftWaste(code: string | null) {
      return {
        waste: {
          id: 77, organization_id: 1, branch_id: null, waste_category_id: 1, code, name: 'Solvente Usado',
          description: null, status: 'BR', waste_danger: null, physical_state_id: 1, measurement_unit_id: 1,
          generation_frequency_id: null, quantity: null, internal_reference: null, operational_notes: null,
          organization: { id: 1, legal_name: 'Hospital San José' },
          waste_stream_assignments: [], waste_un_codes: [], waste_hazard_characteristics: [],
        },
      }
    }

    test('al crear, propone el código del sistema y lo envía', async () => {
      createWasteMock.mockResolvedValue({ waste: { id: 50, code: 'RES-0004', name: 'Aceite' } })
      render(<WasteWizard />)

      expect(await screen.findByDisplayValue('RES-0004')).toBeEnabled()
      expect(fetchNextWasteCodeMock).toHaveBeenCalledWith(undefined)
      fireEvent.change(screen.getByLabelText('Nombre del Residuo'), { target: { value: 'Aceite' } })
      fireEvent.click(screen.getByRole('button', { name: /Siguiente/ }))

      await vi.waitFor(() => {
        expect(createWasteMock).toHaveBeenCalledWith(expect.objectContaining({ code: 'RES-0004' }))
      })
    })

    test('el usuario puede reemplazar el código propuesto', async () => {
      createWasteMock.mockResolvedValue({ waste: { id: 50, code: 'ACEITE-01', name: 'Aceite' } })
      render(<WasteWizard />)

      const codeInput = await screen.findByDisplayValue('RES-0004')
      fireEvent.change(codeInput, { target: { value: 'ACEITE-01' } })
      fireEvent.change(screen.getByLabelText('Nombre del Residuo'), { target: { value: 'Aceite' } })
      fireEvent.click(screen.getByRole('button', { name: /Siguiente/ }))

      await vi.waitFor(() => {
        expect(createWasteMock).toHaveBeenCalledWith(expect.objectContaining({ code: 'ACEITE-01' }))
      })
    })

    test('al crear con el código vacío, se guarda el que asigna el sistema para los pasos siguientes', async () => {
      createWasteMock.mockResolvedValue({ waste: { id: 50, code: 'RES-0009', name: 'Aceite' } })
      render(<WasteWizard />)

      fireEvent.change(await screen.findByDisplayValue('RES-0004'), { target: { value: '' } })
      fireEvent.change(screen.getByLabelText('Nombre del Residuo'), { target: { value: 'Aceite' } })
      fireEvent.click(screen.getByRole('button', { name: /Siguiente/ }))

      await vi.waitFor(() => {
        expect(createWasteMock).toHaveBeenCalledWith(expect.objectContaining({ code: undefined }))
      })
      await screen.findByRole('heading', { name: 'Paso 2 de 3 — Información de Generación' })
      fireEvent.click(screen.getByRole('button', { name: /Siguiente/ }))
      await vi.waitFor(() => {
        expect(updateWasteMock).toHaveBeenCalledWith(50, expect.objectContaining({ code: 'RES-0009' }))
      })
    })

    test('platform staff no recibe propuesta hasta elegir la organización', async () => {
      currentUser = { id: 1, is_platform_staff: true, permissions: ['wastes.create', 'wastes.update'] }
      render(<WasteWizard />)
      await screen.findByRole('heading', { name: 'Paso 1 de 3 — Identificación y Caracterización' })

      expect(fetchNextWasteCodeMock).not.toHaveBeenCalled()
      expect(screen.getByLabelText('Código Interno')).toHaveValue('')
    })

    test('al editar, muestra el código guardado sin pedir una propuesta nueva', async () => {
      fetchWasteMock.mockResolvedValue(draftWaste('RES-0077'))
      fetchWasteFilesMock.mockResolvedValue({ files: {} })
      render(<WasteWizard wasteId={77} />)

      expect(await screen.findByDisplayValue('RES-0077')).toBeEnabled()
      expect(fetchNextWasteCodeMock).not.toHaveBeenCalled()
    })

    test('Código Interno pasa a obligatorio (`*` dinámico) cuando el residuo ya está guardado', async () => {
      fetchWasteMock.mockResolvedValue(draftWaste('RES-0077'))
      fetchWasteFilesMock.mockResolvedValue({ files: {} })
      render(<WasteWizard wasteId={77} />)
      await screen.findByDisplayValue('RES-0077')

      expect(screen.getByText('Código Interno', { selector: 'label' })).toHaveAttribute('data-required')
      expect(screen.getByLabelText('Código Interno')).toHaveAttribute('aria-required', 'true')
    })

    test('al editar, no deja guardar el residuo sin código', async () => {
      fetchWasteMock.mockResolvedValue(draftWaste('RES-0077'))
      fetchWasteFilesMock.mockResolvedValue({ files: {} })
      render(<WasteWizard wasteId={77} />)

      fireEvent.change(await screen.findByDisplayValue('RES-0077'), { target: { value: '  ' } })
      fireEvent.click(screen.getByRole('button', { name: /Siguiente/ }))

      expect(await screen.findByText('El código interno es obligatorio.')).toBeInTheDocument()
      expect(updateWasteMock).not.toHaveBeenCalled()
    })
  })

  describe('Paso 3: arrastrar y soltar archivos (drag-and-drop)', () => {
    // La zona de la SDS ya no depende de ninguna casilla del Paso 1: desde
    // 2026-08-13 está siempre visible y es opcional (el requisito lo marca el
    // Gestor al evaluar, después de la declaración).
    async function goToStep3() {
      createWasteMock.mockResolvedValue({ waste: { id: 50, name: 'Aceite Lubricante Usado' } })
      render(<WasteWizard />)

      await screen.findByRole('heading', { name: 'Paso 1 de 3 — Identificación y Caracterización' })
      fireEvent.change(screen.getByLabelText('Nombre del Residuo'), { target: { value: 'Aceite Lubricante Usado' } })
      fireEvent.click(screen.getByRole('button', { name: /Siguiente/ }))
      await screen.findByRole('heading', { name: 'Paso 2 de 3 — Información de Generación' })

      fireEvent.click(screen.getByRole('button', { name: /Siguiente/ }))
      await screen.findByRole('heading', { name: 'Paso 3 de 3 — Evidencias y Documentos' })
    }

    test('soltar una foto sobre la zona de fotos la sube (en vez de dejar que el navegador la abra)', async () => {
      await goToStep3()
      uploadFileMock.mockResolvedValue({ file: { id: 1, original_filename: 'foto.jpg' } })

      const input = screen.getByLabelText('Seleccionar fotos')
      const dropzone = input.closest('label')
      expect(dropzone).not.toBeNull()

      const file = new File(['foto'], 'foto.jpg', { type: 'image/jpeg' })
      fireEvent.drop(dropzone as HTMLElement, { dataTransfer: { files: [file] } })

      await vi.waitFor(() => {
        expect(uploadFileMock).toHaveBeenCalledWith(
          expect.objectContaining({ file, entityType: 'WASTE', entityId: 50, fileCategory: 'WASTE_PHOTO' })
        )
      })
      expect(await screen.findByText('1 foto(s) cargada(s)')).toBeInTheDocument()
    })

    test('soltar un PDF sobre la zona de Ficha de Seguridad (SDS) lo sube', async () => {
      await goToStep3()
      uploadFileMock.mockResolvedValue({ file: { id: 2, original_filename: 'sds.pdf' } })

      const input = screen.getByLabelText('Adjuntar Ficha de Seguridad')
      const dropzone = input.closest('label')
      expect(dropzone).not.toBeNull()

      const file = new File(['sds'], 'sds.pdf', { type: 'application/pdf' })
      fireEvent.drop(dropzone as HTMLElement, { dataTransfer: { files: [file] } })

      await vi.waitFor(() => {
        expect(uploadFileMock).toHaveBeenCalledWith(
          expect.objectContaining({ file, entityType: 'WASTE', entityId: 50, fileCategory: 'SDS' })
        )
      })
      expect(await screen.findByText('sds.pdf')).toBeInTheDocument()
    })

    test('soltar un documento adicional sobre su zona lo sube', async () => {
      await goToStep3()
      uploadFileMock.mockResolvedValue({ file: { id: 3, original_filename: 'manifiesto.pdf' } })

      const input = screen.getByLabelText('Adjuntar documento adicional')
      const dropzone = input.closest('label')
      expect(dropzone).not.toBeNull()

      const file = new File(['doc'], 'manifiesto.pdf', { type: 'application/pdf' })
      fireEvent.drop(dropzone as HTMLElement, { dataTransfer: { files: [file] } })

      await vi.waitFor(() => {
        expect(uploadFileMock).toHaveBeenCalledWith(
          expect.objectContaining({ file, entityType: 'WASTE', entityId: 50, fileCategory: 'ADDITIONAL_DOCUMENT' })
        )
      })
      expect(await screen.findByText('manifiesto.pdf')).toBeInTheDocument()
    })

    test('soltar más fotos de las permitidas respeta MAX_PHOTOS (5)', async () => {
      await goToStep3()
      uploadFileMock.mockImplementation(({ file }: { file: File }) =>
        Promise.resolve({ file: { id: Math.random(), original_filename: file.name } })
      )

      const input = screen.getByLabelText('Seleccionar fotos')
      const dropzone = input.closest('label') as HTMLElement

      const files = Array.from({ length: 6 }, (_, index) => new File(['f'], `foto-${index}.jpg`, { type: 'image/jpeg' }))
      fireEvent.drop(dropzone, { dataTransfer: { files } })

      await vi.waitFor(() => {
        expect(screen.getByText('5 foto(s) cargada(s)')).toBeInTheDocument()
      })
      expect(uploadFileMock).toHaveBeenCalledTimes(5)
    })
  })
})
