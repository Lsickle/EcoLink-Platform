import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { UnloadRequestDetailScreen } from './UnloadRequestDetailScreen'

const fetchUnloadRequestMock = vi.fn()
const submitUnloadRequestMock = vi.fn()
const approveUnloadRequestMock = vi.fn()
const rejectUnloadRequestMock = vi.fn()
const deleteUnloadRequestMock = vi.fn()
const fetchBranchLocationsMock = vi.fn()
const confirmPlantReceptionScheduleMock = vi.fn()
const createManifestUnloadMock = vi.fn()
const searchContactsMock = vi.fn()
const pushMock = vi.fn()

vi.mock('app/features/admin/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/api')>()
  return {
    ...actual,
    fetchUnloadRequest: (...args: unknown[]) => fetchUnloadRequestMock(...args),
    submitUnloadRequest: (...args: unknown[]) => submitUnloadRequestMock(...args),
    approveUnloadRequest: (...args: unknown[]) => approveUnloadRequestMock(...args),
    rejectUnloadRequest: (...args: unknown[]) => rejectUnloadRequestMock(...args),
    deleteUnloadRequest: (...args: unknown[]) => deleteUnloadRequestMock(...args),
    fetchBranchLocations: (...args: unknown[]) => fetchBranchLocationsMock(...args),
    confirmPlantReceptionSchedule: (...args: unknown[]) => confirmPlantReceptionScheduleMock(...args),
    createManifestUnload: (...args: unknown[]) => createManifestUnloadMock(...args),
    searchContacts: (...args: unknown[]) => searchContactsMock(...args),
  }
})

vi.mock('next/navigation', () => ({
  useRouter: () => ({ push: pushMock }),
}))

let currentUser: { id: number; is_platform_staff: boolean; permissions: string[]; tenant_organization_id: number } | null = null

vi.mock('app/provider/auth', () => ({
  useAuth: () => ({ user: currentUser, isLoading: false, refresh: vi.fn(), logout: vi.fn() }),
  useRequireAuth: () => ({ isAuthorized: true, user: currentUser, isLoading: false }),
}))

// carrier_organization_id=1 (transportador) -- receiving_branch.organization_id=2
// (Gestor receptor, organización DISTINTA).
function baseUnloadRequest(overrides: Partial<Record<string, unknown>> = {}) {
  return {
    id: 12,
    uuid: 'unl-12',
    tenant_organization_id: 1,
    request_number: 'SOL-1-ABCDEFGH',
    receiving_branch_id: 3,
    manifest_load_id: null,
    transport_schedule_id: 9,
    origin_branch_id: 2,
    carrier_organization_id: 1,
    vehicle_id: 5,
    transport_personnel_id: 6,
    service_modality: 'COLLECTION',
    estimated_arrival_at: null,
    priority: 'MEDIUM',
    rejection_reason: null,
    transport_discrepancy_notes: null,
    is_active: true,
    created_at: '2026-07-20T00:00:00Z',
    updated_at: '2026-07-20T00:00:00Z',
    unload_request_status: { id: 2, code: 'SUBMITTED', name: 'Enviada', sort_order: 2, is_initial: false, is_final: false, is_active: true },
    receiving_branch: { id: 3, name: 'Planta Norte', organization_id: 2 },
    manifest_load: null,
    transport_schedule: { id: 9, schedule_number: 'PRG-1-ABCDEFGH', organization_id: 1 },
    origin_branch: { id: 2, name: 'Bodega Central', organization_id: 1 },
    carrier_organization: { id: 1, legal_name: 'Transportes ABC S.A.S.' },
    vehicle: { id: 5, plate_number: 'ABC123', vehicle_type_id: 1, operational_status: 'ACTIVE', vehicle_type: { id: 1, name: 'Camión' } },
    transport_personnel: {
      id: 6,
      person_id: 7,
      license_number: 'C2-1',
      license_category: 'C2',
      license_expiration_date: '2027-01-01',
      has_hazmat_permit: true,
      person: { id: 7, full_name: 'Juan Pérez', document_type: 'CC', document_number: '123' },
    },
    items: [
      {
        id: 100,
        uuid: 'uri-100',
        unload_request_id: 12,
        manifest_load_item_id: null,
        waste_id: 20,
        requested_quantity: '10.000',
        unit_of_measure: 'KG',
        packaging_type: null,
        line_number: 1,
        is_active: true,
        waste: { id: 20, name: 'Aceite usado', code: 'A-001' },
      },
    ],
    active_reception_schedule: null,
    // Spec 009: en SUBMITTED de un paso decide la organización receptora (2).
    target_organization_id: 2,
    target_organization: { id: 2, legal_name: 'EcoGestor SAS' },
    pending_decider_organization_id: 2,
    intermediary_decided_at: null,
    ...overrides,
  }
}

