import { fireEvent, render, screen } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { CreatePreapprovedWasteForm } from './CreatePreapprovedWasteForm'

const createPreapprovedWasteMock = vi.fn()
const fetchWasteCategoriesMock = vi.fn()
const fetchPhysicalStatesMock = vi.fn()
const fetchMeasurementUnitsMock = vi.fn()
const fetchGenerationFrequenciesMock = vi.fn()
const fetchWasteStreamsMock = vi.fn()
const fetchUnCodesMock = vi.fn()
const fetchBranchTreatmentsMock = vi.fn()
const fetchHazardCharacteristicsMock = vi.fn()
const uploadFileMock = vi.fn()
const pushMock = vi.fn()

vi.mock('app/features/admin/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/api')>()
  return {
    ...actual,
    createPreapprovedWaste: (...args: unknown[]) => createPreapprovedWasteMock(...args),
    fetchWasteCategories: (...args: unknown[]) => fetchWasteCategoriesMock(...args),
    fetchPhysicalStates: (...args: unknown[]) => fetchPhysicalStatesMock(...args),
    fetchMeasurementUnits: (...args: unknown[]) => fetchMeasurementUnitsMock(...args),
    fetchGenerationFrequencies: (...args: unknown[]) => fetchGenerationFrequenciesMock(...args),
    fetchWasteStreams: (...args: unknown[]) => fetchWasteStreamsMock(...args),
    fetchUnCodes: (...args: unknown[]) => fetchUnCodesMock(...args),
    fetchBranchTreatments: (...args: unknown[]) => fetchBranchTreatmentsMock(...args),
    fetchHazardCharacteristics: (...args: unknown[]) => fetchHazardCharacteristicsMock(...args),
    uploadFile: (...args: unknown[]) => uploadFileMock(...args),
  }
})

vi.mock('next/navigation', () => ({
  useRouter: () => ({ push: pushMock }),
}))

type MockUser = { id: number; is_platform_staff: boolean; permissions: string[] } | null
let currentUser: MockUser = { id: 1, is_platform_staff: false, permissions: ['preapproved_wastes.manage'] }

vi.mock('app/provider/auth', () => ({
  useAuth: () => ({ user: currentUser, isLoading: false, refresh: vi.fn(), logout: vi.fn() }),
  useRequireAuth: (permission?: string) => {
    useRequireAuthCalls.push(permission)
    return { isAuthorized: true, user: currentUser, isLoading: false }
  },
}))

let useRequireAuthCalls: (string | undefined)[] = []

const emptyPage = { data: [], current_page: 1, last_page: 1, total: 0, per_page: 100 }

