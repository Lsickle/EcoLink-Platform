import { fireEvent, render, screen, within } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { ApiValidationError } from 'app/features/admin/api'
import { WasteDetailScreen } from './WasteDetailScreen'

const fetchWasteMock = vi.fn()
const suspendWasteMock = vi.fn()
const reactivateWasteMock = vi.fn()
const fetchWasteFilesMock = vi.fn()
const fetchWasteActivityMock = vi.fn()
const rejectWasteMock = vi.fn()
const fetchWasteTreatmentApprovalsMock = vi.fn()
const fetchWastePreapprovedMatchesMock = vi.fn()
const fetchAvailableBranchTreatmentsMock = vi.fn()
const createDelegatedTreatmentApprovalMock = vi.fn()
const fetchBranchTreatmentsMock = vi.fn()
const createWasteTreatmentApprovalRequestMock = vi.fn()
const usePreapprovedTreatmentMatchMock = vi.fn()
const downloadFileMock = vi.fn()
const fetchFileObjectUrlMock = vi.fn()
const uploadFileMock = vi.fn()
const fetchWasteBranchesMock = vi.fn()
const pushMock = vi.fn()

vi.mock('app/features/admin/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/api')>()
  return {
    ...actual,
    fetchWaste: (...args: unknown[]) => fetchWasteMock(...args),
    suspendWaste: (...args: unknown[]) => suspendWasteMock(...args),
    reactivateWaste: (...args: unknown[]) => reactivateWasteMock(...args),
    fetchWasteFiles: (...args: unknown[]) => fetchWasteFilesMock(...args),
    fetchWasteActivity: (...args: unknown[]) => fetchWasteActivityMock(...args),
    rejectWaste: (...args: unknown[]) => rejectWasteMock(...args),
    fetchWasteTreatmentApprovals: (...args: unknown[]) => fetchWasteTreatmentApprovalsMock(...args),
    fetchWastePreapprovedMatches: (...args: unknown[]) => fetchWastePreapprovedMatchesMock(...args),
    fetchAvailableBranchTreatments: (...args: unknown[]) => fetchAvailableBranchTreatmentsMock(...args),
    createDelegatedTreatmentApproval: (...args: unknown[]) => createDelegatedTreatmentApprovalMock(...args),
    fetchBranchTreatments: (...args: unknown[]) => fetchBranchTreatmentsMock(...args),
    createWasteTreatmentApprovalRequest: (...args: unknown[]) => createWasteTreatmentApprovalRequestMock(...args),
    usePreapprovedTreatmentMatch: (...args: unknown[]) => usePreapprovedTreatmentMatchMock(...args),
    downloadFile: (...args: unknown[]) => downloadFileMock(...args),
    fetchFileObjectUrl: (...args: unknown[]) => fetchFileObjectUrlMock(...args),
    uploadFile: (...args: unknown[]) => uploadFileMock(...args),
    fetchWasteBranches: (...args: unknown[]) => fetchWasteBranchesMock(...args),
  }
})

vi.mock('next/navigation', () => ({
  useRouter: () => ({ push: pushMock }),
}))

let currentUser: {
  id: number
  is_platform_staff: boolean
  permissions: string[]
  tenant_organization_id?: number | null
} | null = {
  id: 1,
  is_platform_staff: false,
  // Cadena Generador -> Subgestor -> Gestor (2026-08-09): coincide con
  // `baseWaste().organization_id` (1) por defecto -- el actor por defecto
  // de esta suite es el DUEÑO del residuo, preservando el comportamiento
  // que todos los tests preexistentes ya asumían (ver `isOwner`/`canEditWaste`
  // en el componente). Los tests de "vista Subgestor" lo pisan explícitamente.
  tenant_organization_id: 1,
  permissions: [
    'wastes.read',
    'wastes.update',
    'wastes.review',
    'wastes.classify',
    'wastes.reject',
    'treatment_approvals.read',
    'treatment_approvals.create',
  ],
}

vi.mock('app/provider/auth', () => ({
  useAuth: () => ({ user: currentUser, isLoading: false, refresh: vi.fn(), logout: vi.fn() }),
  useRequireAuth: () => ({ isAuthorized: true, user: currentUser, isLoading: false }),
}))