describe('UnloadRequestDetailScreen', () => {
  beforeEach(() => {
    currentUser = { id: 1, is_platform_staff: false, permissions: ['unload_requests.read'], tenant_organization_id: 1 }
    fetchUnloadRequestMock.mockResolvedValue({ unload_request: baseUnloadRequest() })
    fetchBranchLocationsMock.mockResolvedValue({ data: [], current_page: 1, last_page: 1, total: 0, per_page: 15 })
  })

  afterEach(() => {
    fetchUnloadRequestMock.mockReset()
    submitUnloadRequestMock.mockReset()
    approveUnloadRequestMock.mockReset()
    rejectUnloadRequestMock.mockReset()
    deleteUnloadRequestMock.mockReset()
    // `mockClear` (no `mockReset`): este afterEach corre antes del desmontaje
    // de Testing Library y el efecto de `PlantReceptionSchedulePanel` puede
    // llamar a `fetchBranchLocations` en ese hueco; sin respuesta, `.then`
    // revienta y el fallo cae en un test al azar.
    fetchBranchLocationsMock.mockClear()
    confirmPlantReceptionScheduleMock.mockReset()
    createManifestUnloadMock.mockReset()
    searchContactsMock.mockReset()
    pushMock.mockReset()
  })

  test('renders request number, receiving branch, carrier and items', async () => {
    render(<UnloadRequestDetailScreen unloadRequestId={12} />)

    await screen.findByText('SOL-1-ABCDEFGH')
    expect(screen.getAllByText('Planta Norte').length).toBeGreaterThan(0)
    expect(screen.getByText(/Transportes ABC S.A.S./)).toBeInTheDocument()
    expect(screen.getByText('Aceite usado')).toBeInTheDocument()
    expect(screen.getByText('Enviada')).toBeInTheDocument()
  })

  test('hides transition actions without any unload_requests permission', async () => {
    render(<UnloadRequestDetailScreen unloadRequestId={12} />)
    await screen.findByText('SOL-1-ABCDEFGH')

    expect(screen.queryByRole('button', { name: 'Enviar' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Aprobar' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Rechazar' })).not.toBeInTheDocument()
  })

  test('shows "Enviar" for the carrier owner in DRAFT and submits', async () => {
    currentUser = {
      id: 1,
      is_platform_staff: false,
      permissions: ['unload_requests.read', 'unload_requests.update'],
      tenant_organization_id: 1,
    }
    fetchUnloadRequestMock.mockResolvedValue({
      unload_request: baseUnloadRequest({ unload_request_status: { id: 1, code: 'DRAFT', name: 'Borrador', is_final: false } }),
    })
    submitUnloadRequestMock.mockResolvedValue({ unload_request: { id: 12 } })
    render(<UnloadRequestDetailScreen unloadRequestId={12} />)
    await screen.findByText('SOL-1-ABCDEFGH')

    fetchUnloadRequestMock.mockResolvedValue({
      unload_request: baseUnloadRequest({ unload_request_status: { id: 2, code: 'SUBMITTED', name: 'Enviada', is_final: false } }),
    })
    fireEvent.click(screen.getByRole('button', { name: 'Enviar' }))

    await waitFor(() => expect(submitUnloadRequestMock).toHaveBeenCalledWith(12))
  })

  test('hides "Aprobar" for the carrier owner (not the receiving organization)', async () => {
    currentUser = {
      id: 1,
      is_platform_staff: false,
      permissions: ['unload_requests.read', 'unload_requests.decide'],
      tenant_organization_id: 1,
    }
    render(<UnloadRequestDetailScreen unloadRequestId={12} />)
    await screen.findByText('SOL-1-ABCDEFGH')

    // El actor pertenece a la organización carrier (1), NO a la receptora (2).
    expect(screen.queryByRole('button', { name: 'Aprobar' })).not.toBeInTheDocument()
  })

  test('shows "Aprobar" for the receiving organization owner', async () => {
    currentUser = {
      id: 2,
      is_platform_staff: false,
      permissions: ['unload_requests.read', 'unload_requests.decide'],
      tenant_organization_id: 2,
    }
    approveUnloadRequestMock.mockResolvedValue({ unload_request: { id: 12 } })
    render(<UnloadRequestDetailScreen unloadRequestId={12} />)
    await screen.findByText('SOL-1-ABCDEFGH')

    expect(screen.getByRole('button', { name: 'Aprobar' })).toBeInTheDocument()
  })

  test('rejects with a reason', async () => {
    currentUser = {
      id: 2,
      is_platform_staff: false,
      permissions: ['unload_requests.read', 'unload_requests.decide'],
      tenant_organization_id: 2,
    }
    rejectUnloadRequestMock.mockResolvedValue({ unload_request: { id: 12 } })
    render(<UnloadRequestDetailScreen unloadRequestId={12} />)
    await screen.findByText('SOL-1-ABCDEFGH')

    fireEvent.click(screen.getByRole('button', { name: 'Rechazar' }))
    expect(screen.getByText('Motivo de Rechazo', { selector: 'label' })).toHaveAttribute('data-required')
    expect(screen.getByLabelText('Motivo de Rechazo')).toHaveAttribute('aria-required', 'true')
    fireEvent.change(screen.getByLabelText('Motivo de Rechazo'), { target: { value: 'Documentación incompleta' } })
    fireEvent.click(screen.getByRole('button', { name: 'Confirmar rechazo' }))

    await waitFor(() =>
      expect(rejectUnloadRequestMock).toHaveBeenCalledWith(12, { rejection_reason: 'Documentación incompleta' })
    )
  })

  test('shows the plant reception schedule panel note when the request is not Approved', async () => {
    render(<UnloadRequestDetailScreen unloadRequestId={12} />)
    await screen.findByText('SOL-1-ABCDEFGH')

    expect(screen.getByText(/solo puede proponerse sobre una solicitud Aprobada/)).toBeInTheDocument()
  })

  test('shows "Programar Recepción" button once Approved with manage permission', async () => {
    currentUser = {
      id: 1,
      is_platform_staff: false,
      permissions: ['unload_requests.read', 'plant_reception_schedules.manage'],
      tenant_organization_id: 1,
    }
    fetchUnloadRequestMock.mockResolvedValue({
      unload_request: baseUnloadRequest({ unload_request_status: { id: 3, code: 'APPROVED', name: 'Aprobada', is_final: true } }),
    })
    render(<UnloadRequestDetailScreen unloadRequestId={12} />)
    await screen.findByText('SOL-1-ABCDEFGH')

    expect(await screen.findByRole('button', { name: '+ Programar Recepción' })).toBeInTheDocument()
  })

  // Spec 009, US1 (T029).
  test('shows the target organization, the origin branch and the driver', async () => {
    render(<UnloadRequestDetailScreen unloadRequestId={12} />)
    await screen.findByText('SOL-1-ABCDEFGH')

    expect(screen.getByText('Destinatario')).toBeInTheDocument()
    expect(screen.getByText('EcoGestor SAS')).toBeInTheDocument()
    expect(screen.getByText('Sede de Origen')).toBeInTheDocument()
    expect(screen.getByText('Bodega Central')).toBeInTheDocument()
    expect(screen.getByText('Conductor')).toBeInTheDocument()
    expect(screen.getByText('Juan Pérez')).toBeInTheDocument()
  })

  const draftStatus = { id: 1, code: 'DRAFT', name: 'Borrador', is_final: false }
  const carrierEditor = {
    id: 1,
    is_platform_staff: false,
    permissions: ['unload_requests.read', 'unload_requests.update'],
    tenant_organization_id: 1,
  }

  test('shows Editar and Eliminar to the carrier in DRAFT', async () => {
    currentUser = carrierEditor
    fetchUnloadRequestMock.mockResolvedValue({ unload_request: baseUnloadRequest({ unload_request_status: draftStatus }) })
    render(<UnloadRequestDetailScreen unloadRequestId={12} />)
    await screen.findByText('SOL-1-ABCDEFGH')

    fireEvent.click(screen.getByRole('button', { name: 'Editar' }))
    expect(pushMock).toHaveBeenCalledWith('/admin/unload-requests/12/edit')
    expect(screen.getByRole('button', { name: 'Eliminar' })).toBeInTheDocument()
  })

  test('hides Editar and Eliminar outside DRAFT', async () => {
    currentUser = carrierEditor
    render(<UnloadRequestDetailScreen unloadRequestId={12} />)
    await screen.findByText('SOL-1-ABCDEFGH')

    expect(screen.queryByRole('button', { name: 'Editar' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Eliminar' })).not.toBeInTheDocument()
  })

  test('hides Editar and Eliminar from the receiving organization in DRAFT', async () => {
    currentUser = { ...carrierEditor, id: 2, tenant_organization_id: 2 }
    fetchUnloadRequestMock.mockResolvedValue({ unload_request: baseUnloadRequest({ unload_request_status: draftStatus }) })
    render(<UnloadRequestDetailScreen unloadRequestId={12} />)
    await screen.findByText('SOL-1-ABCDEFGH')

    expect(screen.queryByRole('button', { name: 'Editar' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Eliminar' })).not.toBeInTheDocument()
  })

  test('deletes the draft after confirming and goes back to the list', async () => {
    currentUser = carrierEditor
    fetchUnloadRequestMock.mockResolvedValue({ unload_request: baseUnloadRequest({ unload_request_status: draftStatus }) })
    deleteUnloadRequestMock.mockResolvedValue(undefined)
    render(<UnloadRequestDetailScreen unloadRequestId={12} />)
    await screen.findByText('SOL-1-ABCDEFGH')

    fireEvent.click(screen.getByRole('button', { name: 'Eliminar' }))
    expect(deleteUnloadRequestMock).not.toHaveBeenCalled()
    fireEvent.click(await screen.findByRole('button', { name: 'Eliminar solicitud' }))

    await waitFor(() => expect(deleteUnloadRequestMock).toHaveBeenCalledWith(12))
    await waitFor(() => expect(pushMock).toHaveBeenCalledWith('/admin/unload-requests'))
  })

  test('hides Aprobar and Rechazar from the receiving organization when it is not the pending decider', async () => {
    currentUser = { id: 2, is_platform_staff: false, permissions: ['unload_requests.read', 'unload_requests.decide'], tenant_organization_id: 2 }
    // Dos pasos, primer paso: decide el destinatario (Subgestor 30), no la receptora (2).
    fetchUnloadRequestMock.mockResolvedValue({
      unload_request: baseUnloadRequest({ target_organization_id: 30, pending_decider_organization_id: 30 }),
    })
    render(<UnloadRequestDetailScreen unloadRequestId={12} />)
    await screen.findByText('SOL-1-ABCDEFGH')

    expect(screen.queryByRole('button', { name: 'Aprobar' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Rechazar' })).not.toBeInTheDocument()
  })

  test('shows Aprobar and Rechazar to the pending decider in INTERMEDIARY_APPROVED', async () => {
    currentUser = { id: 2, is_platform_staff: false, permissions: ['unload_requests.read', 'unload_requests.decide'], tenant_organization_id: 2 }
    fetchUnloadRequestMock.mockResolvedValue({
      unload_request: baseUnloadRequest({
        target_organization_id: 30,
        pending_decider_organization_id: 2,
        unload_request_status: { id: 5, code: 'INTERMEDIARY_APPROVED', name: 'Pendiente del Gestor', is_final: false },
      }),
    })
    render(<UnloadRequestDetailScreen unloadRequestId={12} />)
    await screen.findByText('SOL-1-ABCDEFGH')

    expect(screen.getByText('Pendiente del Gestor')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Aprobar' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Rechazar' })).toBeInTheDocument()
  })

  // Spec 009, US3 (T041): aprobación en dos pasos.
  const intermediaryApproved = {
    target_organization_id: 30,
    target_organization: { id: 30, legal_name: 'SubGestor SAS' },
    pending_decider_organization_id: 2,
    unload_request_status: { id: 5, code: 'INTERMEDIARY_APPROVED', name: 'Pendiente del Gestor', is_final: false },
    intermediary_decided_at: '2026-11-07T15:30:00Z',
  }

  test('shows who approved the first step while pending the Gestor', async () => {
    fetchUnloadRequestMock.mockResolvedValue({ unload_request: baseUnloadRequest(intermediaryApproved) })
    render(<UnloadRequestDetailScreen unloadRequestId={12} />)
    await screen.findByText('SOL-1-ABCDEFGH')

    expect(screen.getByText('Pendiente del Gestor')).toBeInTheDocument()
    expect(screen.getByText('Primer paso aprobado por')).toBeInTheDocument()
    // Sin usuario (T044e): la organización del destinatario y la fecha.
    expect(screen.getByText(/^SubGestor SAS · /)).toBeInTheDocument()
  })

  test('hides the first-step approver on single-step requests', async () => {
    render(<UnloadRequestDetailScreen unloadRequestId={12} />)
    await screen.findByText('SOL-1-ABCDEFGH')

    expect(screen.queryByText('Primer paso aprobado por')).not.toBeInTheDocument()
  })

  test('the Subgestor decides the first step; the receiving Gestor does not', async () => {
    const firstStep = baseUnloadRequest({
      target_organization_id: 30,
      target_organization: { id: 30, legal_name: 'SubGestor SAS' },
      pending_decider_organization_id: 30,
    })
    fetchUnloadRequestMock.mockResolvedValue({ unload_request: firstStep })

    currentUser = { id: 31, is_platform_staff: false, permissions: ['unload_requests.read', 'unload_requests.decide'], tenant_organization_id: 30 }
    const { unmount } = render(<UnloadRequestDetailScreen unloadRequestId={12} />)
    await screen.findByText('SOL-1-ABCDEFGH')
    expect(screen.getByRole('button', { name: 'Aprobar' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Rechazar' })).toBeInTheDocument()
    unmount()

    currentUser = { id: 2, is_platform_staff: false, permissions: ['unload_requests.read', 'unload_requests.decide'], tenant_organization_id: 2 }
    render(<UnloadRequestDetailScreen unloadRequestId={12} />)
    await screen.findByText('SOL-1-ABCDEFGH')
    expect(screen.queryByRole('button', { name: 'Aprobar' })).not.toBeInTheDocument()
  })

  test('the Subgestor no longer decides once pending the Gestor', async () => {
    currentUser = { id: 31, is_platform_staff: false, permissions: ['unload_requests.read', 'unload_requests.decide'], tenant_organization_id: 30 }
    fetchUnloadRequestMock.mockResolvedValue({ unload_request: baseUnloadRequest(intermediaryApproved) })
    render(<UnloadRequestDetailScreen unloadRequestId={12} />)
    await screen.findByText('SOL-1-ABCDEFGH')

    expect(screen.queryByRole('button', { name: 'Aprobar' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Rechazar' })).not.toBeInTheDocument()
  })

  // Spec 009, T054: auxiliar en el detalle.
  test('shows the assistant when there is one', async () => {
    fetchUnloadRequestMock.mockResolvedValue({
      unload_request: baseUnloadRequest({
        assistant_personnel_id: 8,
        assistant_personnel: {
          id: 8,
          person_id: 9,
          license_number: null,
          license_category: null,
          license_expiration_date: null,
          has_hazmat_permit: false,
          person: { id: 9, full_name: 'Ana Gómez', document_type: 'CC', document_number: '456' },
        },
      }),
    })
    render(<UnloadRequestDetailScreen unloadRequestId={12} />)
    await screen.findByText('SOL-1-ABCDEFGH')

    expect(screen.getByText('Auxiliar')).toBeInTheDocument()
    expect(screen.getByText('Ana Gómez')).toBeInTheDocument()
  })

  // Spec 009, decisión 14: la cita la gestionan solo los dos lados de la solicitud.
  test('the Subgestor of a two-step request can schedule the reception', async () => {
    currentUser = { id: 31, is_platform_staff: false, permissions: ['unload_requests.read', 'plant_reception_schedules.manage'], tenant_organization_id: 30 }
    fetchUnloadRequestMock.mockResolvedValue({
      unload_request: baseUnloadRequest({
        target_organization_id: 30,
        target_organization: { id: 30, legal_name: 'SubGestor SAS' },
        pending_decider_organization_id: null,
        unload_request_status: { id: 3, code: 'APPROVED', name: 'Aprobada', is_final: false },
      }),
    })
    render(<UnloadRequestDetailScreen unloadRequestId={12} />)
    await screen.findByText('SOL-1-ABCDEFGH')

    expect(await screen.findByRole('button', { name: '+ Programar Recepción' })).toBeInTheDocument()
  })

  test('an organization on neither side does not see the reception actions', async () => {
    currentUser = { id: 70, is_platform_staff: false, permissions: ['unload_requests.read', 'plant_reception_schedules.manage'], tenant_organization_id: 77 }
    fetchUnloadRequestMock.mockResolvedValue({
      unload_request: baseUnloadRequest({ unload_request_status: { id: 3, code: 'APPROVED', name: 'Aprobada', is_final: false } }),
    })
    render(<UnloadRequestDetailScreen unloadRequestId={12} />)
    await screen.findByText('SOL-1-ABCDEFGH')

    expect(screen.queryByRole('button', { name: '+ Programar Recepción' })).not.toBeInTheDocument()
  })

  test('platform staff keeps Aprobar while a decision is pending', async () => {
    currentUser = { id: 9, is_platform_staff: true, permissions: ['unload_requests.read', 'unload_requests.decide'], tenant_organization_id: 99 }
    render(<UnloadRequestDetailScreen unloadRequestId={12} />)
    await screen.findByText('SOL-1-ABCDEFGH')

    expect(screen.getByRole('button', { name: 'Aprobar' })).toBeInTheDocument()
  })

  test('shows the load error message when fetching fails', async () => {
    fetchUnloadRequestMock.mockRejectedValue(new Error('boom'))
    render(<UnloadRequestDetailScreen unloadRequestId={12} />)

    expect(await screen.findByRole('alert')).toHaveTextContent('boom')
  })
})

describe('UnloadRequestDetailScreen -- Generar Manifiesto de Descargue', () => {
  const approvedWithConfirmedSchedule = () =>
    baseUnloadRequest({
      unload_request_status: { id: 3, code: 'APPROVED', name: 'Aprobada', is_final: false },
      active_reception_schedule: {
        id: 200,
        uuid: 'prs-200',
        tenant_organization_id: 2,
        unload_request_id: 12,
        receiving_branch_id: 3,
        dock_location_id: null,
        scheduled_date: '2026-07-22',
        scheduled_start_at: '2026-07-22T08:00:00Z',
        scheduled_end_at: '2026-07-22T10:00:00Z',
        proposed_by_role: 'LOGISTICS_COORDINATOR',
        proposed_by_side: 'requesting',
        proposed_by_me: false,
        proposed_at: '2026-07-20T00:00:00Z',
        counter_proposed_date: null,
        counter_proposed_start_at: null,
        counter_proposed_end_at: null,
        counter_proposed_by_role: null,
        counter_proposed_by_side: null,
        counter_proposed_by_me: false,
        counter_proposed_at: null,
        confirmed_by_me: false,
        confirmed_at: '2026-07-20T01:00:00Z',
        status: 'CONFIRMED',
        reschedule_reason: null,
        rejection_reason: null,
        version_number: 1,
        parent_schedule_id: null,
        is_active: true,
      },
    })

  beforeEach(() => {
    fetchUnloadRequestMock.mockResolvedValue({ unload_request: approvedWithConfirmedSchedule() })
    fetchBranchLocationsMock.mockResolvedValue({ data: [], current_page: 1, last_page: 1, total: 0, per_page: 15 })
    searchContactsMock.mockResolvedValue({ data: [], current_page: 1, last_page: 1, total: 0, per_page: 10 })
  })

  test('hides the action without manifest_unloads.create', async () => {
    currentUser = {
      id: 2,
      is_platform_staff: false,
      permissions: ['unload_requests.read'],
      tenant_organization_id: 2,
    }
    render(<UnloadRequestDetailScreen unloadRequestId={12} />)
    await screen.findByText('SOL-1-ABCDEFGH')

    expect(screen.queryByRole('button', { name: 'Generar Manifiesto de Descargue' })).not.toBeInTheDocument()
  })

  test('hides the action for the carrier organization (not the receiving owner)', async () => {
    currentUser = {
      id: 1,
      is_platform_staff: false,
      permissions: ['unload_requests.read', 'manifest_unloads.create'],
      tenant_organization_id: 1,
    }
    render(<UnloadRequestDetailScreen unloadRequestId={12} />)
    await screen.findByText('SOL-1-ABCDEFGH')

    expect(screen.queryByRole('button', { name: 'Generar Manifiesto de Descargue' })).not.toBeInTheDocument()
  })

  test('hides the action when the reception schedule is not CONFIRMED yet', async () => {
    currentUser = {
      id: 2,
      is_platform_staff: false,
      permissions: ['unload_requests.read', 'manifest_unloads.create'],
      tenant_organization_id: 2,
    }
    fetchUnloadRequestMock.mockResolvedValue({
      unload_request: baseUnloadRequest({
        unload_request_status: { id: 3, code: 'APPROVED', name: 'Aprobada', is_final: false },
        active_reception_schedule: null,
      }),
    })
    render(<UnloadRequestDetailScreen unloadRequestId={12} />)
    await screen.findByText('SOL-1-ABCDEFGH')

    expect(screen.queryByRole('button', { name: 'Generar Manifiesto de Descargue' })).not.toBeInTheDocument()
  })

  test('shows the action for the receiving owner once Approved + Confirmed, creates the manifest and redirects', async () => {
    currentUser = {
      id: 2,
      is_platform_staff: false,
      permissions: ['unload_requests.read', 'manifest_unloads.create'],
      tenant_organization_id: 2,
    }
    createManifestUnloadMock.mockResolvedValue({ manifest_unload: { id: 77, manifest_number: 'MUN-2-ABCDEFGH' } })
    render(<UnloadRequestDetailScreen unloadRequestId={12} />)
    await screen.findByText('SOL-1-ABCDEFGH')

    fireEvent.click(screen.getByRole('button', { name: 'Generar Manifiesto de Descargue' }))
    expect(await screen.findByRole('heading', { name: 'Generar Manifiesto de Descargue' })).toBeInTheDocument()
    expect(screen.getByText('Firmante del Receptor', { selector: 'label' })).toHaveAttribute('data-required')
    expect(screen.getByText('Fecha de Descargue', { selector: 'label' })).not.toHaveAttribute('data-required')
    expect(screen.getByText('Observaciones', { selector: 'label' })).not.toHaveAttribute('data-required')
    expect(screen.queryByText(/\(opcional\)/)).not.toBeInTheDocument()

    // Sin seleccionar firmante -- debe mostrar el error de validación local.
    fireEvent.click(screen.getByRole('button', { name: 'Generar Manifiesto' }))
    expect(await screen.findByRole('alert')).toHaveTextContent('Selecciona el firmante del Receptor.')
    expect(createManifestUnloadMock).not.toHaveBeenCalled()

    searchContactsMock.mockResolvedValue({
      data: [{ id: 90, first_name: 'Ana', last_name: 'Restrepo', document_number: 'CC999', email: null, position_title: 'Jefe de Planta' }],
      current_page: 1,
      last_page: 1,
      total: 1,
      per_page: 10,
    })
    fireEvent.change(screen.getByLabelText('Firmante del Receptor'), { target: { value: 'Ana' } })
    fireEvent.click(await screen.findByText(/Ana Restrepo/))

    fireEvent.click(screen.getByRole('button', { name: 'Generar Manifiesto' }))

    await waitFor(() =>
      expect(createManifestUnloadMock).toHaveBeenCalledWith({
        unload_request_id: 12,
        receiver_person_id: 90,
        unload_date: undefined,
        observations: undefined,
      })
    )
    await waitFor(() => expect(pushMock).toHaveBeenCalledWith('/admin/manifest-unloads/77'))
  })

  test('shows the API validation error when creation fails', async () => {
    currentUser = {
      id: 2,
      is_platform_staff: false,
      permissions: ['unload_requests.read', 'manifest_unloads.create'],
      tenant_organization_id: 2,
    }
    searchContactsMock.mockResolvedValue({
      data: [{ id: 90, first_name: 'Ana', last_name: 'Restrepo', document_number: 'CC999', email: null, position_title: null }],
      current_page: 1,
      last_page: 1,
      total: 1,
      per_page: 10,
    })
    createManifestUnloadMock.mockRejectedValue(new Error('Ya existe un manifiesto de descargue activo para esta solicitud.'))
    render(<UnloadRequestDetailScreen unloadRequestId={12} />)
    await screen.findByText('SOL-1-ABCDEFGH')

    fireEvent.click(screen.getByRole('button', { name: 'Generar Manifiesto de Descargue' }))
    fireEvent.change(await screen.findByLabelText('Firmante del Receptor'), { target: { value: 'Ana' } })
    fireEvent.click(await screen.findByText(/Ana Restrepo/))
    fireEvent.click(screen.getByRole('button', { name: 'Generar Manifiesto' }))

    expect(await screen.findByRole('alert')).toHaveTextContent(
      'Ya existe un manifiesto de descargue activo para esta solicitud.'
    )
  })
})