describe('CreatePreapprovedWasteForm', () => {
  beforeEach(() => {
    useRequireAuthCalls = []
    currentUser = { id: 1, is_platform_staff: false, permissions: ['preapproved_wastes.manage'] }
    fetchWasteCategoriesMock.mockResolvedValue(emptyPage)
    fetchPhysicalStatesMock.mockResolvedValue(emptyPage)
    fetchMeasurementUnitsMock.mockResolvedValue(emptyPage)
    fetchGenerationFrequenciesMock.mockResolvedValue(emptyPage)
    fetchWasteStreamsMock.mockResolvedValue(emptyPage)
    fetchHazardCharacteristicsMock.mockResolvedValue({
      ...emptyPage,
      data: [
        { id: 21, uuid: 'hc-21', code: 'INF', name: 'Inflamable', risk_level: 3, is_system: true, is_active: true, created_at: '', updated_at: '' },
        { id: 22, uuid: 'hc-22', code: 'COR', name: 'Corrosivo', risk_level: 2, is_system: true, is_active: true, created_at: '', updated_at: '' },
      ],
    })
    fetchUnCodesMock.mockResolvedValue({
      ...emptyPage,
      data: [{ id: 7, uuid: 'un-7', code: 'UN1993', name: 'Líquido inflamable', is_system: true, is_active: true, created_at: '', updated_at: '' }],
    })
    fetchBranchTreatmentsMock.mockResolvedValue({
      ...emptyPage,
      data: [
        {
          id: 10,
          uuid: 'bt-10',
          tenant_organization_id: 2,
          organization_id: 2,
          branch_id: 3,
          treatment_id: 4,
          internal_code: 'BT-10',
          operational_name: 'Incineración Planta 1',
          max_capacity: null,
          capacity_unit: 'KG',
          daily_capacity: null,
          monthly_capacity: null,
          environmental_license_number: null,
          valid_from: null,
          valid_until: null,
          requires_manual_approval: false,
          allows_mixed_waste: false,
          requires_weight_validation: true,
          operational_status: 'ACTIVE',
          observations: null,
          is_active: true,
          metadata: null,
          created_at: '',
          updated_at: '',
          created_by: null,
          updated_by: null,
        },
      ],
      kpis: { total: 1, active: 1, inactive: 0 },
    })
  })

  afterEach(() => {
    createPreapprovedWasteMock.mockReset()
    fetchWasteCategoriesMock.mockReset()
    fetchPhysicalStatesMock.mockReset()
    fetchMeasurementUnitsMock.mockReset()
    fetchGenerationFrequenciesMock.mockReset()
    fetchWasteStreamsMock.mockReset()
    fetchUnCodesMock.mockReset()
    fetchBranchTreatmentsMock.mockReset()
    fetchHazardCharacteristicsMock.mockReset()
    uploadFileMock.mockReset()
    pushMock.mockReset()
  })

  test('requires the preapproved_wastes.manage permission via useRequireAuth', async () => {
    render(<CreatePreapprovedWasteForm />)
    await screen.findByLabelText('Nombre')

    expect(useRequireAuthCalls).toContain('preapproved_wastes.manage')
  })

  test('marks the fields the form actually requires with `*` and leaves the optional ones unmarked', async () => {
    render(<CreatePreapprovedWasteForm />)
    await screen.findByLabelText('Nombre')

    expect(screen.getByText('Nombre', { selector: 'label' })).toHaveAttribute('data-required')
    expect(screen.getByLabelText('Nombre')).toHaveAttribute('aria-required', 'true')
    expect(screen.getByText('Tratamiento de Sede', { selector: 'label' })).toHaveAttribute('data-required')
    // Regla del 2026-11-05 (RN-041/D-R01 corregida, RN-044): sin peligrosidad
    // ni corriente Y/A, la clasificación es opcional -- sin `*` fijo.
    expect(screen.getByRole('heading', { name: 'Clasificación' })).not.toHaveAttribute('data-required')
    expect(screen.getByText('Código', { selector: 'label' })).not.toHaveAttribute('data-required')
    expect(screen.getByText('Descripción', { selector: 'label' })).not.toHaveAttribute('data-required')
    expect(screen.getByText(/Unidad de Medida/, { selector: 'label' })).toHaveTextContent('Unidad de Medida (por defecto KG)')
    expect(screen.queryByText(/opcional/)).not.toBeInTheDocument()
  })

  test('shows a validation error when submitting without a name', async () => {
    render(<CreatePreapprovedWasteForm />)
    await screen.findByLabelText('Nombre')

    fireEvent.click(screen.getByRole('button', { name: 'Crear Residuo Preaprobado' }))

    expect(await screen.findByText('El nombre es obligatorio.')).toBeInTheDocument()
    expect(createPreapprovedWasteMock).not.toHaveBeenCalled()
  })

  // Regla de clasificación del 2026-11-05, alineada con la declaración:
  //   R1: con característica de peligrosidad => al menos una corriente Y/A o UN.
  //   R2 (RN-044): con corriente Y/A => al menos una característica.
  //   Sin ninguna de las dos, la clasificación es opcional.
  describe('clasificación condicional (RN-041 corregida, RN-044)', () => {
    const R1_MESSAGE = 'Un residuo con características de peligrosidad debe tener al menos una corriente Y/A o un código UN.'
    const R2_MESSAGE =
      'Un residuo con corriente Y/A es peligroso: debe registrar al menos una característica de peligrosidad (RN-044).'

    beforeEach(() => {
      fetchWasteStreamsMock.mockImplementation((params: { tipo?: 'Y' | 'A' } = {}) =>
        Promise.resolve(
          params.tipo === 'Y'
            ? { ...emptyPage, data: [{ id: 1, uuid: 'ws-1', code: 'Y8', name: 'Aceites minerales', tipo: 'Y', is_active: true }] }
            : emptyPage
        )
      )
    })

    async function fillNameAndTreatment() {
      render(<CreatePreapprovedWasteForm />)
      await screen.findByLabelText('Nombre')
      fireEvent.change(screen.getByLabelText('Nombre'), { target: { value: 'Cartón Preaprobado' } })
      fireEvent.click(screen.getByRole('combobox', { name: /tratamiento de sede/i }))
      fireEvent.click(await screen.findByRole('option', { name: 'Incineración Planta 1' }))
    }

    test('un residuo no peligroso se crea sin corrientes ni códigos UN', async () => {
      createPreapprovedWasteMock.mockResolvedValueOnce({ waste: { id: 56 } })
      await fillNameAndTreatment()

      fireEvent.click(screen.getByRole('button', { name: 'Crear Residuo Preaprobado' }))

      await vi.waitFor(() => expect(createPreapprovedWasteMock).toHaveBeenCalled())
      const payload = createPreapprovedWasteMock.mock.calls[0]![0]
      expect(payload.waste_stream_ids).toEqual([])
      expect(payload.un_code_ids).toEqual([])
    })

    test('R1: con característica de peligrosidad exige corriente Y/A o UN', async () => {
      await fillNameAndTreatment()
      fireEvent.click(await screen.findByRole('checkbox', { name: /Inflamable/ }))

      expect(screen.getByRole('heading', { name: 'Clasificación' })).toHaveAttribute('data-required')
      fireEvent.click(screen.getByRole('button', { name: 'Crear Residuo Preaprobado' }))

      expect(await screen.findByText(R1_MESSAGE)).toBeInTheDocument()
      expect(createPreapprovedWasteMock).not.toHaveBeenCalled()
    })

    test('R2 (RN-044): con corriente Y exige una característica de peligrosidad', async () => {
      await fillNameAndTreatment()
      fireEvent.click(screen.getByRole('combobox', { name: '+ Agregar Y' }))
      fireEvent.click(await screen.findByRole('option', { name: /Y8/ }))

      expect(screen.getByText(/Características de Peligrosidad/i)).toHaveAttribute('data-required')
      fireEvent.click(screen.getByRole('button', { name: 'Crear Residuo Preaprobado' }))

      expect(await screen.findByText(R2_MESSAGE)).toBeInTheDocument()
      expect(createPreapprovedWasteMock).not.toHaveBeenCalled()
    })
  })

  test('for a platform-staff actor, shows the organization selector and requires it', async () => {
    currentUser = { id: 1, is_platform_staff: true, permissions: ['preapproved_wastes.manage'] }
    render(<CreatePreapprovedWasteForm />)

    expect(await screen.findByLabelText('Organización')).toBeInTheDocument()
    // Sin organización elegida, no se cargan tratamientos de sede.
    expect(fetchBranchTreatmentsMock).not.toHaveBeenCalled()
  })

  // Decisión del usuario 2026-11-03: el formulario de creación se alinea con
  // el asistente de declaración (WasteWizard.tsx) -- los preaprobados son la
  // base sobre la que el Generador declara sus residuos.
  test('no longer shows average weight, the 4 waste checkboxes nor the commercial terms section', async () => {
    render(<CreatePreapprovedWasteForm />)
    await screen.findByLabelText('Nombre')

    for (const text of [
      /Peso Promedio/i,
      /Requiere transporte especial/i,
      /Requiere EPP especial/i,
      /Requiere caracterización química/i,
      /Requiere ficha de seguridad/i,
      /Términos Comerciales/i,
      /Precio Unitario/i,
      /Moneda/i,
      /Unidad de Facturación/i,
      /Cantidad Mínima/i,
      /Cantidad Máxima/i,
      /Requiere análisis de laboratorio/i,
      /Esta evaluación requiere ficha de seguridad/i,
      /Vigente Desde/i,
      /Vigente Hasta/i,
      /Restricciones/i,
    ]) {
      expect(screen.queryByText(text)).not.toBeInTheDocument()
    }
  })

  test('shows the hazard characteristics as optional checkboxes with their risk level, like the declaration wizard', async () => {
    render(<CreatePreapprovedWasteForm />)

    expect(await screen.findByRole('checkbox', { name: /Inflamable/ })).toBeInTheDocument()
    expect(screen.getByRole('checkbox', { name: /Corrosivo/ })).toBeInTheDocument()
    expect(screen.getByText(/Características de Peligrosidad/i)).not.toHaveAttribute('data-required')
    expect(fetchHazardCharacteristicsMock).toHaveBeenCalledWith(expect.objectContaining({ status: 'active' }))
  })

  test('submits with the nested approval payload and navigates to the detail page', async () => {
    createPreapprovedWasteMock.mockResolvedValueOnce({ waste: { id: 55 } })
    render(<CreatePreapprovedWasteForm />)
    await screen.findByLabelText('Nombre')

    fireEvent.change(screen.getByLabelText('Nombre'), { target: { value: 'Aceite Preaprobado' } })

    // Selección del código UN vía MultiChipPicker.
    fireEvent.click(screen.getByRole('combobox', { name: '+ Agregar UN' }))
    const unOption = await screen.findByRole('option', { name: /UN1993/ })
    fireEvent.click(unOption)

    // Característica de peligrosidad (opcional).
    fireEvent.click(await screen.findByRole('checkbox', { name: /Inflamable/ }))

    // Selección del tratamiento de sede.
    fireEvent.click(screen.getByRole('combobox', { name: /tratamiento de sede/i }))
    fireEvent.click(await screen.findByRole('option', { name: 'Incineración Planta 1' }))

    fireEvent.click(screen.getByRole('button', { name: 'Crear Residuo Preaprobado' }))

    await vi.waitFor(() => {
      expect(createPreapprovedWasteMock).toHaveBeenCalled()
    })
    const payload = createPreapprovedWasteMock.mock.calls[0]![0]
    expect(payload.name).toBe('Aceite Preaprobado')
    expect(payload.un_code_ids).toEqual([7])
    expect(payload.hazard_characteristic_ids).toEqual([21])
    // De `approval` solo queda el tratamiento de sede.
    expect(payload.approval).toEqual({ branch_treatment_id: 10 })
    for (const removed of [
      'average_weight',
      'requires_special_transport',
      'requires_special_ppe',
      'requires_characterization',
      'requires_sds',
    ]) {
      expect(payload).not.toHaveProperty(removed)
    }
    expect(pushMock).toHaveBeenCalledWith('/admin/preapproved-wastes/55')
  })
  // Spec 004, T035 (FR-016b): ficha de seguridad del preaprobado, opcional.
  describe('ficha de seguridad (SDS) del preaprobado (spec 004)', () => {
    async function fillRequiredFields() {
      render(<CreatePreapprovedWasteForm />)
      await screen.findByLabelText('Nombre')
      fireEvent.change(screen.getByLabelText('Nombre'), { target: { value: 'Aceite Preaprobado' } })
      fireEvent.click(screen.getByRole('combobox', { name: '+ Agregar UN' }))
      fireEvent.click(await screen.findByRole('option', { name: /UN1993/ }))
      fireEvent.click(screen.getByRole('combobox', { name: /tratamiento de sede/i }))
      fireEvent.click(await screen.findByRole('option', { name: 'Incineración Planta 1' }))
    }

    const pdf = () => new File(['%PDF'], 'sds-aceite.pdf', { type: 'application/pdf' })

    test('es opcional: sin `*` y sin ficha crea el preaprobado sin subir archivos', async () => {
      createPreapprovedWasteMock.mockResolvedValueOnce({ waste: { id: 55 } })
      await fillRequiredFields()

      expect(screen.getByText('Ficha de Seguridad (SDS)')).not.toHaveAttribute('data-required')
      fireEvent.click(screen.getByRole('button', { name: 'Crear Residuo Preaprobado' }))

      await vi.waitFor(() => {
        expect(pushMock).toHaveBeenCalledWith('/admin/preapproved-wastes/55')
      })
      expect(uploadFileMock).not.toHaveBeenCalled()
    })

    test('adjunta la ficha elegida al preaprobado recién creado y luego navega al detalle', async () => {
      createPreapprovedWasteMock.mockResolvedValueOnce({ waste: { id: 55 } })
      uploadFileMock.mockResolvedValueOnce({ file: { id: 900, original_filename: 'sds-aceite.pdf' } })
      await fillRequiredFields()

      const file = pdf()
      fireEvent.change(screen.getByLabelText('Adjuntar Ficha de Seguridad'), { target: { files: [file] } })
      expect(screen.getByText('sds-aceite.pdf')).toBeInTheDocument()
      fireEvent.click(screen.getByRole('button', { name: 'Crear Residuo Preaprobado' }))

      await vi.waitFor(() => {
        expect(uploadFileMock).toHaveBeenCalledWith({ file, entityType: 'WASTE', entityId: 55, fileCategory: 'SDS' })
      })
      await vi.waitFor(() => {
        expect(pushMock).toHaveBeenCalledWith('/admin/preapproved-wastes/55')
      })
    })

    test('permite reemplazar y quitar la ficha antes de crear', async () => {
      createPreapprovedWasteMock.mockResolvedValueOnce({ waste: { id: 55 } })
      await fillRequiredFields()

      fireEvent.change(screen.getByLabelText('Adjuntar Ficha de Seguridad'), { target: { files: [pdf()] } })
      fireEvent.change(screen.getByLabelText('Reemplazar Ficha de Seguridad'), {
        target: { files: [new File(['%PDF'], 'otra.pdf', { type: 'application/pdf' })] },
      })
      expect(screen.getByText('otra.pdf')).toBeInTheDocument()
      expect(screen.queryByText('sds-aceite.pdf')).not.toBeInTheDocument()

      fireEvent.click(screen.getByRole('button', { name: 'Quitar Ficha de Seguridad' }))
      expect(screen.queryByText('otra.pdf')).not.toBeInTheDocument()
      fireEvent.click(screen.getByRole('button', { name: 'Crear Residuo Preaprobado' }))

      await vi.waitFor(() => {
        expect(pushMock).toHaveBeenCalledWith('/admin/preapproved-wastes/55')
      })
      expect(uploadFileMock).not.toHaveBeenCalled()
    })

    test('rechaza un archivo que no es PDF o pasa de 10 MB, igual que el servidor', async () => {
      await fillRequiredFields()

      fireEvent.change(screen.getByLabelText('Adjuntar Ficha de Seguridad'), {
        target: { files: [new File(['x'], 'foto.jpg', { type: 'image/jpeg' })] },
      })
      expect(screen.getByRole('alert')).toHaveTextContent('La ficha de seguridad debe ser un PDF de máximo 10 MB.')
      expect(screen.queryByText('foto.jpg')).not.toBeInTheDocument()

      const big = new File(['%PDF'], 'grande.pdf', { type: 'application/pdf' })
      Object.defineProperty(big, 'size', { value: 10 * 1024 * 1024 + 1 })
      fireEvent.change(screen.getByLabelText('Adjuntar Ficha de Seguridad'), { target: { files: [big] } })
      expect(screen.queryByText('grande.pdf')).not.toBeInTheDocument()
    })

    test('si la ficha no se puede subir, avisa que el preaprobado sí se creó y no lo vuelve a crear', async () => {
      createPreapprovedWasteMock.mockResolvedValueOnce({ waste: { id: 55 } })
      uploadFileMock.mockRejectedValueOnce(new Error('No se pudo almacenar el archivo.'))
      await fillRequiredFields()

      fireEvent.change(screen.getByLabelText('Adjuntar Ficha de Seguridad'), { target: { files: [pdf()] } })
      fireEvent.click(screen.getByRole('button', { name: 'Crear Residuo Preaprobado' }))

      expect(await screen.findByText(/El residuo preaprobado se creó, pero no se pudo adjuntar la ficha de seguridad/)).toHaveTextContent(
        'No se pudo almacenar el archivo.'
      )
      expect(pushMock).not.toHaveBeenCalled()
      expect(screen.getByRole('button', { name: 'Crear Residuo Preaprobado' })).toBeDisabled()

      fireEvent.click(screen.getByRole('button', { name: 'Ir al residuo preaprobado' }))
      expect(pushMock).toHaveBeenCalledWith('/admin/preapproved-wastes/55')
      expect(createPreapprovedWasteMock).toHaveBeenCalledTimes(1)
    })
  })
})