// Forma de `GET wastes/{id}/preapproved-matches` desde el ajuste de
// seguridad de spec 004: igual a `PreapprovedCatalogItem`.
function detailMatch(overrides: Partial<Record<string, unknown>> = {}) {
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

function baseWaste(overrides: Partial<Record<string, unknown>> = {}) {
  return {
    id: 20,
    uuid: 'waste-20',
    tenant_organization_id: 1,
    organization_id: 1,
    branch_id: 1,
    waste_category_id: 1,
    code: 'RES-0001',
    name: 'Aceite Lubricante Usado',
    description: null,
    status: 'DEC',
    waste_danger: 'TOX',
    waste_danger_characteristic: { code: 'TOX', name: 'TOXICO' },
    waste_type_id: 1,
    is_template: false,
    is_preapproved: false,
    preapproved_by_organization_id: null,
    requires_characterization: false,
    requires_sds: true,
    physical_state_id: 1,
    measurement_unit_id: 1,
    average_weight: null,
    generation_frequency_id: 1,
    requires_special_transport: false,
    requires_special_ppe: false,
    operational_status_id: 1,
    quantity: '85.00',
    generation_date: '2026-06-12',
    internal_reference: null,
    operational_notes: null,
    is_active: true,
    created_at: '2026-07-01T00:00:00Z',
    updated_at: '2026-07-01T00:00:00Z',
    organization: { id: 1, legal_name: 'Hospital San José' },
    branch: { id: 1, name: 'Sede Principal' },
    waste_category: { id: 1, uuid: 'wc-1', code: 'HOSPITALARIO_Y_SIMILARES', name: 'Hospitalario', description: null, is_system: true, is_active: true, created_at: '', updated_at: '' },
    waste_type: { id: 1, uuid: 'wt-1', code: 'OPERATIONAL', name: 'Operacional', description: null, is_system: true, is_active: true, created_at: '', updated_at: '' },
    physical_state: { id: 1, uuid: 'ps-1', code: 'LIQUID', name: 'Líquido', is_system: true, is_active: true, created_at: '', updated_at: '' },
    measurement_unit: { id: 1, uuid: 'mu-1', code: 'KG', name: 'Kilogramo', is_system: true, is_active: true, created_at: '', updated_at: '' },
    generation_frequency: { id: 1, uuid: 'gf-1', code: 'MONTHLY', name: 'Mensual', is_system: true, is_active: true, created_at: '', updated_at: '' },
    operational_status: { id: 1, uuid: 'os-1', code: 'ACTIVE', name: 'Activo', description: null, is_system: true, is_active: true, created_at: '', updated_at: '' },
    waste_stream_assignments: [
      { id: 1, waste_stream_id: 1, is_primary: true, waste_stream: { id: 1, uuid: 'ws-1', tenant_organization_id: null, code: 'Y8', name: 'Aceites minerales', description: null, tipo: 'Y', requires_manifest: true, requires_special_transport: false, is_system: true, is_active: true, metadata: null, created_at: '', updated_at: '' } },
    ],
    waste_un_codes: [],
    waste_hazard_characteristics: [
      { id: 1, hazard_characteristic_id: 1, hazard_characteristic: { id: 1, uuid: 'hc-1', code: 'TOXICO', name: 'Tóxico', risk_level: 7, description: null, is_system: true, is_active: true, created_at: '', updated_at: '' } },
    ],
    created_by: { id: 1, username: 'admin' },
    updated_by: { id: 1, username: 'admin' },
    has_viable_treatment: false,
    treatment_approval_mode: 'owner',
    ...overrides,
  }
}

// Evaluación del Gestor tal como la devuelve
// `GET /admin/wastes/{waste}/treatment-approvals`.
function approvalFixture() {
  return {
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
    created_at: '2026-07-01T00:00:00Z',
    updated_at: '2026-07-01T00:00:00Z',
    organization: { id: 2, legal_name: 'EcoGestor SAS' },
    branch_treatment: {
      id: 10,
      operational_name: 'Horno 1',
      branch_id: 7,
      treatment_id: 3,
      max_capacity: null,
      capacity_unit: 'KG',
      treatment: { id: 3, uuid: 'treat-3', code: 'INCIN', name: 'Incineración' },
      branch: { id: 7, name: 'Planta Norte' },
    },
  }
}

describe('WasteDetailScreen', () => {
  beforeEach(() => {
    currentUser = {
      id: 1,
      is_platform_staff: false,
      tenant_organization_id: 1,
      permissions: [
        'wastes.read',
        'wastes.update',
        'wastes.review',
        'wastes.classify',
        'wastes.reject',
        'treatment_approvals.read',
        'treatment_approvals.create',
      ],
    }
    fetchWasteMock.mockResolvedValue({ waste: baseWaste() })
    fetchWasteTreatmentApprovalsMock.mockResolvedValue({ data: [], current_page: 1, last_page: 1, total: 0, per_page: 15 })
    fetchWastePreapprovedMatchesMock.mockResolvedValue({ matches: [] })
    fetchAvailableBranchTreatmentsMock.mockResolvedValue({ branch_treatments: [] })
    fetchBranchTreatmentsMock.mockResolvedValue({
      data: [],
      current_page: 1,
      last_page: 1,
      total: 0,
      per_page: 15,
      kpis: { total: 0, active: 0, inactive: 0 },
    })
    fetchWasteFilesMock.mockResolvedValue({
      files: {
        WASTE_PHOTO: [
          {
            id: 100,
            uuid: 'file-100',
            tenant_organization_id: 1,
            entity_type: 'WASTE',
            entity_id: 20,
            file_category: 'WASTE_PHOTO',
            original_filename: 'foto1.jpg',
            stored_filename: 'uuid.jpg',
            file_extension: 'jpg',
            mime_type: 'image/jpeg',
            file_size_bytes: 102400,
            file_hash_sha256: null,
            storage_provider: 'local',
            storage_path: 'files/waste/20/waste_photo/uuid.jpg',
            visibility_level: 'INTERNAL',
            description: null,
            uploaded_by_user_id: 1,
            uploaded_at: '2026-07-01T00:00:00Z',
            is_active: true,
            created_at: '2026-07-01T00:00:00Z',
            updated_at: '2026-07-01T00:00:00Z',
          },
        ],
        SDS: [
          {
            id: 200,
            uuid: 'file-200',
            tenant_organization_id: 1,
            entity_type: 'WASTE',
            entity_id: 20,
            file_category: 'SDS',
            original_filename: 'ficha-seguridad.pdf',
            stored_filename: 'uuid.pdf',
            file_extension: 'pdf',
            mime_type: 'application/pdf',
            file_size_bytes: 204800,
            file_hash_sha256: null,
            storage_provider: 'local',
            storage_path: 'files/waste/20/sds/uuid.pdf',
            visibility_level: 'INTERNAL',
            description: null,
            uploaded_by_user_id: 1,
            uploaded_at: '2026-07-01T00:00:00Z',
            is_active: true,
            created_at: '2026-07-01T00:00:00Z',
            updated_at: '2026-07-01T00:00:00Z',
          },
        ],
      },
    })
    fetchWasteActivityMock.mockResolvedValue({ data: [], current_page: 1, last_page: 1, total: 0, per_page: 15 })
    fetchFileObjectUrlMock.mockResolvedValue('blob:mock-thumb-url')
    downloadFileMock.mockResolvedValue(undefined)
  })

  afterEach(() => {
    fetchWasteMock.mockReset()
    fetchWasteFilesMock.mockReset()
    fetchWasteActivityMock.mockReset()
    rejectWasteMock.mockReset()
    fetchWasteTreatmentApprovalsMock.mockReset()
    fetchWastePreapprovedMatchesMock.mockReset()
    fetchAvailableBranchTreatmentsMock.mockReset()
    fetchBranchTreatmentsMock.mockReset()
    createWasteTreatmentApprovalRequestMock.mockReset()
    usePreapprovedTreatmentMatchMock.mockReset()
    downloadFileMock.mockReset()
    fetchFileObjectUrlMock.mockReset()
    uploadFileMock.mockReset()
    fetchWasteBranchesMock.mockReset()
    pushMock.mockReset()
  })

  test('shows the waste name, status badge and waste_danger badge with the full hazard characteristic name (not the short code)', async () => {
    render(<WasteDetailScreen wasteId={20} />)

    await screen.findByText('Aceite Lubricante Usado')
    expect(screen.getByText('Declarado')).toBeInTheDocument()
    expect(screen.getByText('TOXICO')).toBeInTheDocument()
    expect(screen.queryByText('TOX')).not.toBeInTheDocument()
  })

  // Spec 005 (FR-015, R4): el residuo es de la organización y aplica en todas
  // sus sedes salvo exclusión; la sede vieja guardada en `wastes.branch_id` se
  // ignora, así que el encabezado ya no la muestra.
  test('el encabezado muestra código y organización, pero no la sede del residuo', async () => {
    render(<WasteDetailScreen wasteId={20} />)

    await screen.findByText('Aceite Lubricante Usado')
    expect(screen.queryByText(/Sede Principal/)).not.toBeInTheDocument()
  })

  // Pedido del usuario (2026-11-05): peso promedio y fecha de generación ya
  // no se capturan (wizard ni carga masiva, commit 19dccb3), así que la
  // pestaña General tampoco los muestra.
  test('la pestaña General no muestra Peso Promedio ni Fecha de Generación', async () => {
    render(<WasteDetailScreen wasteId={20} />)

    await screen.findByText('Aceite Lubricante Usado')
    expect(screen.getByText('Frecuencia de Generación')).toBeInTheDocument()
    expect(screen.queryByText('Peso Promedio')).not.toBeInTheDocument()
    expect(screen.queryByText('Fecha de Generación')).not.toBeInTheDocument()
  })

  // Decisión del usuario (2026-11-05): el estado del residuo lo gobierna la
  // evaluación del Gestor de forma automática. "Enviar a Revisión" y
  // "Clasificar" desaparecen (el backend quita sus rutas) y "Rechazar" depende
  // solo de `can_reject`, que calcula el backend (personal de EcoLink o Gestor
  // con relación activa, con `wastes.reject`, residuo en DEC o REV).
  describe('transiciones manuales del residuo (2026-11-05)', () => {
    test('el dueño del residuo con wastes.reject y can_reject false no ve "Rechazar" ni "Enviar a Revisión"', async () => {
      fetchWasteMock.mockResolvedValue({ waste: baseWaste({ status: 'DEC', can_reject: false }) })
      render(<WasteDetailScreen wasteId={20} />)
      await screen.findByText('Aceite Lubricante Usado')

      expect(screen.queryByRole('button', { name: 'Rechazar' })).not.toBeInTheDocument()
      expect(screen.queryByRole('button', { name: 'Enviar a Revisión' })).not.toBeInTheDocument()
    })

    test('sin can_reject en la respuesta tampoco se ofrece "Rechazar"', async () => {
      render(<WasteDetailScreen wasteId={20} />)
      await screen.findByText('Aceite Lubricante Usado')

      expect(screen.queryByRole('button', { name: 'Rechazar' })).not.toBeInTheDocument()
    })

    test('"Enviar a Revisión" y "Clasificar" no aparecen nunca, ni para el personal de EcoLink', async () => {
      currentUser = {
        id: 1,
        is_platform_staff: true,
        tenant_organization_id: null,
        permissions: ['wastes.read', 'wastes.update', 'wastes.review', 'wastes.classify', 'wastes.reject'],
      }
      for (const status of ['DEC', 'REV']) {
        fetchWasteMock.mockResolvedValue({ waste: baseWaste({ status, can_reject: true }) })
        const { unmount } = render(<WasteDetailScreen wasteId={20} />)
        await screen.findByText('Aceite Lubricante Usado')

        expect(screen.queryByRole('button', { name: 'Enviar a Revisión' })).not.toBeInTheDocument()
        expect(screen.queryByRole('button', { name: 'Clasificar' })).not.toBeInTheDocument()
        unmount()
      }
    })
  })

  // Gestor con relación activa: el backend devuelve `can_reject: true`.
  test('con can_reject true (Gestor vinculado) se puede rechazar con motivo obligatorio', async () => {
    currentUser = {
      id: 5,
      is_platform_staff: false,
      tenant_organization_id: 2,
      permissions: ['wastes.read', 'wastes.reject', 'treatment_approvals.read'],
    }
    fetchWasteMock.mockResolvedValue({ waste: baseWaste({ status: 'REV', can_reject: true, treatment_approval_mode: 'offer' }) })
    rejectWasteMock.mockResolvedValue({ waste: baseWaste({ status: 'BR' }) })
    render(<WasteDetailScreen wasteId={20} />)
    await screen.findByText('Aceite Lubricante Usado')

    fireEvent.click(screen.getByRole('button', { name: 'Rechazar' }))
    expect(screen.getByText('Motivo del rechazo', { selector: 'label' })).toHaveAttribute('data-required')
    expect(screen.getByLabelText('Motivo del rechazo')).toHaveAttribute('aria-required', 'true')
    fireEvent.change(screen.getByLabelText('Motivo del rechazo'), { target: { value: 'Datos incompletos' } })
    fireEvent.click(screen.getByRole('button', { name: 'Confirmar Rechazo' }))

    await vi.waitFor(() => {
      expect(rejectWasteMock).toHaveBeenCalledWith(20, { reason: 'Datos incompletos' })
    })
  })

  test('shows "Editar en el Asistente" while status is BR, routes to the wizard edit route', async () => {
    fetchWasteMock.mockResolvedValue({ waste: baseWaste({ status: 'BR' }) })
    render(<WasteDetailScreen wasteId={20} />)
    await screen.findByText('Aceite Lubricante Usado')

    fireEvent.click(screen.getByRole('button', { name: 'Editar en el Asistente' }))
    expect(pushMock).toHaveBeenCalledWith('/admin/wastes/20/edit')
  })

  // Bug real corregido (2026-09-28): antes era un `<a href>` -- navegación
  // plana de navegador hacia un endpoint `auth:sanctum`, sin manejo de error
  // propio. Ahora es un botón que dispara `downloadFile()` (fetch
  // autenticado + blob).
  test('Evidencias tab: SDS/documentos (no imagen) muestran nombre + botón "Descargar" que dispara la descarga autenticada', async () => {
    render(<WasteDetailScreen wasteId={20} />)
    await screen.findByText('Aceite Lubricante Usado')

    fireEvent.click(screen.getByRole('tab', { name: 'Evidencias' }))

    expect(await screen.findByText('ficha-seguridad.pdf')).toBeInTheDocument()
    expect(screen.queryByRole('link', { name: /descargar/i })).not.toBeInTheDocument()

    fireEvent.click(screen.getByRole('button', { name: 'Descargar' }))

    await vi.waitFor(() => {
      expect(downloadFileMock).toHaveBeenCalledWith(200, 'ficha-seguridad.pdf')
    })
  })

  test('Evidencias tab: muestra un mensaje de error visible si la descarga falla', async () => {
    downloadFileMock.mockRejectedValueOnce(new Error('Tu sesión expiró. Vuelve a iniciar sesión.'))
    render(<WasteDetailScreen wasteId={20} />)
    await screen.findByText('Aceite Lubricante Usado')

    fireEvent.click(screen.getByRole('tab', { name: 'Evidencias' }))
    await screen.findByText('ficha-seguridad.pdf')
    fireEvent.click(screen.getByRole('button', { name: 'Descargar' }))

    expect(await screen.findByRole('alert')).toHaveTextContent('Tu sesión expiró. Vuelve a iniciar sesión.')
  })

  // Mejora de UX (2026-09-28, ver resumen del agente frontend-web): las
  // fotos (WASTE_PHOTO / mime_type image/*) se distinguen visualmente de los
  // documentos -- thumbnail real en vez de solo nombre+"Descargar".
  test('Evidencias tab: las fotos se muestran como thumbnail clicable, no como nombre+"Descargar"', async () => {
    render(<WasteDetailScreen wasteId={20} />)
    await screen.findByText('Aceite Lubricante Usado')

    fireEvent.click(screen.getByRole('tab', { name: 'Evidencias' }))
    await screen.findByText('ficha-seguridad.pdf')

    const thumbnailTrigger = await screen.findByRole('button', { name: /ver imagen foto1\.jpg/i })
    expect(thumbnailTrigger).toBeInTheDocument()
    await vi.waitFor(() => expect(fetchFileObjectUrlMock).toHaveBeenCalledWith(100))
    expect(await within(thumbnailTrigger).findByRole('img', { name: 'foto1.jpg' })).toHaveAttribute(
      'src',
      'blob:mock-thumb-url'
    )
  })

  test('Evidencias tab: click en el thumbnail abre un lightbox con la imagen grande y un botón de Descargar', async () => {
    render(<WasteDetailScreen wasteId={20} />)
    await screen.findByText('Aceite Lubricante Usado')

    fireEvent.click(screen.getByRole('tab', { name: 'Evidencias' }))
    const thumbnailTrigger = await screen.findByRole('button', { name: /ver imagen foto1\.jpg/i })
    fireEvent.click(thumbnailTrigger)

    const dialog = await screen.findByRole('dialog')
    expect(within(dialog).getByText('foto1.jpg')).toBeInTheDocument()
    expect(within(dialog).getByRole('img', { name: 'foto1.jpg' })).toHaveAttribute('src', 'blob:mock-thumb-url')

    fireEvent.click(within(dialog).getByRole('button', { name: 'Descargar' }))
    await vi.waitFor(() => expect(downloadFileMock).toHaveBeenCalledWith(100, 'foto1.jpg'))
  })

  test('Tratamientos tab lists existing evaluations with status badges and price', async () => {
    fetchWasteTreatmentApprovalsMock.mockResolvedValue({
      data: [
        approvalFixture(),
      ],
      current_page: 1,
      last_page: 1,
      total: 1,
      per_page: 15,
    })

    render(<WasteDetailScreen wasteId={20} />)
    await screen.findByText('Aceite Lubricante Usado')

    fireEvent.click(screen.getByRole('tab', { name: 'Tratamientos' }))

    expect(await screen.findByText('EcoGestor SAS')).toBeInTheDocument()
    expect(screen.getByText('Incineración')).toBeInTheDocument()
    expect(screen.getByText('Aprobado')).toBeInTheDocument()
    expect(screen.getByText('Cotizado')).toBeInTheDocument()
    expect(screen.getByText('150.00 COP/KG')).toBeInTheDocument()
  })

  // Pedido del usuario (2026-08-14): el rechazo debe llegar al Generador CON
  // el motivo. Antes solo veía el badge "Rechazado" y no sabía qué corregir.
  test('Tratamientos tab shows the rejection reason so the owner knows why', async () => {
    fetchWasteTreatmentApprovalsMock.mockResolvedValue({
      data: [
        {
          ...approvalFixture(),
          technical_status: 'REJECTED',
          technical_notes: 'El tratamiento no aplica a esta corriente.',
        },
      ],
      current_page: 1,
      last_page: 1,
      total: 1,
      per_page: 15,
    })

    render(<WasteDetailScreen wasteId={20} />)
    await screen.findByText('Aceite Lubricante Usado')

    fireEvent.click(screen.getByRole('tab', { name: 'Tratamientos' }))

    expect(await screen.findByText('El tratamiento no aplica a esta corriente.')).toBeInTheDocument()
  })

  test('Tratamientos tab shows an empty message when there are no evaluations', async () => {
    render(<WasteDetailScreen wasteId={20} />)
    await screen.findByText('Aceite Lubricante Usado')

    fireEvent.click(screen.getByRole('tab', { name: 'Tratamientos' }))

    expect(await screen.findByText(/Sin evaluaciones de tratamiento/i)).toBeInTheDocument()
  })

  test('"Solicitar Evaluación" opens a dialog, lists available branch treatments and creates the request', async () => {
    fetchAvailableBranchTreatmentsMock.mockResolvedValue({
      branch_treatments: [
        { id: 10, treatment_name: 'Incineración', organization_name: 'EcoGestor SAS', branch_name: 'Planta Norte', max_capacity: '5000.00', capacity_unit: 'KG' },
      ],
    })
    createWasteTreatmentApprovalRequestMock.mockResolvedValue({
      treatment_approval: { id: 99, technical_status: 'PENDING', commercial_status: 'DRAFT' },
    })

    render(<WasteDetailScreen wasteId={20} />)
    await screen.findByText('Aceite Lubricante Usado')
    fireEvent.click(screen.getByRole('tab', { name: 'Tratamientos' }))
    await screen.findByText(/Sin evaluaciones de tratamiento/i)

    fireEvent.click(screen.getByRole('button', { name: 'Solicitar Evaluación' }))

    const option = await screen.findByRole('option', { name: /Incineración/ })
    fireEvent.click(option)
    fireEvent.click(screen.getByRole('button', { name: 'Confirmar Solicitud' }))

    await vi.waitFor(() => {
      expect(createWasteTreatmentApprovalRequestMock).toHaveBeenCalledWith(20, { branch_treatment_id: 10 })
    })
  })

  test('shows the "Tratamiento Preaprobado Detectado" card when there are unrequested matches, and using it calls usePreapprovedTreatmentMatch', async () => {
    fetchWastePreapprovedMatchesMock.mockResolvedValue({ matches: [detailMatch()] })
    // Spec 004 (contracts/api.md): fuera de Borrador el backend hereda en el
    // momento y responde 201 `{ treatment_approval, inherited: true }`.
    usePreapprovedTreatmentMatchMock.mockResolvedValue({
      treatment_approval: { id: 100, technical_status: 'APPROVED', commercial_status: 'DRAFT' },
      inherited: true,
    })

    render(<WasteDetailScreen wasteId={20} />)
    await screen.findByText('Aceite Lubricante Usado')
    fireEvent.click(screen.getByRole('tab', { name: 'Tratamientos' }))

    expect(await screen.findByText('Tratamientos Preaprobados Detectados')).toBeInTheDocument()
    expect(screen.getByText(/Reciclaje/)).toBeInTheDocument()
    // Ya no llegan precio ni restricciones (ajuste de seguridad de spec 004).
    expect(screen.getByText('Planta Sur · Aceite usado tipo')).toBeInTheDocument()
    expect(screen.queryByText(/200\.00/)).not.toBeInTheDocument()

    fireEvent.click(screen.getByRole('button', { name: 'Usar este tratamiento' }))

    await vi.waitFor(() => {
      expect(usePreapprovedTreatmentMatchMock).toHaveBeenCalledWith(20, 42)
    })
    // Spec 004, FR-017c / T016: la aprobación técnica quedó heredada y el
    // residuo pasó a Clasificado; falta la aprobación final. Nunca debe decir
    // que el Gestor tiene que confirmar la solicitud.
    expect(
      await screen.findByText(
        'La aprobación técnica quedó heredada del tratamiento preaprobado y el residuo pasó a Clasificado. Falta la aprobación final para que pueda usarse en Solicitudes de Servicio.'
      )
    ).toBeInTheDocument()
    expect(screen.queryByText(/Gestor debe confirmar/i)).not.toBeInTheDocument()
  })

  test('omite la sugerencia cuyo tratamiento de sede ya tiene una evaluación (branch_treatment.id)', async () => {
    fetchWastePreapprovedMatchesMock.mockResolvedValue({ matches: [detailMatch()] })
    fetchWasteTreatmentApprovalsMock.mockResolvedValue({
      data: [
        {
          id: 100,
          organization_id: 2,
          waste_id: 20,
          branch_treatment_id: 11,
          technical_status: 'APPROVED',
          commercial_status: 'DRAFT',
          unit_price: null,
          currency: 'COP',
          billing_unit: 'KG',
          is_active: true,
          organization: { id: 2, legal_name: 'EcoGestor SAS' },
          branch_treatment: { id: 11, operational_name: 'Horno 2', branch_id: 8, treatment_id: 4, max_capacity: null, capacity_unit: 'KG', treatment: { id: 4, uuid: 't-4', code: 'RECY', name: 'Reciclaje' }, branch: { id: 8, name: 'Planta Sur' } },
        },
      ],
      current_page: 1,
      last_page: 1,
      total: 1,
      per_page: 50,
    })

    render(<WasteDetailScreen wasteId={20} />)
    await screen.findByText('Aceite Lubricante Usado')
    fireEvent.click(screen.getByRole('tab', { name: 'Tratamientos' }))

    await vi.waitFor(() => {
      expect(fetchWastePreapprovedMatchesMock).toHaveBeenCalled()
    })
    await screen.findAllByText(/Reciclaje/)
    expect(screen.queryByText('Tratamientos Preaprobados Detectados')).not.toBeInTheDocument()
  })

  test('hides "Solicitar Evaluación" without treatment_approvals.create', async () => {
    currentUser = {
      id: 1,
      is_platform_staff: false,
      tenant_organization_id: 1,
      permissions: ['wastes.read', 'treatment_approvals.read'],
    }
    // El backend YA gatea `treatment_approvals.create` al calcular
    // `treatment_approval_mode` (Gate::allows('requestEvaluation', $waste))
    // -- sin ese permiso, viaja `null`.
    fetchWasteMock.mockResolvedValue({ waste: baseWaste({ treatment_approval_mode: null }) })
    render(<WasteDetailScreen wasteId={20} />)
    await screen.findByText('Aceite Lubricante Usado')
    fireEvent.click(screen.getByRole('tab', { name: 'Tratamientos' }))
    await screen.findByText(/Sin evaluaciones de tratamiento/i)

    expect(screen.queryByRole('button', { name: 'Solicitar Evaluación' })).not.toBeInTheDocument()
  })

  test('hides "Inactivar" without wastes.deactivate', async () => {
    currentUser = { id: 1, is_platform_staff: false, tenant_organization_id: 1, permissions: ['wastes.read'] }
    render(<WasteDetailScreen wasteId={20} />)
    await screen.findByText('Aceite Lubricante Usado')
    expect(screen.queryByRole('button', { name: 'Inactivar' })).not.toBeInTheDocument()
  })

  test('shows "Inactivar" when the actor has wastes.deactivate', async () => {
    currentUser = { id: 1, is_platform_staff: false, tenant_organization_id: 1, permissions: ['wastes.read', 'wastes.deactivate'] }
    render(<WasteDetailScreen wasteId={20} />)
    await screen.findByText('Aceite Lubricante Usado')
    expect(screen.getByRole('button', { name: 'Inactivar' })).toBeInTheDocument()
  })

  test('shows "Activar" (not "Inactivar") for an inactive waste when the actor has wastes.activate', async () => {
    fetchWasteMock.mockResolvedValue({ waste: baseWaste({ is_active: false }) })
    currentUser = { id: 1, is_platform_staff: false, tenant_organization_id: 1, permissions: ['wastes.read', 'wastes.activate'] }
    render(<WasteDetailScreen wasteId={20} />)
    await screen.findByText('Aceite Lubricante Usado')
    expect(screen.getByRole('button', { name: 'Activar' })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Inactivar' })).not.toBeInTheDocument()
  })

  // ---- Cadena Generador -> Subgestor -> Gestor (confirmado por stakeholders reales, 2026-08-09) ----

  test('Subgestor viendo el residuo de un Generador cliente: sin acciones de edición, con banner informativo', async () => {
    // tenant_organization_id (99) DISTINTO de baseWaste().organization_id (1)
    // -- si la pantalla cargó (200), el backend ya confirmó que es un
    // Subgestor autorizado (WastePolicy::view()).
    currentUser = {
      id: 1,
      is_platform_staff: false,
      tenant_organization_id: 99,
      permissions: [
        'wastes.read',
        'wastes.update',
        'wastes.review',
        'wastes.classify',
        'wastes.reject',
        'wastes.activate',
        'wastes.deactivate',
        'treatment_approvals.read',
        'treatment_approvals.create',
      ],
    }
    fetchWasteMock.mockResolvedValue({ waste: baseWaste({ treatment_approval_mode: 'forward' }) })
    render(<WasteDetailScreen wasteId={20} />)
    await screen.findByText('Aceite Lubricante Usado')

    expect(screen.getByRole('status')).toHaveTextContent(/viendo el residuo de un Generador cliente/i)
    expect(screen.queryByRole('button', { name: 'Enviar a Revisión' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Rechazar' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Inactivar' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Activar' })).not.toBeInTheDocument()
  })

  test('Subgestor con SOLO treatment_approvals.create (sin wastes.update) puede reenviar -- botón dice "Reenviar a Gestor"', async () => {
    currentUser = {
      id: 1,
      is_platform_staff: false,
      tenant_organization_id: 99,
      permissions: ['wastes.read', 'treatment_approvals.read', 'treatment_approvals.create'],
    }
    fetchWasteMock.mockResolvedValue({ waste: baseWaste({ treatment_approval_mode: 'forward' }) })
    render(<WasteDetailScreen wasteId={20} />)
    await screen.findByText('Aceite Lubricante Usado')
    fireEvent.click(screen.getByRole('tab', { name: 'Tratamientos' }))
    await screen.findByText(/Sin evaluaciones de tratamiento/i)

    expect(screen.getByRole('button', { name: 'Reenviar a Gestor' })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Solicitar Evaluación' })).not.toBeInTheDocument()
  })

  // ---- Gestor con relación comercial activa ofreciendo su propio tratamiento (2026-08-12) ----

  test('Gestor con relación activa: banner de Gestor y botón "Ofrecer mi Tratamiento" (no "Solicitar Evaluación" ni "Reenviar a Gestor")', async () => {
    currentUser = {
      id: 1,
      is_platform_staff: false,
      tenant_organization_id: 99,
      permissions: ['wastes.read', 'treatment_approvals.read', 'treatment_approvals.create'],
    }
    fetchWasteMock.mockResolvedValue({ waste: baseWaste({ treatment_approval_mode: 'offer' }) })
    render(<WasteDetailScreen wasteId={20} />)
    await screen.findByText('Aceite Lubricante Usado')

    expect(screen.getByRole('status')).toHaveTextContent(/ofrecer uno de tus propios tratamientos/i)

    fireEvent.click(screen.getByRole('tab', { name: 'Tratamientos' }))
    await screen.findByText(/Sin evaluaciones de tratamiento/i)

    expect(screen.getByRole('button', { name: 'Ofrecer mi Tratamiento' })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Solicitar Evaluación' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Reenviar a Gestor' })).not.toBeInTheDocument()
  })

  test('"Ofrecer mi Tratamiento" opens a dialog, lists the Gestor\'s own branch treatments (fetchBranchTreatments, not fetchAvailableBranchTreatments) and creates the request', async () => {
    currentUser = {
      id: 1,
      is_platform_staff: false,
      tenant_organization_id: 99,
      permissions: ['wastes.read', 'treatment_approvals.read', 'treatment_approvals.create'],
    }
    fetchWasteMock.mockResolvedValue({ waste: baseWaste({ treatment_approval_mode: 'offer' }) })
    fetchBranchTreatmentsMock.mockResolvedValue({
      data: [
        {
          id: 55,
          uuid: 'bt-55',
          tenant_organization_id: 99,
          organization_id: 99,
          branch_id: 7,
          treatment_id: 3,
          internal_code: 'BT-55',
          operational_name: 'Horno Propio',
          max_capacity: '3000.00',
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
          created_at: '2026-07-01T00:00:00Z',
          updated_at: '2026-07-01T00:00:00Z',
          created_by: null,
          updated_by: null,
          treatment: { id: 3, code: 'INCIN', name: 'Incineración Propia' },
          organization: { id: 99, legal_name: 'EcoGestor SAS' },
          branch: { id: 7, name: 'Planta Norte' },
        },
      ],
      current_page: 1,
      last_page: 1,
      total: 1,
      per_page: 15,
      kpis: { total: 1, active: 1, inactive: 0 },
    })
    createWasteTreatmentApprovalRequestMock.mockResolvedValue({
      treatment_approval: { id: 101, technical_status: 'PENDING', commercial_status: 'DRAFT' },
    })

    render(<WasteDetailScreen wasteId={20} />)
    await screen.findByText('Aceite Lubricante Usado')
    fireEvent.click(screen.getByRole('tab', { name: 'Tratamientos' }))
    await screen.findByText(/Sin evaluaciones de tratamiento/i)

    fireEvent.click(screen.getByRole('button', { name: 'Ofrecer mi Tratamiento' }))

    const option = await screen.findByRole('option', { name: /Incineración Propia/ })
    fireEvent.click(option)
    fireEvent.click(screen.getByRole('button', { name: 'Confirmar Oferta' }))

    await vi.waitFor(() => {
      expect(createWasteTreatmentApprovalRequestMock).toHaveBeenCalledWith(20, { branch_treatment_id: 55 })
    })
    expect(fetchBranchTreatmentsMock).toHaveBeenCalled()
    expect(fetchAvailableBranchTreatmentsMock).not.toHaveBeenCalled()
  })

  test('treatment_approval_mode=null (actor sin permiso de evaluación): no muestra botón de Solicitar/Reenviar/Ofrecer', async () => {
    currentUser = {
      id: 1,
      is_platform_staff: false,
      tenant_organization_id: 99,
      permissions: ['wastes.read', 'treatment_approvals.read'],
    }
    fetchWasteMock.mockResolvedValue({ waste: baseWaste({ treatment_approval_mode: null }) })
    render(<WasteDetailScreen wasteId={20} />)
    await screen.findByText('Aceite Lubricante Usado')
    fireEvent.click(screen.getByRole('tab', { name: 'Tratamientos' }))
    await screen.findByText(/Sin evaluaciones de tratamiento/i)

    expect(screen.queryByRole('button', { name: 'Solicitar Evaluación' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Reenviar a Gestor' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Ofrecer mi Tratamiento' })).not.toBeInTheDocument()
  })

  // Suspensión APR <-> SUS (2026-08-14). Se detectó en la pasada de navegador
  // que las funciones del cliente de API existían pero ninguna pantalla las
  // llamaba: la suspensión era API-only.
  describe('suspender / reactivar', () => {
    test('el staff de EcoLink suspende un residuo Aprobado indicando el motivo', async () => {
      currentUser = {
        id: 1,
        is_platform_staff: true,
        permissions: ['wastes.read', 'wastes.suspend'],
        tenant_organization_id: 99,
      }
      fetchWasteMock.mockResolvedValue({ waste: { ...baseWaste(), status: 'APR' } })
      suspendWasteMock.mockResolvedValue({ waste: { status: 'SUS' } })

      render(<WasteDetailScreen wasteId={20} />)
      await screen.findByText('Aceite Lubricante Usado')

      fireEvent.click(screen.getByRole('button', { name: 'Suspender' }))

      // El motivo es obligatorio: sin él no se puede confirmar.
      const confirm = screen.getByRole('button', { name: 'Confirmar Suspensión' })
      expect(confirm).toBeDisabled()

      expect(screen.getByText('Motivo de la suspensión', { selector: 'label' })).toHaveAttribute('data-required')
      fireEvent.change(screen.getByLabelText('Motivo de la suspensión'), {
        target: { value: 'Licencia ambiental del Gestor vencida.' },
      })
      fireEvent.click(screen.getByRole('button', { name: 'Confirmar Suspensión' }))

      await vi.waitFor(() =>
        expect(suspendWasteMock).toHaveBeenCalledWith(20, { reason: 'Licencia ambiental del Gestor vencida.' })
      )
      expect(await screen.findByText(/retirado de circulación/i)).toBeInTheDocument()
    })

    test('un residuo Suspendido ofrece Reactivar', async () => {
      currentUser = {
        id: 1,
        is_platform_staff: true,
        permissions: ['wastes.read', 'wastes.suspend'],
        tenant_organization_id: 99,
      }
      fetchWasteMock.mockResolvedValue({ waste: { ...baseWaste(), status: 'SUS' } })
      reactivateWasteMock.mockResolvedValue({ waste: { status: 'APR' } })

      render(<WasteDetailScreen wasteId={20} />)
      await screen.findByText('Aceite Lubricante Usado')

      fireEvent.click(screen.getByRole('button', { name: 'Reactivar' }))

      await vi.waitFor(() => expect(reactivateWasteMock).toHaveBeenCalledWith(20))
    })

    // Doble barrera, igual que en el backend: el permiso solo no alcanza.
    test('una organización cliente con el permiso NO ve la acción', async () => {
      currentUser = {
        id: 1,
        is_platform_staff: false,
        permissions: ['wastes.read', 'wastes.suspend'],
        tenant_organization_id: 1,
      }
      fetchWasteMock.mockResolvedValue({ waste: { ...baseWaste(), status: 'APR' } })

      render(<WasteDetailScreen wasteId={20} />)
      await screen.findByText('Aceite Lubricante Usado')

      expect(screen.queryByRole('button', { name: 'Suspender' })).not.toBeInTheDocument()
    })

    test('el staff sin el permiso tampoco la ve', async () => {
      currentUser = {
        id: 1,
        is_platform_staff: true,
        permissions: ['wastes.read'],
        tenant_organization_id: 99,
      }
      fetchWasteMock.mockResolvedValue({ waste: { ...baseWaste(), status: 'APR' } })

      render(<WasteDetailScreen wasteId={20} />)
      await screen.findByText('Aceite Lubricante Usado')

      expect(screen.queryByRole('button', { name: 'Suspender' })).not.toBeInTheDocument()
    })

    // Solo desde APR: un Clasificado todavía no está en circulación.
    test('un residuo Clasificado no es suspendible', async () => {
      currentUser = {
        id: 1,
        is_platform_staff: true,
        permissions: ['wastes.read', 'wastes.suspend'],
        tenant_organization_id: 99,
      }
      fetchWasteMock.mockResolvedValue({ waste: { ...baseWaste(), status: 'CLS' } })

      render(<WasteDetailScreen wasteId={20} />)
      await screen.findByText('Aceite Lubricante Usado')

      expect(screen.queryByRole('button', { name: 'Suspender' })).not.toBeInTheDocument()
    })
  })

  // Asignación delegada (Fase 2, 2026-08-15): registrar la evaluación de un
  // Gestor DE REFERENCIA, resuelta en su propia plataforma.
  describe('registrar evaluación externa', () => {
    beforeEach(() => {
      fetchAvailableBranchTreatmentsMock.mockResolvedValue({
        branch_treatments: [
          {
            id: 44,
            treatment_name: 'Incineración',
            organization_name: 'Gestor Externo S.A.S.',
            branch_name: 'Planta Sur',
            max_capacity: null,
            capacity_unit: 'KG',
          },
        ],
      })
    })

    test('con el permiso se ofrece la acción y se registra con el resultado', async () => {
      currentUser = {
        id: 1,
        is_platform_staff: true,
        permissions: ['wastes.read', 'treatment_approvals.read', 'treatment_approvals.assign_delegated'],
        tenant_organization_id: 99,
      }
      createDelegatedTreatmentApprovalMock.mockResolvedValue({ treatment_approval: { id: 500 } })

      render(<WasteDetailScreen wasteId={20} />)
      await screen.findByText('Aceite Lubricante Usado')

      fireEvent.click(screen.getByRole('tab', { name: 'Tratamientos' }))
      fireEvent.click(await screen.findByRole('button', { name: 'Registrar Evaluación Externa' }))

      // El selector pide SOLO Gestores de referencia utilizables: sin esto
      // ofrecería opciones que el backend rechaza con 422.
      await vi.waitFor(() =>
        expect(fetchAvailableBranchTreatmentsMock).toHaveBeenCalledWith(
          expect.objectContaining({ delegatedOnly: true })
        )
      )

      fireEvent.click(await screen.findByText('Incineración'))

      // El resultado es obligatorio: es la constancia de qué se evaluó.
      expect(screen.getByRole('button', { name: 'Registrar' })).toBeDisabled()

      expect(screen.getByText('Resultado de la evaluación', { selector: 'label' })).toHaveAttribute('data-required')
      fireEvent.change(screen.getByLabelText('Resultado de la evaluación'), {
        target: { value: 'Aprobado en la plataforma del Gestor.' },
      })
      fireEvent.click(screen.getByRole('button', { name: 'Registrar' }))

      await vi.waitFor(() =>
        expect(createDelegatedTreatmentApprovalMock).toHaveBeenCalledWith(20, {
          branch_treatment_id: 44,
          technical_notes: 'Aprobado en la plataforma del Gestor.',
        })
      )
    })

    test('sin el permiso la acción no aparece', async () => {
      currentUser = {
        id: 1,
        is_platform_staff: true,
        permissions: ['wastes.read', 'treatment_approvals.read', 'treatment_approvals.evaluate'],
        tenant_organization_id: 99,
      }

      render(<WasteDetailScreen wasteId={20} />)
      await screen.findByText('Aceite Lubricante Usado')

      fireEvent.click(screen.getByRole('tab', { name: 'Tratamientos' }))

      expect(screen.queryByRole('button', { name: 'Registrar Evaluación Externa' })).not.toBeInTheDocument()
    })

    test('si no hay Gestores de referencia vinculados lo dice, en vez de dejar el selector vacío', async () => {
      currentUser = {
        id: 1,
        is_platform_staff: false,
        permissions: ['wastes.read', 'treatment_approvals.read', 'treatment_approvals.assign_delegated'],
        tenant_organization_id: 2,
      }
      fetchAvailableBranchTreatmentsMock.mockResolvedValue({ branch_treatments: [] })

      render(<WasteDetailScreen wasteId={20} />)
      await screen.findByText('Aceite Lubricante Usado')

      fireEvent.click(screen.getByRole('tab', { name: 'Tratamientos' }))
      fireEvent.click(await screen.findByRole('button', { name: 'Registrar Evaluación Externa' }))

      expect(await screen.findByText(/No hay Gestores de referencia vinculados/i)).toBeInTheDocument()
    })
  })

  // Blindaje posterior a la aprobación (Fase 3, 2026-08-15): un residuo
  // APR/SUS ya respalda solicitudes y certificados.
  describe('residuo aprobado: edición bloqueada', () => {
    test('explica por qué no se puede editar y cuál es el camino', async () => {
      currentUser = {
        id: 1,
        is_platform_staff: false,
        permissions: ['wastes.read', 'wastes.update'],
        tenant_organization_id: 1,
      }
      fetchWasteMock.mockResolvedValue({ waste: { ...baseWaste(), status: 'APR' } })

      render(<WasteDetailScreen wasteId={20} />)
      await screen.findByText('Aceite Lubricante Usado')

      expect(screen.getByText(/ya no se puede editar/i)).toBeInTheDocument()
      expect(screen.getByText(/declara un residuo nuevo/i)).toBeInTheDocument()
      expect(screen.queryByRole('button', { name: 'Editar en el Asistente' })).not.toBeInTheDocument()
    })

    // El camino de soporte: EcoLink sí corrige, así que no le mostramos el
    // aviso dirigido al cliente.
    test('al staff de EcoLink no se le muestra ese aviso', async () => {
      currentUser = {
        id: 1,
        is_platform_staff: true,
        permissions: ['wastes.read', 'wastes.update'],
        tenant_organization_id: 99,
      }
      fetchWasteMock.mockResolvedValue({ waste: { ...baseWaste(), status: 'APR' } })

      render(<WasteDetailScreen wasteId={20} />)
      await screen.findByText('Aceite Lubricante Usado')

      expect(screen.queryByText(/ya no se puede editar/i)).not.toBeInTheDocument()
    })

    test('un residuo en Borrador sí ofrece editar', async () => {
      currentUser = {
        id: 1,
        is_platform_staff: false,
        permissions: ['wastes.read', 'wastes.update'],
        tenant_organization_id: 1,
      }
      fetchWasteMock.mockResolvedValue({ waste: { ...baseWaste(), status: 'BR' } })

      render(<WasteDetailScreen wasteId={20} />)
      await screen.findByText('Aceite Lubricante Usado')

      expect(screen.getByRole('button', { name: 'Editar en el Asistente' })).toBeInTheDocument()
      expect(screen.queryByText(/ya no se puede editar/i)).not.toBeInTheDocument()
    })
  })

  // -----------------------------------------------------------------------
  // Compatibilidad por corriente/UN: SUGIERE, no restringe (2026-08-18).
  //
  // Hasta hoy el backend EXCLUÍA de `available()` lo que no coincidía, y como
  // este selector es la única vía para elegir, esa ayuda se comportaba como una
  // regla -- una que el backend nunca tuvo: ninguna validación de
  // `WasteTreatmentApprovalController` mira corrientes ni códigos UN, así que
  // la misma asignación pasaba por API y era imposible por pantalla.
  // -----------------------------------------------------------------------
  describe('compatibilidad como sugerencia', () => {
    function conCompatibilidades() {
      fetchAvailableBranchTreatmentsMock.mockResolvedValue({
        branch_treatments: [
          { id: 10, treatment_name: 'Incineración', organization_name: 'EcoGestor SAS', branch_name: 'Planta Norte', max_capacity: null, capacity_unit: 'KG', compatibility: 'match' },
          { id: 11, treatment_name: 'Coprocesamiento', organization_name: 'EcoGestor SAS', branch_name: 'Planta Sur', max_capacity: null, capacity_unit: 'KG', compatibility: 'unrestricted' },
          { id: 12, treatment_name: 'Compostaje', organization_name: 'EcoGestor SAS', branch_name: 'Planta Este', max_capacity: null, capacity_unit: 'KG', compatibility: 'mismatch' },
        ],
      })
    }

    async function abrirSelector() {
      render(<WasteDetailScreen wasteId={20} />)
      await screen.findByText('Aceite Lubricante Usado')
      fireEvent.click(screen.getByRole('tab', { name: 'Tratamientos' }))
      await screen.findByText(/Sin evaluaciones de tratamiento/i)
      fireEvent.click(screen.getByRole('button', { name: 'Solicitar Evaluación' }))
    }

    // El punto de todo el cambio: lo que no coincide SIGUE ofreciéndose.
    test('ofrece también los que no coinciden con la corriente declarada', async () => {
      conCompatibilidades()
      await abrirSelector()

      expect(await screen.findByRole('option', { name: /Incineración/ })).toBeInTheDocument()
      expect(screen.getByRole('option', { name: /Compostaje/ })).toBeInTheDocument()
    })

    test('marca cuál coincide y cuál no', async () => {
      conCompatibilidades()
      await abrirSelector()

      await screen.findByRole('option', { name: /Incineración/ })
      expect(screen.getByText('Compatible')).toBeInTheDocument()
      expect(screen.getByText('No coincide con la corriente declarada')).toBeInTheDocument()
    })

    // `unrestricted` = el tratamiento no declaró catálogo. Anunciarlo en cada
    // fila sería ruido, y desde luego no debe leerse como incompatible.
    test('no marca nada cuando el tratamiento no declaró catálogo', async () => {
      conCompatibilidades()
      await abrirSelector()

      await screen.findByRole('option', { name: /Coprocesamiento/ })
      expect(screen.getAllByText('Compatible')).toHaveLength(1)
      expect(screen.getAllByText('No coincide con la corriente declarada')).toHaveLength(1)
    })

    test('se puede seleccionar y enviar uno que NO coincide', async () => {
      conCompatibilidades()
      createWasteTreatmentApprovalRequestMock.mockResolvedValue({ treatment_approval: { id: 900 } })
      await abrirSelector()

      fireEvent.click(await screen.findByRole('option', { name: /Compostaje/ }))
      fireEvent.click(screen.getByRole('button', { name: 'Confirmar Solicitud' }))

      await vi.waitFor(() =>
        expect(createWasteTreatmentApprovalRequestMock).toHaveBeenCalledWith(20, { branch_treatment_id: 12 })
      )
    })

    // El texto ya no puede prometer que solo se ofrecen compatibles.
    test('el aviso dice que se puede elegir cualquiera', async () => {
      conCompatibilidades()
      await abrirSelector()

      expect(await screen.findByText(/puedes elegir cualquiera/i)).toBeInTheDocument()
    })
  })
  // Spec 004, T028 (FR-014, SC-005): de qué preaprobado salió el residuo.
  describe('origen preaprobado (spec 004)', () => {
    test('muestra el preaprobado, el Gestor y que vino de la tarjeta "Residuo Preaprobado"', async () => {
      fetchWasteMock.mockResolvedValue({
        waste: {
          ...baseWaste(),
          preapproved_source_mode: 'TEMPLATE',
          preapproved_source_approval_id: 10,
          preapproved_source: {
            mode: 'TEMPLATE',
            treatment_approval_id: 10,
            preapproved_waste: { id: 40, name: 'Aceite usado tipo' },
            organization: { id: 2, legal_name: 'EcoGestor SAS' },
          },
        },
      })
      render(<WasteDetailScreen wasteId={20} />)

      const field = (await screen.findByText('Residuo Preaprobado de Origen')).parentElement as HTMLElement
      expect(field).toHaveTextContent('Aceite usado tipo · EcoGestor SAS')
      expect(field).toHaveTextContent('Declarado desde la opción "Residuo Preaprobado"')
    })

    test('indica cuando el origen vino de la sugerencia pasiva', async () => {
      fetchWasteMock.mockResolvedValue({
        waste: {
          ...baseWaste(),
          preapproved_source: {
            mode: 'SUGGESTION',
            treatment_approval_id: 10,
            preapproved_waste: { id: 40, name: 'Aceite usado tipo' },
            organization: { id: 2, legal_name: 'EcoGestor SAS' },
          },
        },
      })
      render(<WasteDetailScreen wasteId={20} />)

      const field = (await screen.findByText('Residuo Preaprobado de Origen')).parentElement as HTMLElement
      expect(field).toHaveTextContent('Tratamiento elegido desde la sugerencia "Tratamiento Preaprobado Detectado"')
    })

    test('sin origen no muestra el campo', async () => {
      fetchWasteMock.mockResolvedValue({ waste: { ...baseWaste(), preapproved_source: null } })
      render(<WasteDetailScreen wasteId={20} />)

      await screen.findByText('Aceite Lubricante Usado')
      expect(screen.queryByText('Residuo Preaprobado de Origen')).not.toBeInTheDocument()
    })
  })
  // Spec 004, T037b (FR-016c, decisión del usuario 2026-11-04): reemplazar la
  // ficha después de declarar vive en el detalle, no en el asistente.
  describe('reemplazar la ficha de seguridad desde Evidencias (spec 004, T037b)', () => {
    const pdf = (name = 'nueva-sds.pdf') => new File(['%PDF'], name, { type: 'application/pdf' })

    async function openEvidences(status = 'DEC') {
      fetchWasteMock.mockResolvedValue({ waste: baseWaste({ status }) })
      render(<WasteDetailScreen wasteId={20} />)
      // Timeout amplio: con la suite completa en paralelo, 1 s por defecto no alcanza.
      await screen.findByText('Aceite Lubricante Usado', {}, { timeout: 5000 })
      fireEvent.click(screen.getByRole('tab', { name: 'Evidencias' }))
      await screen.findByText('ficha-seguridad.pdf', {}, { timeout: 5000 })
    }

    test.each(['DEC', 'REV', 'CLS'])('el dueño ve «Reemplazar ficha» en %s, sin opción de quitarla', async (status) => {
      await openEvidences(status)

      expect(screen.getByLabelText('Reemplazar ficha')).toBeInTheDocument()
      expect(screen.queryByRole('button', { name: /Quitar/ })).not.toBeInTheDocument()
    })

    test.each(['BR', 'APR', 'SUS'])('el dueño no ve «Reemplazar ficha» en %s', async (status) => {
      await openEvidences(status)

      expect(screen.queryByLabelText('Reemplazar ficha')).not.toBeInTheDocument()
    })

    test('el personal de EcoLink sí puede reemplazarla en Aprobado', async () => {
      currentUser = { ...currentUser!, is_platform_staff: true, tenant_organization_id: null }
      await openEvidences('APR')

      expect(screen.getByLabelText('Reemplazar ficha')).toBeInTheDocument()
    })

    test('sin wastes.update, o sin ser el dueño, no se ofrece', async () => {
      currentUser = { ...currentUser!, permissions: currentUser!.permissions.filter((p) => p !== 'wastes.update') }
      await openEvidences('DEC')
      expect(screen.queryByLabelText('Reemplazar ficha')).not.toBeInTheDocument()
    })

    test('un actor de otra organización (Gestor vinculado) no lo ve', async () => {
      currentUser = { ...currentUser!, tenant_organization_id: 99 }
      await openEvidences('DEC')
      expect(screen.queryByLabelText('Reemplazar ficha')).not.toBeInTheDocument()
    })

    test('sube la nueva ficha como SDS del residuo y refresca la evidencia', async () => {
      uploadFileMock.mockResolvedValue({ file: { id: 201, original_filename: 'nueva-sds.pdf' } })
      await openEvidences('CLS')
      fetchWasteFilesMock.mockResolvedValue({
        files: { SDS: [{ id: 201, original_filename: 'nueva-sds.pdf', mime_type: 'application/pdf', file_extension: 'pdf', file_category: 'SDS' }] },
      })

      const file = pdf()
      fireEvent.change(screen.getByLabelText('Reemplazar ficha'), { target: { files: [file] } })

      await vi.waitFor(() => {
        expect(uploadFileMock).toHaveBeenCalledWith({ file, entityType: 'WASTE', entityId: 20, fileCategory: 'SDS' })
      })
      expect(await screen.findByText('nueva-sds.pdf')).toBeInTheDocument()
      expect(screen.queryByText('ficha-seguridad.pdf')).not.toBeInTheDocument()
      expect(screen.getByText('Ficha de seguridad reemplazada.')).toBeInTheDocument()
    })

    test('rechaza en el navegador un archivo que no es PDF o pasa de 10 MB', async () => {
      await openEvidences('DEC')

      fireEvent.change(screen.getByLabelText('Reemplazar ficha'), {
        target: { files: [new File(['x'], 'foto.jpg', { type: 'image/jpeg' })] },
      })
      expect(screen.getByRole('alert')).toHaveTextContent('La ficha de seguridad debe ser un PDF de máximo 10 MB.')

      const big = pdf('grande.pdf')
      Object.defineProperty(big, 'size', { value: 10 * 1024 * 1024 + 1 })
      fireEvent.change(screen.getByLabelText('Reemplazar ficha'), { target: { files: [big] } })
      expect(uploadFileMock).not.toHaveBeenCalled()
    })

    test('muestra el mensaje del servidor si rechaza el reemplazo (403)', async () => {
      uploadFileMock.mockRejectedValue(new Error('Este residuo ya no se puede editar.'))
      await openEvidences('CLS')

      fireEvent.change(screen.getByLabelText('Reemplazar ficha'), { target: { files: [pdf()] } })

      expect(await screen.findByRole('alert')).toHaveTextContent('Este residuo ya no se puede editar.')
      expect(screen.getByText('ficha-seguridad.pdf')).toBeInTheDocument()
    })

    test('muestra el mensaje de validación del servidor (422)', async () => {
      uploadFileMock.mockRejectedValue(new ApiValidationError('Error de validación.', { file: ['El archivo debe ser un PDF.'] }))
      await openEvidences('DEC')

      fireEvent.change(screen.getByLabelText('Reemplazar ficha'), { target: { files: [pdf()] } })

      expect(await screen.findByRole('alert')).toHaveTextContent('El archivo debe ser un PDF.')
    })
  })
  // Spec 005, US6 (FR-023): pestaña Sucursales, solo con `branches.read` y solo
  // para residuos de Generador (ni plantillas ni la referencia del catálogo del
  // Gestor, tipo PREAPPROVED). Un residuo declarado desde un preaprobado
  // (`is_preapproved`, spec 004) sigue siendo del Generador.
  describe('pestaña Sucursales (spec 005, US6)', () => {
    const withBranchesRead = () => {
      currentUser = {
        id: 1,
        is_platform_staff: false,
        tenant_organization_id: 1,
        permissions: ['wastes.read', 'branches.read'],
      }
    }
    const preapprovedType = { id: 9, uuid: 'wt-9', code: 'PREAPPROVED', name: 'Preaprobado', description: null, is_system: true, is_active: true, created_at: '', updated_at: '' }

    test('no aparece sin branches.read', async () => {
      render(<WasteDetailScreen wasteId={20} />)
      await screen.findByText('Aceite Lubricante Usado')

      expect(screen.queryByRole('tab', { name: 'Sucursales' })).not.toBeInTheDocument()
    })

    // Decisión de seguridad (2026-11-05): el backend solo deja ver las
    // sucursales al dueño del residuo y al personal de EcoLink; un Gestor o
    // Subgestor que ve el residuo por relación comercial recibe 403.
    test('no aparece para un usuario de otra organización aunque tenga branches.read', async () => {
      currentUser = {
        id: 2,
        is_platform_staff: false,
        tenant_organization_id: 3,
        permissions: ['wastes.read', 'branches.read'],
      }
      render(<WasteDetailScreen wasteId={20} />)
      await screen.findByText('Aceite Lubricante Usado')

      expect(screen.queryByRole('tab', { name: 'Sucursales' })).not.toBeInTheDocument()
    })

    test('aparece para el personal de EcoLink aunque no sea de la organización', async () => {
      currentUser = {
        id: 2,
        is_platform_staff: true,
        tenant_organization_id: null,
        permissions: ['wastes.read', 'branches.read'],
      }
      render(<WasteDetailScreen wasteId={20} />)
      await screen.findByText('Aceite Lubricante Usado')

      expect(screen.getByRole('tab', { name: 'Sucursales' })).toBeInTheDocument()
    })

    test('no aparece en una plantilla', async () => {
      withBranchesRead()
      fetchWasteMock.mockResolvedValue({ waste: baseWaste({ is_template: true }) })
      render(<WasteDetailScreen wasteId={20} />)
      await screen.findByText('Aceite Lubricante Usado')

      expect(screen.queryByRole('tab', { name: 'Sucursales' })).not.toBeInTheDocument()
    })

    test('no aparece en la referencia del catálogo del Gestor (tipo PREAPPROVED)', async () => {
      withBranchesRead()
      fetchWasteMock.mockResolvedValue({ waste: baseWaste({ waste_type_id: 9, waste_type: preapprovedType }) })
      render(<WasteDetailScreen wasteId={20} />)
      await screen.findByText('Aceite Lubricante Usado')

      expect(screen.queryByRole('tab', { name: 'Sucursales' })).not.toBeInTheDocument()
    })

    test('sí aparece en un residuo del Generador declarado desde un preaprobado', async () => {
      withBranchesRead()
      fetchWasteMock.mockResolvedValue({ waste: baseWaste({ is_preapproved: true }) })
      render(<WasteDetailScreen wasteId={20} />)
      await screen.findByText('Aceite Lubricante Usado')

      expect(screen.getByRole('tab', { name: 'Sucursales' })).toBeInTheDocument()
    })

    test('carga perezosa: pide las sucursales solo al abrir la pestaña', async () => {
      withBranchesRead()
      fetchWasteBranchesMock.mockResolvedValue({
        data: [
          { id: 1, name: 'Sede Bogotá', code: 'IMMETAL_BOGOTA', is_active: true, is_primary: true, is_excluded: false, excluded_at: null, excluded_by: null },
        ],
        can_manage: false,
      })
      render(<WasteDetailScreen wasteId={20} />)
      await screen.findByText('Aceite Lubricante Usado')

      expect(fetchWasteBranchesMock).not.toHaveBeenCalled()

      fireEvent.click(screen.getByRole('tab', { name: 'Sucursales' }))

      expect(await screen.findByText('Sede Bogotá')).toBeInTheDocument()
      expect(fetchWasteBranchesMock).toHaveBeenCalledWith(20)
      expect(screen.getByText('Aplica')).toBeInTheDocument()
    })
  })
})
