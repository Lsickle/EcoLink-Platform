import { fireEvent, render, screen, within } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { ApiValidationError } from 'app/features/admin/api'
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
const fetchWastePreapprovedCatalogMock = vi.fn()
const applyPreapprovedSourceMock = vi.fn()
const clearPreapprovedSourceMock = vi.fn()
const deleteFileMock = vi.fn()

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
    fetchWastePreapprovedCatalog: (...args: unknown[]) => fetchWastePreapprovedCatalogMock(...args),
    applyPreapprovedSource: (...args: unknown[]) => applyPreapprovedSourceMock(...args),
    clearPreapprovedSource: (...args: unknown[]) => clearPreapprovedSourceMock(...args),
    deleteFile: (...args: unknown[]) => deleteFileMock(...args),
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
    // Spec 005 (FR-015): el asistente ya no pide "Sede Generadora".
    expect(screen.queryByText('Sede Generadora')).not.toBeInTheDocument()
    expect(screen.getByText('Categoría de Residuo', { selector: 'label' })).toHaveAttribute('data-required')
    // Regla 2026-11-05 (RN-041/D-R01 corregida, RN-044): sin peligrosidad ni
    // corriente Y/A, la clasificación es opcional -- sin `*` fijo.
    expect(screen.getByText('CORRIENTES REGULATORIAS')).not.toHaveAttribute('data-required')
    expect(screen.getByText('CARACTERÍSTICAS DE PELIGROSIDAD')).not.toHaveAttribute('data-required')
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
    expect(screen.getByText('FOTOGRAFÍAS DEL RESIDUO')).not.toHaveAttribute('data-required')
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

  // Spec 004, US2 escenario 1: la tarjeta "Residuo Preaprobado" queda
  // habilitada; "Residuo Existente" sigue en "Próximamente".
  test('"Residuo Existente" sigue deshabilitada con "Próximamente" y "Residuo Preaprobado" queda habilitada', async () => {
    render(<WasteWizard />)
    await screen.findByRole('heading', { name: 'Paso 1 de 3 — Identificación y Caracterización' })

    expect(screen.getByRole('radio', { name: /Residuo Existente/ })).toBeDisabled()
    const preapproved = screen.getByRole('radio', { name: /Residuo Preaprobado/ })
    expect(preapproved).toBeEnabled()
    expect(preapproved.closest('label')).not.toHaveAttribute('title', 'Próximamente')
    expect(screen.getByRole('radio', { name: /Residuo Nuevo/ })).toBeChecked()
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

  // Forma de `GET wastes/{id}/preapproved-matches` desde el ajuste de
  // seguridad de spec 004: igual a un elemento del catálogo
  // (`PreapprovedCatalogItem`), sin precios ni restricciones.
  function preapprovedMatch(overrides: Partial<Record<string, unknown>> = {}) {
    return {
      treatment_approval_id: 42,
      preapproved_waste: {
        id: 30,
        name: 'Aceite usado tipo',
        description: null,
        waste_streams: [{ id: 1, code: 'Y8', tipo: 'Y' }],
        un_codes: [],
        hazard_characteristics: [],
        has_sds: false,
      },
      organization: { id: 2, legal_name: 'EcoGestor SAS' },
      branch_treatment: { id: 11, treatment: { id: 4, name: 'Reciclaje' }, branch: { id: 8, name: 'Planta Sur' } },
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

  // Spec 006, US8: sugerencia de un Gestor alcanzado solo vía Subgestor.
  test('Paso 1: sugerencia enmascarada (branch null) muestra el Subgestor y el preaprobado sin sede', async () => {
    createWasteMock.mockResolvedValue({ waste: { id: 50, name: 'Aceite Lubricante Usado' } })
    syncWasteWasteStreamsMock.mockResolvedValue({ waste: { id: 50, waste_hazard_characteristics: [], waste_danger: null } })
    fetchWastePreapprovedMatchesMock.mockResolvedValue({
      matches: [
        preapprovedMatch({
          organization: { id: 9, legal_name: 'LogVerde SAS' },
          branch_treatment: { id: 11, treatment: { id: 4, name: 'Reciclaje' }, branch: null },
        }),
      ],
    })

    render(<WasteWizard />)
    await screen.findByRole('heading', { name: 'Paso 1 de 3 — Identificación y Caracterización' })
    fireEvent.change(screen.getByLabelText('Nombre del Residuo'), { target: { value: 'Aceite Lubricante Usado' } })
    fireEvent.click(screen.getByRole('combobox', { name: '+ Agregar Y' }))
    fireEvent.click(await screen.findByRole('option', { name: /Y8/ }))

    expect(await screen.findByText('Reciclaje · LogVerde SAS')).toBeInTheDocument()
    const origin = screen.getByText('Aceite usado tipo')
    expect(origin).toHaveTextContent(/^Aceite usado tipo$/)
    expect(origin.parentElement).not.toHaveTextContent(/null|undefined|Planta Sur/)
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

  // Spec 004, FR-017b/FR-017c (T015): en Borrador, usar la sugerencia solo
  // deja elegido el tratamiento (200 `{ waste, inherited: false }`); la
  // herencia ocurre al declarar. El mensaje no debe decir que el Gestor tiene
  // que confirmar nada.
  test('Paso 1: "Usar este tratamiento" calls usePreapprovedTreatmentMatch and says the treatment is chosen and inherited on declare (FR-017c)', async () => {
    createWasteMock.mockResolvedValue({ waste: { id: 50, name: 'Aceite Lubricante Usado' } })
    fetchWastePreapprovedMatchesMock.mockResolvedValue({ matches: [preapprovedMatch()] })
    usePreapprovedTreatmentMatchMock.mockResolvedValue({
      waste: { id: 50, status: 'BR', preapproved_source_mode: 'SUGGESTION', preapproved_source_approval_id: 42 },
      inherited: false,
    })

    render(<WasteWizard />)
    await screen.findByRole('heading', { name: 'Paso 1 de 3 — Identificación y Caracterización' })
    fireEvent.change(screen.getByLabelText('Nombre del Residuo'), { target: { value: 'Aceite Lubricante Usado' } })

    fireEvent.click(screen.getByRole('combobox', { name: '+ Agregar Y' }))
    const option = await screen.findByRole('option', { name: /Y8/ })
    fireEvent.click(option)

    await screen.findByText('Tratamiento Preaprobado Detectado')
    // Ya no llegan precio ni restricciones: se muestra el preaprobado de origen.
    expect(screen.getByText(/Planta Sur · Aceite usado tipo/)).toBeInTheDocument()
    expect(screen.queryByText(/COP/)).not.toBeInTheDocument()
    fireEvent.click(screen.getByRole('button', { name: 'Usar este tratamiento' }))

    await vi.waitFor(() => {
      expect(usePreapprovedTreatmentMatchMock).toHaveBeenCalledWith(50, 42)
    })
    expect(
      await screen.findByText(
        'Tratamiento elegido. Al declarar, el residuo heredará la aprobación técnica y quedará Aprobado, listo para usarse en Solicitudes de Servicio.'
      )
    ).toBeInTheDocument()
    expect(screen.queryByText(/debe confirmarla|Gestor debe confirmar/i)).not.toBeInTheDocument()
  })

  describe('Declarar desde una sugerencia preaprobada (spec 004, US4)', () => {
    // Borrador listo para declarar: todo el checklist final completo. Corriente
    // Y8 => residuo peligroso, así que también trae la ficha SDS.
    function readyDraft() {
      return {
        id: 77,
        organization_id: 1,
        branch_id: 3,
        waste_category_id: 1,
        code: 'RES-0077',
        name: 'Aceite Lubricante Usado',
        description: 'Aceite de motor',
        status: 'BR',
        waste_danger: null,
        waste_type_id: 1,
        physical_state_id: 1,
        measurement_unit_id: 1,
        average_weight: null,
        generation_frequency_id: 1,
        requires_special_transport: false,
        requires_special_ppe: false,
        requires_sds: false,
        requires_characterization: false,
        quantity: '10',
        generation_date: null,
        internal_reference: null,
        operational_notes: null,
        is_active: true,
        organization: { id: 1, legal_name: 'Hospital San José' },
        branch: { id: 3, name: 'Sede Principal' },
        waste_category: catalogItem({ id: 1, uuid: 'wc-1', code: 'INDUSTRIAL', name: 'Industrial' }),
        waste_type: catalogItem({ id: 1, uuid: 'wt-1', code: 'OPERATIONAL', name: 'Operacional' }),
        physical_state: { id: 1, uuid: 'ps-1', code: 'LIQUID', name: 'Líquido', is_system: true, is_active: true, created_at: '', updated_at: '' },
        measurement_unit: { id: 1, uuid: 'mu-1', code: 'KG', name: 'Kilogramo', is_system: true, is_active: true, created_at: '', updated_at: '' },
        generation_frequency: { id: 1, uuid: 'gf-1', code: 'MONTHLY', name: 'Mensual', is_system: true, is_active: true, created_at: '', updated_at: '' },
        operational_status: catalogItem({ id: 1, uuid: 'os-1', code: 'ACTIVE', name: 'Activo' }),
        waste_stream_assignments: [{ id: 1, waste_stream_id: 1, waste_stream: { id: 1, code: 'Y8', name: 'Aceites minerales', tipo: 'Y' } }],
        waste_un_codes: [],
        // RN-044 (regla del 2026-11-05): con corriente Y8 el residuo debe tener
        // al menos una característica de peligrosidad para poder declararse.
        waste_hazard_characteristics: [{ id: 1, hazard_characteristic_id: 2, hazard_characteristic: { id: 2, code: 'TOXICO', name: 'Tóxico' } }],
        created_by: { id: 1, username: 'admin' },
        updated_by: { id: 1, username: 'admin' },
      }
    }

    function file(id: number, category: string) {
      return { id, original_filename: `${category}-${id}.pdf`, file_category: category, mime_type: 'application/pdf', size_bytes: 10 }
    }

    beforeEach(() => {
      fetchWasteMock.mockResolvedValue({ waste: readyDraft() })
      fetchWasteFilesMock.mockResolvedValue({ files: { WASTE_PHOTO: [file(1, 'WASTE_PHOTO')], SDS: [file(2, 'SDS')] } })
      updateWasteMock.mockResolvedValue({ waste: { id: 77 } })
      fetchWastePreapprovedMatchesMock.mockResolvedValue({ matches: [preapprovedMatch()] })
      usePreapprovedTreatmentMatchMock.mockResolvedValue({
        waste: { id: 77, status: 'BR', preapproved_source_mode: 'SUGGESTION', preapproved_source_approval_id: 42 },
        inherited: false,
      })
    })

    async function useSuggestionAndGoToStep3() {
      render(<WasteWizard wasteId={77} />)
      await screen.findByText('Tratamiento Preaprobado Detectado')
      fireEvent.click(screen.getByRole('button', { name: 'Usar este tratamiento' }))
      await vi.waitFor(() => {
        expect(usePreapprovedTreatmentMatchMock).toHaveBeenCalledWith(77, 42)
      })
      await screen.findByText(/Tratamiento elegido/)
      fireEvent.click(screen.getByRole('button', { name: /Siguiente/ }))
      await screen.findByRole('heading', { name: 'Paso 2 de 3 — Información de Generación' })
      fireEvent.click(screen.getByRole('button', { name: /Siguiente/ }))
      await screen.findByRole('heading', { name: 'Paso 3 de 3 — Evidencias y Documentos' })
    }

    // FR-011/FR-017b: el residuo sigue en Borrador tras usar la sugerencia,
    // así que Declarar funciona y hereda la aprobación técnica (queda CLS).
    test('después de usar la sugerencia, Declarar funciona y confirma que heredó la aprobación técnica y quedó Aprobado (spec 008)', async () => {
      submitWasteMock.mockResolvedValue({
        waste: { id: 77, status: 'CLS' },
        inherited_treatment_approval: {
          id: 300,
          waste_id: 77,
          technical_status: 'APPROVED',
          commercial_status: 'DRAFT',
          organization: { id: 2, legal_name: 'EcoGestor SAS' },
          branch_treatment: { id: 11, treatment: { id: 4, name: 'Reciclaje' }, branch: { id: 8, name: 'Planta Sur' } },
        },
        preapproved_warning: null,
      })

      await useSuggestionAndGoToStep3()
      const submitButton = screen.getByRole('button', { name: /Enviar Declaración/ })
      expect(submitButton).toBeEnabled()
      fireEvent.click(submitButton)

      await vi.waitFor(() => {
        expect(submitWasteMock).toHaveBeenCalledWith(77)
      })
      expect(
        await screen.findByText(
          'Residuo declarado. Heredó la aprobación técnica de Reciclaje (EcoGestor SAS) y quedó Aprobado: ya puede usarse en Solicitudes de Servicio.'
        )
      ).toBeInTheDocument()
      expect(screen.queryByRole('alert')).not.toBeInTheDocument()
      // Ya no es un Borrador: no se puede volver a declarar.
      expect(screen.getByRole('button', { name: /Enviar Declaración/ })).toBeDisabled()

      fireEvent.click(screen.getByRole('button', { name: 'Ver residuo' }))
      expect(pushMock).toHaveBeenCalledWith('/admin/wastes/77')
    })

    // FR-013: el preaprobado dejó de ser válido al declarar; el residuo queda
    // Declarado sin heredar y se muestra el aviso del backend.
    test('si la declaración trae preapproved_warning, lo muestra como aviso y no navega sola', async () => {
      submitWasteMock.mockResolvedValue({
        waste: { id: 77, status: 'DEC' },
        inherited_treatment_approval: null,
        preapproved_warning: 'El tratamiento preaprobado elegido ya no está disponible.',
      })

      await useSuggestionAndGoToStep3()
      fireEvent.click(screen.getByRole('button', { name: /Enviar Declaración/ }))

      const alert = await screen.findByRole('alert')
      expect(alert).toHaveTextContent('Residuo declarado sin heredar el tratamiento preaprobado.')
      expect(alert).toHaveTextContent('El tratamiento preaprobado elegido ya no está disponible.')
      expect(pushMock).not.toHaveBeenCalled()
      expect(screen.getByRole('button', { name: /Enviar Declaración/ })).toBeDisabled()
    })

    test('sin herencia ni aviso, declarar navega al detalle como siempre', async () => {
      fetchWastePreapprovedMatchesMock.mockResolvedValue({ matches: [] })
      submitWasteMock.mockResolvedValue({
        waste: { id: 77, status: 'DEC' },
        inherited_treatment_approval: null,
        preapproved_warning: null,
      })

      render(<WasteWizard wasteId={77} />)
      await screen.findByDisplayValue('Aceite Lubricante Usado')
      fireEvent.click(screen.getByRole('button', { name: /Siguiente/ }))
      await screen.findByRole('heading', { name: 'Paso 2 de 3 — Información de Generación' })
      fireEvent.click(screen.getByRole('button', { name: /Siguiente/ }))
      await screen.findByRole('heading', { name: 'Paso 3 de 3 — Evidencias y Documentos' })
      fireEvent.click(screen.getByRole('button', { name: /Enviar Declaración/ }))

      await vi.waitFor(() => {
        expect(pushMock).toHaveBeenCalledWith('/admin/wastes/77')
      })
    })

    // Fotografías siempre opcionales al declarar (decisión del usuario,
    // 2026-11-05): un borrador completo sin ninguna foto se puede declarar.
    test('sin fotografías adjuntas, Enviar Declaración queda habilitado', async () => {
      fetchWastePreapprovedMatchesMock.mockResolvedValue({ matches: [] })
      fetchWasteFilesMock.mockResolvedValue({ files: { SDS: [file(2, 'SDS')] } })

      render(<WasteWizard wasteId={77} />)
      await screen.findByDisplayValue('Aceite Lubricante Usado')
      fireEvent.click(screen.getByRole('button', { name: /Siguiente/ }))
      await screen.findByRole('heading', { name: 'Paso 2 de 3 — Información de Generación' })
      fireEvent.click(screen.getByRole('button', { name: /Siguiente/ }))
      await screen.findByRole('heading', { name: 'Paso 3 de 3 — Evidencias y Documentos' })

      expect(screen.getByText('FOTOGRAFÍAS DEL RESIDUO')).not.toHaveAttribute('data-required')
      expect(screen.getByText('Fotografías (opcional)')).toBeInTheDocument()
      expect(screen.getByRole('button', { name: /Enviar Declaración/ })).toBeEnabled()
    })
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

  // Organización nunca sale del Paso 1 porque el wizard exige elegirla antes
  // de poder avanzar (gate en `persistCore()`). Spec 005 (FR-015): la "Sede
  // Generadora" que la acompañaba se quitó; el residuo es de la organización y
  // aplica en todas sus sedes salvo exclusión desde el detalle de la sede.
  test('Paso 1 (platform staff): Organización sigue al inicio y ya no hay Sede Generadora', async () => {
    currentUser = { id: 1, is_platform_staff: true, permissions: ['wastes.create', 'wastes.update'] }
    const { container } = render(<WasteWizard />)
    await screen.findByRole('heading', { name: 'Paso 1 de 3 — Identificación y Caracterización' })

    expect(screen.getByLabelText('Organización')).toBeInTheDocument()
    expect(screen.queryByLabelText('Sede Generadora')).not.toBeInTheDocument()

    const html = container.innerHTML
    const organizacionIndex = html.indexOf('Organización')
    const codigoInternoIndex = html.indexOf('Código Interno')

    expect(organizacionIndex).toBeGreaterThan(-1)
    expect(codigoInternoIndex).toBeGreaterThan(organizacionIndex)
  })

  // Spec 005 (FR-015, FR-016): se declara sin sede, para toda la organización.
  describe('sin Sede Generadora (spec 005)', () => {
    test('no pide sedes, no manda branch_id y no la lista en la validación del paso', async () => {
      createWasteMock.mockResolvedValue({ waste: { id: 50, name: 'Aceite Lubricante Usado' } })
      render(<WasteWizard />)
      await screen.findByRole('heading', { name: 'Paso 1 de 3 — Identificación y Caracterización' })

      expect(fetchBranchesMock).not.toHaveBeenCalled()
      expect(screen.queryByText(/Sede generadora/i)).not.toBeInTheDocument()

      fireEvent.change(screen.getByLabelText('Nombre del Residuo'), { target: { value: 'Aceite Lubricante Usado' } })
      fireEvent.click(screen.getByRole('button', { name: /Siguiente/ }))
      await screen.findByRole('heading', { name: 'Paso 2 de 3 — Información de Generación' })

      const [payload] = createWasteMock.mock.calls[0]
      expect(payload).not.toHaveProperty('branch_id')
    })

    test('al retomar un borrador con sede guardada, no la reenvía ni la muestra', async () => {
      fetchWasteMock.mockResolvedValue({
        waste: {
          id: 77,
          organization_id: 1,
          branch_id: 3,
          waste_category_id: 1,
          code: 'RES-0077',
          name: 'Aceite Lubricante Usado',
          description: null,
          status: 'BR',
          physical_state_id: null,
          measurement_unit_id: null,
          generation_frequency_id: null,
          quantity: null,
          internal_reference: null,
          operational_notes: null,
          organization: { id: 1, legal_name: 'Hospital San José' },
          branch: { id: 3, name: 'Sede Principal' },
          waste_stream_assignments: [],
          waste_un_codes: [],
          waste_hazard_characteristics: [],
        },
      })
      fetchWasteFilesMock.mockResolvedValue({ files: {} })
      updateWasteMock.mockResolvedValue({ waste: { id: 77 } })
      render(<WasteWizard wasteId={77} />)
      await screen.findByDisplayValue('Aceite Lubricante Usado')

      expect(screen.queryByText('Sede Principal')).not.toBeInTheDocument()

      fireEvent.click(screen.getByRole('button', { name: /Siguiente/ }))
      await screen.findByRole('heading', { name: 'Paso 2 de 3 — Información de Generación' })
      fireEvent.click(screen.getByRole('button', { name: /Siguiente/ }))
      await screen.findByRole('heading', { name: 'Paso 3 de 3 — Evidencias y Documentos' })

      expect(screen.queryByText(/Sede generadora/i)).not.toBeInTheDocument()
      await vi.waitFor(() => expect(updateWasteMock).toHaveBeenCalled())
      for (const [, payload] of updateWasteMock.mock.calls) {
        expect(payload).not.toHaveProperty('branch_id')
      }
    })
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

  // El grid de resumen del viejo Paso 5 (Categoría/Frecuencia) se integra al
  // panel lateral "Resumen de Declaración", visible en todos los pasos. Spec
  // 005 (FR-015): la Sede ya no aparece.
  test('Panel lateral: muestra Categoría/Frecuencia una vez llenados, sin Sede', async () => {
    createWasteMock.mockResolvedValue({ waste: { id: 50, name: 'Aceite Lubricante Usado' } })
    render(<WasteWizard />)
    await screen.findByRole('heading', { name: 'Paso 1 de 3 — Identificación y Caracterización' })

    fireEvent.click(screen.getByRole('combobox', { name: 'Categoría de Residuo' }))
    fireEvent.click(await screen.findByRole('option', { name: 'Industrial' }))

    fireEvent.change(screen.getByLabelText('Nombre del Residuo'), { target: { value: 'Aceite Lubricante Usado' } })
    fireEvent.click(screen.getByRole('button', { name: /Siguiente/ }))
    await screen.findByRole('heading', { name: 'Paso 2 de 3 — Información de Generación' })

    fireEvent.click(screen.getByRole('combobox', { name: 'Frecuencia de Generación' }))
    fireEvent.click(await screen.findByRole('option', { name: 'Mensual' }))

    const panel = screen.getByText('INFORMACIÓN DEL RESIDUO').closest('div') as HTMLElement
    expect(panel).toHaveTextContent('Categoría')
    expect(panel).toHaveTextContent('Industrial')
    expect(panel).not.toHaveTextContent('Sede')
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
  // Spec 004, US2 (T027, FR-006–FR-010, FR-015, FR-018) y US3 (T037,
  // FR-010b, FR-016c, FR-016d): tarjeta "Residuo Preaprobado".
  describe('Declarar desde un residuo preaprobado (spec 004, US2/US3)', () => {
    const LOCKED_MESSAGE = 'La clasificación viene del residuo preaprobado «Aceite usado» de «EcoGestor SAS» y no se puede modificar.'

    function catalogRow(overrides: Partial<{ id: number; name: string; gestor: string }> = {}) {
      const id = overrides.id ?? 10
      return {
        treatment_approval_id: id,
        preapproved_waste: {
          id: 30 + id,
          name: overrides.name ?? 'Aceite usado',
          description: null,
          waste_streams: [{ id: 1, code: 'Y8', tipo: 'Y' }],
          un_codes: [{ id: 5, code: 'UN3082' }],
          hazard_characteristics: [{ id: 2, code: 'TOXICO', name: 'Tóxico' }],
          has_sds: true,
        },
        organization: { id: 2, legal_name: overrides.gestor ?? 'EcoGestor SAS' },
        branch_treatment: { id: 10, treatment: { id: 4, name: 'Incineración' }, branch: { id: 3, name: 'Planta Norte' } },
      }
    }

    function catalogPage(data: unknown[]) {
      return { data, current_page: 1, last_page: 1, total: data.length, per_page: 10 }
    }

    // Respuesta de POST wastes/{id}/preapproved-source (contracts/api.md).
    function appliedWaste(overrides: Partial<Record<string, unknown>> = {}) {
      return {
        id: 50,
        organization_id: 1,
        branch_id: null,
        code: 'RES-0004',
        name: 'Aceite usado',
        description: 'Aceite de motor usado',
        status: 'BR',
        waste_category_id: 1,
        physical_state_id: 1,
        measurement_unit_id: 1,
        generation_frequency_id: 1,
        waste_danger: 'TOXICO',
        waste_danger_characteristic: { code: 'TOXICO', name: 'Tóxico' },
        preapproved_source_approval_id: 10,
        preapproved_source_mode: 'TEMPLATE',
        waste_stream_assignments: [{ id: 1, waste_stream_id: 1, waste_stream: { id: 1, code: 'Y8', name: 'Aceites minerales', tipo: 'Y' } }],
        waste_un_codes: [{ id: 1, un_code_id: 5, un_code: { id: 5, code: 'UN3082' } }],
        waste_hazard_characteristics: [{ id: 1, hazard_characteristic_id: 2, hazard_characteristic: { id: 2, code: 'TOXICO', name: 'Tóxico' } }],
        preapproved_source: {
          mode: 'TEMPLATE',
          treatment_approval_id: 10,
          preapproved_waste: { id: 40, name: 'Aceite usado' },
          organization: { id: 2, legal_name: 'EcoGestor SAS' },
        },
        sds_file: { id: 900, original_filename: 'sds-aceite.pdf', uploaded_at: '2026-11-04T10:00:00Z' },
        ...overrides,
      }
    }

    // Borrador existente (GET wastes/{id}) para reapertura y ediciones.
    function existingWaste(overrides: Partial<Record<string, unknown>> = {}) {
      return {
        ...appliedWaste(),
        id: 77,
        branch_id: 3,
        quantity: '10',
        internal_reference: null,
        operational_notes: null,
        organization: { id: 1, legal_name: 'Hospital San José' },
        branch: { id: 3, name: 'Sede Principal' },
        ...overrides,
      }
    }

    beforeEach(() => {
      createWasteMock.mockResolvedValue({ waste: { id: 50, code: 'RES-0004', name: 'Residuo desde preaprobado' } })
      fetchWastePreapprovedCatalogMock.mockResolvedValue(catalogPage([catalogRow(), catalogRow({ id: 11, name: 'Lodos', gestor: 'Otro Gestor SAS' })]))
      applyPreapprovedSourceMock.mockResolvedValue({ waste: appliedWaste() })
      clearPreapprovedSourceMock.mockResolvedValue({
        waste: appliedWaste({ preapproved_source_approval_id: null, preapproved_source_mode: null, preapproved_source: null }),
      })
      updateWasteMock.mockResolvedValue({ waste: { id: 50 } })
    })

    async function chooseCardAndApply() {
      render(<WasteWizard />)
      await screen.findByRole('heading', { name: 'Paso 1 de 3 — Identificación y Caracterización' })
      fireEvent.click(screen.getByRole('radio', { name: /Residuo Preaprobado/ }))
      fireEvent.click(await screen.findByRole('button', { name: 'Usar Aceite usado' }))
      await screen.findByText(LOCKED_MESSAGE)
    }

    async function goToStep3() {
      fireEvent.click(screen.getByRole('button', { name: /Siguiente/ }))
      await screen.findByRole('heading', { name: 'Paso 2 de 3 — Información de Generación' })
      fireEvent.click(screen.getByRole('button', { name: /Siguiente/ }))
      await screen.findByRole('heading', { name: 'Paso 3 de 3 — Evidencias y Documentos' })
    }

    test('al elegir la tarjeta guarda primero el Borrador (con nombre provisional) y abre el catálogo de ese residuo', async () => {
      render(<WasteWizard />)
      await screen.findByRole('heading', { name: 'Paso 1 de 3 — Identificación y Caracterización' })

      fireEvent.click(screen.getByRole('radio', { name: /Residuo Preaprobado/ }))

      await vi.waitFor(() => {
        expect(createWasteMock).toHaveBeenCalledWith(expect.objectContaining({ name: 'Residuo desde preaprobado' }))
      })
      await vi.waitFor(() => {
        expect(fetchWastePreapprovedCatalogMock).toHaveBeenCalledWith(50, expect.objectContaining({ page: 1 }))
      })
      expect(await screen.findByText('Aceite usado')).toBeInTheDocument()
      expect(screen.getByRole('radio', { name: /Residuo Preaprobado/ })).toBeChecked()
      // El campo refleja el nombre provisional que quedó guardado en el
      // servidor (y que ya muestra el listado); el usuario puede cambiarlo.
      expect(screen.getByLabelText('Nombre del Residuo')).toHaveValue('Residuo desde preaprobado')
    })

    test('si cancela el catálogo sin aplicar, el siguiente guardado conserva el nombre provisional y no envía un nombre vacío', async () => {
      render(<WasteWizard />)
      await screen.findByRole('heading', { name: 'Paso 1 de 3 — Identificación y Caracterización' })
      fireEvent.click(screen.getByRole('radio', { name: /Residuo Preaprobado/ }))
      await screen.findByText('Aceite usado')

      fireEvent.click(screen.getByRole('button', { name: 'Cancelar' }))
      expect(screen.getByRole('radio', { name: /Residuo Nuevo/ })).toBeChecked()
      fireEvent.click(screen.getByRole('button', { name: /Siguiente/ }))

      await screen.findByRole('heading', { name: 'Paso 2 de 3 — Información de Generación' })
      expect(updateWasteMock).toHaveBeenCalledWith(50, expect.objectContaining({ name: 'Residuo desde preaprobado' }))
      expect(updateWasteMock).not.toHaveBeenCalledWith(50, expect.objectContaining({ name: '' }))
    })

    test('si el residuo ya tiene nombre, lo guarda con su nombre', async () => {
      render(<WasteWizard />)
      await screen.findByRole('heading', { name: 'Paso 1 de 3 — Identificación y Caracterización' })
      fireEvent.change(screen.getByLabelText('Nombre del Residuo'), { target: { value: 'Mi aceite' } })

      fireEvent.click(screen.getByRole('radio', { name: /Residuo Preaprobado/ }))

      await vi.waitFor(() => {
        expect(createWasteMock).toHaveBeenCalledWith(expect.objectContaining({ name: 'Mi aceite' }))
      })
    })

    test('al aplicar llena el asistente desde la respuesta y bloquea la clasificación con la explicación y el origen', async () => {
      await chooseCardAndApply()

      expect(applyPreapprovedSourceMock).toHaveBeenCalledWith(50, 10)
      expect(screen.getByLabelText('Nombre del Residuo')).toHaveValue('Aceite usado')
      expect(screen.getByLabelText('Nombre del Residuo')).toBeEnabled()
      expect(screen.getByLabelText('Descripción Técnica')).toHaveValue('Aceite de motor usado')
      // Origen visible.
      expect(screen.getByText(/Origen: residuo preaprobado/)).toHaveTextContent('Origen: residuo preaprobado «Aceite usado» de EcoGestor SAS')
      // Clasificación fija: sin agregar ni quitar.
      expect(screen.queryByRole('combobox', { name: '+ Agregar Y' })).not.toBeInTheDocument()
      expect(screen.queryByRole('combobox', { name: '+ Agregar UN' })).not.toBeInTheDocument()
      expect(screen.queryByRole('button', { name: /Quitar Y8/ })).not.toBeInTheDocument()
      expect(screen.getByText('Y8')).toBeInTheDocument()
      expect(screen.getByText('UN3082')).toBeInTheDocument()
      expect(screen.getByRole('checkbox', { name: /Tóxico/ })).toBeChecked()
      expect(screen.getByRole('checkbox', { name: /Tóxico/ })).toHaveAttribute('data-disabled')
      // El catálogo se cierra tras aplicar.
      expect(screen.queryByLabelText('Buscar residuos preaprobados por nombre')).not.toBeInTheDocument()
    })

    test('en modo preaprobado "Siguiente" guarda los datos editables sin intentar sincronizar la clasificación', async () => {
      await chooseCardAndApply()
      fireEvent.change(screen.getByLabelText('Nombre del Residuo'), { target: { value: 'Aceite de la planta 2' } })

      fireEvent.click(screen.getByRole('button', { name: /Siguiente/ }))
      await screen.findByRole('heading', { name: 'Paso 2 de 3 — Información de Generación' })

      expect(updateWasteMock).toHaveBeenCalledWith(50, expect.objectContaining({ name: 'Aceite de la planta 2', description: 'Aceite de motor usado' }))
      expect(syncWasteWasteStreamsMock).not.toHaveBeenCalled()
      expect(syncWasteUnCodesMock).not.toHaveBeenCalled()
      expect(syncWasteHazardCharacteristicsMock).not.toHaveBeenCalled()
    })

    test('la sugerencia pasiva queda oculta con un preaprobado de origen (FR-018)', async () => {
      fetchWastePreapprovedMatchesMock.mockResolvedValue({ matches: [preapprovedMatch()] })
      await chooseCardAndApply()

      expect(fetchWastePreapprovedMatchesMock).not.toHaveBeenCalled()
      expect(screen.queryByText('Tratamiento Preaprobado Detectado')).not.toBeInTheDocument()
    })

    test('volver a "Residuo Nuevo" quita el origen y la clasificación vuelve a ser editable (FR-015)', async () => {
      await chooseCardAndApply()

      fireEvent.click(screen.getByRole('radio', { name: /Residuo Nuevo/ }))

      await vi.waitFor(() => {
        expect(clearPreapprovedSourceMock).toHaveBeenCalledWith(50)
      })
      expect(await screen.findByRole('combobox', { name: '+ Agregar Y' })).toBeInTheDocument()
      expect(screen.queryByText(LOCKED_MESSAGE)).not.toBeInTheDocument()
      expect(screen.getByRole('radio', { name: /Residuo Nuevo/ })).toBeChecked()
      // Los datos copiados se conservan, ahora editables.
      expect(screen.getByLabelText('Nombre del Residuo')).toHaveValue('Aceite usado')
    })

    test('si quitar el origen falla, muestra el error y sigue en modo preaprobado', async () => {
      clearPreapprovedSourceMock.mockRejectedValue(new Error('Solo se puede quitar el origen de un residuo en Borrador.'))
      await chooseCardAndApply()

      fireEvent.click(screen.getByRole('radio', { name: /Residuo Nuevo/ }))

      expect(await screen.findByText('Solo se puede quitar el origen de un residuo en Borrador.')).toBeInTheDocument()
      expect(screen.getByRole('radio', { name: /Residuo Preaprobado/ })).toBeChecked()
      expect(screen.getByText(LOCKED_MESSAGE)).toBeInTheDocument()
    })

    test('elegir otro preaprobado reemplaza los datos y el origen', async () => {
      await chooseCardAndApply()
      applyPreapprovedSourceMock.mockResolvedValue({
        waste: appliedWaste({
          name: 'Lodos',
          preapproved_source_approval_id: 11,
          preapproved_source: {
            mode: 'TEMPLATE',
            treatment_approval_id: 11,
            preapproved_waste: { id: 41, name: 'Lodos' },
            organization: { id: 3, legal_name: 'Otro Gestor SAS' },
          },
        }),
      })

      fireEvent.click(screen.getByRole('button', { name: 'Cambiar preaprobado' }))
      fireEvent.click(await screen.findByRole('button', { name: 'Usar Lodos' }))

      expect(
        await screen.findByText('La clasificación viene del residuo preaprobado «Lodos» de «Otro Gestor SAS» y no se puede modificar.')
      ).toBeInTheDocument()
      expect(applyPreapprovedSourceMock).toHaveBeenLastCalledWith(50, 11)
      expect(screen.getByLabelText('Nombre del Residuo')).toHaveValue('Lodos')
    })

    test('si el servidor rechaza el preaprobado, muestra su mensaje y no bloquea la clasificación', async () => {
      applyPreapprovedSourceMock.mockRejectedValue(new Error('No encontrado.'))
      render(<WasteWizard />)
      await screen.findByRole('heading', { name: 'Paso 1 de 3 — Identificación y Caracterización' })
      fireEvent.click(screen.getByRole('radio', { name: /Residuo Preaprobado/ }))
      fireEvent.click(await screen.findByRole('button', { name: 'Usar Aceite usado' }))

      expect(await screen.findByText('No encontrado.')).toBeInTheDocument()
      expect(screen.getByRole('combobox', { name: '+ Agregar Y' })).toBeInTheDocument()
    })

    test('sin preaprobados visibles muestra el estado vacío y se puede volver a "Residuo Nuevo" sin llamar al servidor', async () => {
      fetchWastePreapprovedCatalogMock.mockResolvedValue(catalogPage([]))
      render(<WasteWizard />)
      await screen.findByRole('heading', { name: 'Paso 1 de 3 — Identificación y Caracterización' })
      fireEvent.click(screen.getByRole('radio', { name: /Residuo Preaprobado/ }))

      expect(await screen.findByText('No hay residuos preaprobados de tus Gestores.')).toBeInTheDocument()
      fireEvent.click(screen.getByRole('radio', { name: /Residuo Nuevo/ }))

      expect(screen.queryByText('No hay residuos preaprobados de tus Gestores.')).not.toBeInTheDocument()
      expect(clearPreapprovedSourceMock).not.toHaveBeenCalled()
      expect(screen.getByRole('radio', { name: /Residuo Nuevo/ })).toBeChecked()
    })

    test('reabrir un Borrador con origen preaprobado restaura el modo de la tarjeta y la clasificación fija', async () => {
      fetchWasteMock.mockResolvedValue({ waste: existingWaste() })
      fetchWasteFilesMock.mockResolvedValue({ files: {} })
      render(<WasteWizard wasteId={77} />)

      expect(await screen.findByText(LOCKED_MESSAGE)).toBeInTheDocument()
      expect(screen.getByRole('radio', { name: /Residuo Preaprobado/ })).toBeChecked()
      expect(screen.queryByRole('combobox', { name: '+ Agregar Y' })).not.toBeInTheDocument()
      expect(fetchWastePreapprovedMatchesMock).not.toHaveBeenCalled()
    })

    test('la SDS heredada del preaprobado aparece adjunta y se puede reemplazar (FR-010b)', async () => {
      uploadFileMock.mockResolvedValue({ file: { id: 901, original_filename: 'mi-sds.pdf' } })
      await chooseCardAndApply()
      await goToStep3()

      expect(screen.getByText('sds-aceite.pdf')).toBeInTheDocument()
      expect(screen.getByText('Heredada del residuo preaprobado; puede reemplazarla por la suya.')).toBeInTheDocument()
      expect(screen.getByText('Ficha de seguridad SDS (residuo peligroso)').previousSibling).toHaveTextContent('✓')

      const file = new File(['sds'], 'mi-sds.pdf', { type: 'application/pdf' })
      fireEvent.change(screen.getByLabelText('Reemplazar Ficha de Seguridad'), { target: { files: [file] } })

      expect(await screen.findByText('mi-sds.pdf')).toBeInTheDocument()
      expect(uploadFileMock).toHaveBeenCalledWith(expect.objectContaining({ file, entityType: 'WASTE', entityId: 50, fileCategory: 'SDS' }))
      expect(screen.queryByText('Heredada del residuo preaprobado; puede reemplazarla por la suya.')).not.toBeInTheDocument()
    })

    test('si el servidor rechaza el reemplazo de la SDS (Aprobado/Suspendido) muestra su mensaje (FR-016c)', async () => {
      fetchWasteMock.mockResolvedValue({
        waste: existingWaste({ status: 'APR', preapproved_source: null, preapproved_source_mode: null, preapproved_source_approval_id: null }),
      })
      fetchWasteFilesMock.mockResolvedValue({
        files: { WASTE_PHOTO: [{ id: 1, original_filename: 'foto.jpg' }], SDS: [{ id: 900, original_filename: 'sds-aceite.pdf' }] },
      })
      uploadFileMock.mockRejectedValue(new Error('Este residuo ya no se puede editar.'))
      render(<WasteWizard wasteId={77} />)
      await screen.findByDisplayValue('Aceite usado')
      await goToStep3()

      fireEvent.change(screen.getByLabelText('Reemplazar Ficha de Seguridad'), {
        target: { files: [new File(['sds'], 'otra.pdf', { type: 'application/pdf' })] },
      })

      expect(await screen.findByRole('alert')).toHaveTextContent('Este residuo ya no se puede editar.')
      expect(screen.getByText('sds-aceite.pdf')).toBeInTheDocument()
    })

    test('en un residuo peligroso fuera de Borrador no ofrece quitar la SDS, solo reemplazarla (FR-016d)', async () => {
      fetchWasteMock.mockResolvedValue({ waste: existingWaste({ status: 'CLS' }) })
      fetchWasteFilesMock.mockResolvedValue({ files: { SDS: [{ id: 900, original_filename: 'sds-aceite.pdf' }] } })
      render(<WasteWizard wasteId={77} />)
      await screen.findByDisplayValue('Aceite usado')
      await goToStep3()

      expect(screen.queryByRole('button', { name: 'Quitar Ficha de Seguridad' })).not.toBeInTheDocument()
      expect(screen.getByLabelText('Reemplazar Ficha de Seguridad')).toBeInTheDocument()
      expect(screen.getByText('En un residuo peligroso ya declarado la ficha no se puede quitar, solo reemplazar.')).toBeInTheDocument()
    })

    test('en Borrador se puede quitar la SDS; si el servidor lo rechaza muestra su mensaje', async () => {
      fetchWasteMock.mockResolvedValue({ waste: existingWaste() })
      fetchWasteFilesMock.mockResolvedValue({ files: { SDS: [{ id: 900, original_filename: 'sds-aceite.pdf' }] } })
      deleteFileMock.mockRejectedValueOnce(
        new ApiValidationError('Error de validación.', {
          file: ['La ficha de seguridad (SDS) es obligatoria en un residuo peligroso: reemplácela por otra en lugar de quitarla.'],
        })
      )
      render(<WasteWizard wasteId={77} />)
      await screen.findByDisplayValue('Aceite usado')
      await goToStep3()

      fireEvent.click(screen.getByRole('button', { name: 'Quitar Ficha de Seguridad' }))
      expect(await screen.findByRole('alert')).toHaveTextContent(
        'La ficha de seguridad (SDS) es obligatoria en un residuo peligroso: reemplácela por otra en lugar de quitarla.'
      )
      expect(deleteFileMock).toHaveBeenCalledWith(900)
      expect(screen.getByText('sds-aceite.pdf')).toBeInTheDocument()

      deleteFileMock.mockResolvedValueOnce({ message: 'Archivo eliminado.' })
      fireEvent.click(screen.getByRole('button', { name: 'Quitar Ficha de Seguridad' }))
      expect(await screen.findByLabelText('Adjuntar Ficha de Seguridad')).toBeInTheDocument()
      expect(screen.queryByText('sds-aceite.pdf')).not.toBeInTheDocument()
    })
  })
  // Regla de clasificación decidida por el usuario el 2026-11-05: corrige
  // RN-041/D-R01 para residuos NO peligrosos y aplica RN-044.
  //   R1: con característica de peligrosidad => al menos una corriente Y/A o un UN.
  //   R2 (RN-044): con corriente Y/A => al menos una característica de peligrosidad.
  //   Sin ninguna de las dos, todo opcional (un UN solo se permite).
  describe('clasificación condicional (RN-041 corregida, RN-044)', () => {
    const R1_LABEL = 'Corrientes Y/A o UN (residuo con peligrosidad)'
    const R2_LABEL = 'Características de peligrosidad (residuo con corriente Y/A)'

    function stepPanel() {
      return screen.getByText('VALIDACIÓN DEL PASO ACTUAL').parentElement as HTMLElement
    }

    test('sin peligrosidad ni corriente Y/A no exige clasificación', async () => {
      render(<WasteWizard />)
      await screen.findByRole('heading', { name: 'Paso 1 de 3 — Identificación y Caracterización' })

      expect(screen.getByText(/Obligatorias solo si marca una característica de peligrosidad/)).toBeInTheDocument()
      expect(within(stepPanel()).queryByText(R1_LABEL)).not.toBeInTheDocument()
      expect(within(stepPanel()).queryByText(R2_LABEL)).not.toBeInTheDocument()
      expect(screen.queryByText('Corrientes/UN asignados')).not.toBeInTheDocument()
    })

    test('R1: al marcar una característica de peligrosidad, las corrientes pasan a ser obligatorias', async () => {
      render(<WasteWizard />)
      await screen.findByRole('heading', { name: 'Paso 1 de 3 — Identificación y Caracterización' })

      fireEvent.click(await screen.findByRole('checkbox', { name: /Tóxico/ }))

      expect(screen.getByText('CORRIENTES REGULATORIAS')).toHaveAttribute('data-required')
      expect(screen.getByText('CARACTERÍSTICAS DE PELIGROSIDAD')).not.toHaveAttribute('data-required')
      expect(within(stepPanel()).getByText(R1_LABEL).closest('li')).toHaveTextContent('○')

      fireEvent.click(screen.getByRole('combobox', { name: '+ Agregar UN' }))
      fireEvent.click(await screen.findByRole('option', { name: /UN3082/ }))

      expect(within(stepPanel()).getByText(R1_LABEL).closest('li')).toHaveTextContent('✓')
    })

    test('R2 (RN-044): al agregar una corriente Y, la característica de peligrosidad pasa a ser obligatoria', async () => {
      render(<WasteWizard />)
      await screen.findByRole('heading', { name: 'Paso 1 de 3 — Identificación y Caracterización' })

      fireEvent.click(screen.getByRole('combobox', { name: '+ Agregar Y' }))
      fireEvent.click(await screen.findByRole('option', { name: /Y8/ }))

      expect(screen.getByText('CARACTERÍSTICAS DE PELIGROSIDAD')).toHaveAttribute('data-required')
      expect(within(stepPanel()).getByText(R2_LABEL).closest('li')).toHaveTextContent('○')

      fireEvent.click(await screen.findByRole('checkbox', { name: /Tóxico/ }))

      expect(within(stepPanel()).getByText(R2_LABEL).closest('li')).toHaveTextContent('✓')
      // Con característica, R1 también aplica y ya la cumple la corriente Y.
      expect(within(stepPanel()).getByText(R1_LABEL).closest('li')).toHaveTextContent('✓')
    })

    test('un código UN solo, sin características, no exige nada más ni marca el residuo como RESPEL', async () => {
      render(<WasteWizard />)
      await screen.findByRole('heading', { name: 'Paso 1 de 3 — Identificación y Caracterización' })

      fireEvent.click(screen.getByRole('combobox', { name: '+ Agregar UN' }))
      fireEvent.click(await screen.findByRole('option', { name: /UN3082/ }))

      expect(screen.getByText('CARACTERÍSTICAS DE PELIGROSIDAD')).not.toHaveAttribute('data-required')
      expect(within(stepPanel()).queryByText(R2_LABEL)).not.toBeInTheDocument()
      expect(screen.queryByText(/Residuo RESPEL detectado/)).not.toBeInTheDocument()
    })

    test('un residuo no peligroso (sin corrientes ni características) se puede declarar', async () => {
      fetchWasteMock.mockResolvedValue({
        waste: {
          id: 78,
          organization_id: 1,
          branch_id: null,
          waste_category_id: 1,
          code: 'RES-0078',
          name: 'Cartón limpio',
          description: 'Cajas de embalaje',
          status: 'BR',
          waste_danger: null,
          waste_type_id: 1,
          physical_state_id: 1,
          measurement_unit_id: 1,
          generation_frequency_id: 1,
          quantity: '10',
          internal_reference: null,
          operational_notes: null,
          is_active: true,
          organization: { id: 1, legal_name: 'Hospital San José' },
          waste_stream_assignments: [],
          waste_un_codes: [],
          waste_hazard_characteristics: [],
        },
      })
      fetchWasteFilesMock.mockResolvedValue({ files: {} })
      updateWasteMock.mockResolvedValue({ waste: { id: 78 } })
      syncWasteWasteStreamsMock.mockResolvedValue({ waste: { id: 78, waste_hazard_characteristics: [], waste_danger: null } })
      render(<WasteWizard wasteId={78} />)
      await screen.findByDisplayValue('Cartón limpio')

      fireEvent.click(screen.getByRole('button', { name: /Siguiente/ }))
      await screen.findByRole('heading', { name: 'Paso 2 de 3 — Información de Generación' })
      fireEvent.click(screen.getByRole('button', { name: /Siguiente/ }))
      await screen.findByRole('heading', { name: 'Paso 3 de 3 — Evidencias y Documentos' })

      expect(screen.queryByText(/Corrientes regulatorias asignadas/)).not.toBeInTheDocument()
      expect(screen.getByRole('button', { name: /Enviar Declaración/ })).toBeEnabled()
    })
  })
})
