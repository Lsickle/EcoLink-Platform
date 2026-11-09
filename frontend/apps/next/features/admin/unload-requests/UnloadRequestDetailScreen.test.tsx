import { fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { UnloadRequestDetailScreen } from './UnloadRequestDetailScreen'

const fetchUnloadRequestMock = vi.fn()
const submitUnloadRequestMock = vi.fn()
const approveUnloadRequestMock = vi.fn()
const rejectUnloadRequestMock = vi.fn()
const deleteUnloadRequestMock = vi.fn()
const fetchBranchLocationsMock = vi.fn()
const createManifestUnloadMock = vi.fn()
const fetchReceptionScheduleNotificationsMock = vi.fn().mockResolvedValue({ notifications: [] })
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
    createManifestUnload: (...args: unknown[]) => createManifestUnloadMock(...args),
    fetchReceptionScheduleNotifications: (...args: unknown[]) => fetchReceptionScheduleNotificationsMock(...args),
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

// Spec 010: forma de `present()` (contracts/api.md).
function receptionSchedule(overrides: Partial<Record<string, unknown>> = {}) {
  return {
    id: 200,
    unload_request_id: 12,
    receiving_branch_id: 3,
    status: 'DRAFT',
    scheduled_date: '2026-07-22',
    scheduled_start_at: '2026-07-22T13:00:00Z',
    scheduled_end_at: '2026-07-22T15:00:00Z',
    has_unnotified_changes: false,
    last_notified_at: null,
    last_notified_start_at: null,
    last_notified_end_at: null,
    is_active: true,
    updated_at: '2026-07-21T10:00:00Z',
    unload_request: {
      id: 12,
      request_number: 'SOL-1-ABCDEFGH',
      service_modality: 'COLLECTION',
      estimated_arrival_at: null,
      generator_organization: { id: 1, legal_name: 'Transportes ABC S.A.S.' },
    },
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
    fetchBranchLocationsMock.mockClear()
    fetchReceptionScheduleNotificationsMock.mockClear()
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

    expect(screen.getByText('La cita de recepción se programa cuando la solicitud esté Aprobada.')).toBeInTheDocument()
  })

  // Spec 010 (decisión 1, FR-002): solo la planta receptora programa la cita.
  test('the receiving organization with manage permission can schedule the reception once Approved', async () => {
    currentUser = {
      id: 2,
      is_platform_staff: false,
      permissions: ['unload_requests.read', 'plant_reception_schedules.manage'],
      tenant_organization_id: 2,
    }
    fetchUnloadRequestMock.mockResolvedValue({
      unload_request: baseUnloadRequest({ unload_request_status: { id: 3, code: 'APPROVED', name: 'Aprobada', is_final: true } }),
    })
    render(<UnloadRequestDetailScreen unloadRequestId={12} />)
    await screen.findByText('SOL-1-ABCDEFGH')

    expect(await screen.findByRole('button', { name: 'Programar cita' })).toBeInTheDocument()
  })

  test('the carrier (requesting side) cannot schedule even with manage permission', async () => {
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

    expect(screen.queryByRole('button', { name: 'Programar cita' })).not.toBeInTheDocument()
    expect(screen.getByText('La planta receptora todavía no ha notificado la cita de recepción.')).toBeInTheDocument()
  })

  // Spec 010 (FR-013): el lado que pide ve la cita Programada en solo lectura.
  test('the carrier sees the scheduled reception read-only with the disagreement notice', async () => {
    currentUser = {
      id: 1,
      is_platform_staff: false,
      permissions: ['unload_requests.read', 'plant_reception_schedules.manage'],
      tenant_organization_id: 1,
    }
    fetchUnloadRequestMock.mockResolvedValue({
      unload_request: baseUnloadRequest({
        unload_request_status: { id: 3, code: 'APPROVED', name: 'Aprobada', is_final: true },
        active_reception_schedule: receptionSchedule({ status: 'SCHEDULED', last_notified_at: '2026-07-21T10:00:00Z' }),
      }),
    })
    render(<UnloadRequestDetailScreen unloadRequestId={12} />)
    await screen.findByText('SOL-1-ABCDEFGH')

    expect(screen.getByText(/Si no está de acuerdo, comuníquese directamente con la planta receptora/)).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Notificar agendamiento' })).not.toBeInTheDocument()
    expect(fetchReceptionScheduleNotificationsMock).not.toHaveBeenCalled()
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

  // Spec 010 (decisión 10, FR-024): reemplaza la decisión 14 de la spec 009;
  // el Subgestor de la cadena ve la cita pero ya no la gestiona.
  test('the Subgestor of a two-step request no longer schedules the reception', async () => {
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

    expect(screen.queryByRole('button', { name: 'Programar cita' })).not.toBeInTheDocument()
    expect(screen.getByText('La planta receptora todavía no ha notificado la cita de recepción.')).toBeInTheDocument()
  })

  // Decisión 16 (revisión de seguridad B4): en una solicitud de RECOLECCIÓN, el
  // Generador dueño de la sede de origen ve la cita Programada en solo lectura.
  test('the Generator of a collection request sees the scheduled reception read-only', async () => {
    currentUser = {
      id: 50,
      is_platform_staff: false,
      permissions: ['unload_requests.read', 'plant_reception_schedules.read', 'plant_reception_schedules.manage', 'manifest_unloads.create'],
      tenant_organization_id: 5,
    }
    fetchUnloadRequestMock.mockResolvedValue({
      unload_request: baseUnloadRequest({
        service_modality: 'COLLECTION',
        origin_branch: { id: 2, name: 'Bodega del Generador', organization_id: 5 },
        unload_request_status: { id: 3, code: 'APPROVED', name: 'Aprobada', is_final: false },
        active_reception_schedule: receptionSchedule({ status: 'SCHEDULED', last_notified_at: '2026-07-21T10:00:00Z' }),
      }),
    })
    render(<UnloadRequestDetailScreen unloadRequestId={12} />)
    await screen.findByText('SOL-1-ABCDEFGH')

    const panel = screen.getByTestId('reception-schedule-panel')
    expect(within(panel).getByText(/Si no está de acuerdo, comuníquese directamente con la planta receptora/)).toBeInTheDocument()
    expect(within(panel).queryByRole('button')).not.toBeInTheDocument()
    expect(within(panel).queryByRole('link', { name: 'Abrir en el calendario' })).not.toBeInTheDocument()
    expect(fetchReceptionScheduleNotificationsMock).not.toHaveBeenCalled()
    expect(screen.queryByRole('button', { name: 'Generar Manifiesto de Descargue' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Aprobar' })).not.toBeInTheDocument()
  })

  test('an organization on neither side does not see the reception actions', async () => {
    currentUser = { id: 70, is_platform_staff: false, permissions: ['unload_requests.read', 'plant_reception_schedules.manage'], tenant_organization_id: 77 }
    fetchUnloadRequestMock.mockResolvedValue({
      unload_request: baseUnloadRequest({ unload_request_status: { id: 3, code: 'APPROVED', name: 'Aprobada', is_final: false } }),
    })
    render(<UnloadRequestDetailScreen unloadRequestId={12} />)
    await screen.findByText('SOL-1-ABCDEFGH')

    expect(screen.queryByRole('button', { name: 'Programar cita' })).not.toBeInTheDocument()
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
  // Spec 010 (decisión 11, FR-021): el manifiesto exige una cita Programada.
  const approvedWithConfirmedSchedule = () =>
    baseUnloadRequest({
      unload_request_status: { id: 3, code: 'APPROVED', name: 'Aprobada', is_final: false },
      active_reception_schedule: receptionSchedule({ status: 'SCHEDULED', last_notified_at: '2026-07-20T01:00:00Z' }),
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

  test('hides the action when the reception schedule is still a DRAFT (not SCHEDULED)', async () => {
    currentUser = {
      id: 2,
      is_platform_staff: false,
      permissions: ['unload_requests.read', 'manifest_unloads.create'],
      tenant_organization_id: 2,
    }
    fetchUnloadRequestMock.mockResolvedValue({
      unload_request: baseUnloadRequest({
        unload_request_status: { id: 3, code: 'APPROVED', name: 'Aprobada', is_final: false },
        active_reception_schedule: receptionSchedule({ status: 'DRAFT' }),
      }),
    })
    render(<UnloadRequestDetailScreen unloadRequestId={12} />)
    await screen.findByText('SOL-1-ABCDEFGH')

    expect(screen.queryByRole('button', { name: 'Generar Manifiesto de Descargue' })).not.toBeInTheDocument()
  })

  // Decisión 15: no se inicia el manifiesto con cambios sin notificar.
  test('hides the action and asks to notify first when the schedule has unnotified changes', async () => {
    currentUser = {
      id: 2,
      is_platform_staff: false,
      permissions: ['unload_requests.read', 'manifest_unloads.create'],
      tenant_organization_id: 2,
    }
    fetchUnloadRequestMock.mockResolvedValue({
      unload_request: baseUnloadRequest({
        unload_request_status: { id: 3, code: 'APPROVED', name: 'Aprobada', is_final: false },
        active_reception_schedule: receptionSchedule({ status: 'SCHEDULED', has_unnotified_changes: true }),
      }),
    })
    render(<UnloadRequestDetailScreen unloadRequestId={12} />)
    await screen.findByText('SOL-1-ABCDEFGH')

    expect(screen.queryByRole('button', { name: 'Generar Manifiesto de Descargue' })).not.toBeInTheDocument()
    expect(
      screen.getByText('La cita tiene cambios sin notificar. Notifique el agendamiento antes de iniciar el manifiesto de descargue.')
    ).toBeInTheDocument()
  })

  test('does not show the unnotified-changes notice to the carrier', async () => {
    currentUser = {
      id: 1,
      is_platform_staff: false,
      permissions: ['unload_requests.read', 'manifest_unloads.create'],
      tenant_organization_id: 1,
    }
    fetchUnloadRequestMock.mockResolvedValue({
      unload_request: baseUnloadRequest({
        unload_request_status: { id: 3, code: 'APPROVED', name: 'Aprobada', is_final: false },
        active_reception_schedule: receptionSchedule({ status: 'SCHEDULED', has_unnotified_changes: true }),
      }),
    })
    render(<UnloadRequestDetailScreen unloadRequestId={12} />)
    await screen.findByText('SOL-1-ABCDEFGH')

    expect(screen.queryByText(/Notifique el agendamiento antes de iniciar el manifiesto/)).not.toBeInTheDocument()
  })

  test('shows the action for the receiving owner once Approved + Scheduled, creates the manifest and redirects', async () => {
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

  // Spec 012 (FR-018a, D4, D9, T087): el Generador incluido en una Solicitud
  // de Descargue agrupada ve solo lo suyo (vista armada por el backend).
  describe('vista del Generador incluido (spec 012)', () => {
    function generatorView(overrides: Record<string, unknown> = {}) {
      return {
        id: 300,
        request_number: 'SD-0300',
        is_generator_view: true,
        unload_request_status: { code: 'APPROVED', name: 'Aprobada' },
        service_modality: 'COLLECTION',
        estimated_arrival_at: '2026-11-12T15:30:00Z',
        submitted_at: '2026-11-10T15:00:00Z',
        carrier_organization: { id: 31, legal_name: 'Transportes Andinos' },
        vehicle: { plate_number: 'TSX123', vehicle_type: { id: 2, name: 'Camión' } },
        transport_personnel: { id: 8, person: { full_name: 'Luis Pérez', document_type: 'CC', document_number: '1' } },
        assistant_personnel: null,
        origin_branch: { id: 140, name: 'Sede Calle 80' },
        origin_organization: { id: 77, legal_name: 'Clínica Norte' },
        items: [{ id: 1, line_number: 1, waste: { id: 9, name: 'Biosanitarios', code: 'A4020' }, requested_quantity: 120, unit_of_measure: 'KG', packaging_type: null }],
        active_reception_schedule: { status: 'SCHEDULED', scheduled_date: '2026-11-12', scheduled_start_at: '2026-11-12T15:00:00Z', scheduled_end_at: '2026-11-12T16:00:00Z' },
        receiving_branch: { id: 55, name: 'Planta Mosquera', address: 'Km 3', organization: { id: 31, legal_name: 'Gestor Uno' } },
        ...overrides,
      }
    }

    test('flujo directo: sus residuos, su sede, la planta y la cita; sin acciones', async () => {
      currentUser = { id: 9, is_platform_staff: false, permissions: ['unload_requests.read', 'unload_requests.decide', 'plant_reception_schedules.manage'], tenant_organization_id: 77 }
      fetchUnloadRequestMock.mockResolvedValue({ unload_request: generatorView() })
      render(<UnloadRequestDetailScreen unloadRequestId={300} />)

      expect(await screen.findByText('SD-0300')).toBeInTheDocument()
      expect(screen.getByText('Aprobada')).toBeInTheDocument()
      expect(screen.getByText('Biosanitarios')).toBeInTheDocument()
      expect(screen.getByText('Sede Calle 80')).toBeInTheDocument()
      expect(screen.getByText('Planta Mosquera · Km 3')).toBeInTheDocument()
      expect(screen.getByText('TSX123')).toBeInTheDocument()
      expect(screen.getByText('Luis Pérez')).toBeInTheDocument()
      expect(screen.getByText('12/11/2026, 10:00 – 11:00 (Programada)')).toBeInTheDocument()
      expect(screen.queryByRole('button')).not.toBeInTheDocument()
    })

    test('cadena (D9): sin planta; solo fecha, horario y estado de la recepción', async () => {
      currentUser = { id: 9, is_platform_staff: false, permissions: ['unload_requests.read'], tenant_organization_id: 77 }
      const view = generatorView()
      delete (view as Record<string, unknown>).receiving_branch
      fetchUnloadRequestMock.mockResolvedValue({ unload_request: view })
      render(<UnloadRequestDetailScreen unloadRequestId={300} />)

      await screen.findByText('SD-0300')
      expect(screen.queryByText(/Planta Mosquera/)).not.toBeInTheDocument()
      expect(screen.queryByText('Sede Receptora')).not.toBeInTheDocument()
      expect(screen.getByText('12/11/2026, 10:00 – 11:00 (Programada)')).toBeInTheDocument()
    })

    test('residuos en dos sedes: "Sus sedes" lista todas las sedes de origen distintas de sus líneas', async () => {
      currentUser = { id: 9, is_platform_staff: false, permissions: ['unload_requests.read'], tenant_organization_id: 77 }
      fetchUnloadRequestMock.mockResolvedValue({
        unload_request: generatorView({
          items: [
            { id: 1, line_number: 1, waste: { id: 9, name: 'Biosanitarios', code: 'A4020' }, requested_quantity: 120, unit_of_measure: 'KG', packaging_type: null, origin_branch: { id: 140, name: 'Sede Calle 80' } },
            { id: 2, line_number: 2, waste: { id: 10, name: 'Cortopunzantes', code: 'A4020' }, requested_quantity: 10, unit_of_measure: 'KG', packaging_type: null, origin_branch: { id: 141, name: 'Sede Chapinero' } },
            { id: 3, line_number: 3, waste: { id: 11, name: 'Fármacos', code: 'Y3' }, requested_quantity: 5, unit_of_measure: 'KG', packaging_type: null, origin_branch: { id: 140, name: 'Sede Calle 80' } },
          ],
        }),
      })
      render(<UnloadRequestDetailScreen unloadRequestId={300} />)

      await screen.findByText('SD-0300')
      expect(screen.getByText('Sus sedes')).toBeInTheDocument()
      expect(screen.getByText('Sede Calle 80, Sede Chapinero')).toBeInTheDocument()
    })

    test('líneas sin sede propia: cae a la sede de la cabecera', async () => {
      currentUser = { id: 9, is_platform_staff: false, permissions: ['unload_requests.read'], tenant_organization_id: 77 }
      fetchUnloadRequestMock.mockResolvedValue({ unload_request: generatorView() })
      render(<UnloadRequestDetailScreen unloadRequestId={300} />)
      await screen.findByText('SD-0300')
      expect(screen.getByText('Su sede')).toBeInTheDocument()
      expect(screen.getByText('Sede Calle 80')).toBeInTheDocument()
    })

    test('sin cita vigente lo dice', async () => {
      currentUser = { id: 9, is_platform_staff: false, permissions: ['unload_requests.read'], tenant_organization_id: 77 }
      fetchUnloadRequestMock.mockResolvedValue({ unload_request: generatorView({ active_reception_schedule: null }) })
      render(<UnloadRequestDetailScreen unloadRequestId={300} />)
      expect(await screen.findByText('La planta aún no ha agendado la recepción.')).toBeInTheDocument()
    })
  })

  // Spec 012: la UR agrupada de un recorrido no tiene `origin_branch_id` en la
  // cabecera (cada línea trae su sede y su Generador).
  describe('UR creada desde un recorrido (spec 012)', () => {
    const routeFields = {
      transport_route_id: 70,
      transport_route: { id: 70, route_code: 'RUTA-31-AB12CD34', departure_at: '2026-11-12T12:00:00Z' },
      transport_schedule_id: null,
      transport_schedule: null,
      origin_branch_id: null,
      origin_branch: null,
    }

    test('Sede de Origen: "Varias sedes del recorrido" si las líneas no traen la sede', async () => {
      fetchUnloadRequestMock.mockResolvedValue({ unload_request: baseUnloadRequest(routeFields) })
      render(<UnloadRequestDetailScreen unloadRequestId={12} />)
      await screen.findByText('SOL-1-ABCDEFGH')

      const field = screen.getByText('Sede de Origen').parentElement!
      expect(within(field).getByText('Varias sedes del recorrido')).toBeInTheDocument()
      expect(screen.queryByRole('columnheader', { name: 'Sede de Origen' })).not.toBeInTheDocument()
    })

    test('Sede de Origen: "Varias sedes (ver líneas)" y la sede en cada línea si el detalle la trae', async () => {
      const item = baseUnloadRequest().items[0]!
      fetchUnloadRequestMock.mockResolvedValue({
        unload_request: baseUnloadRequest({
          ...routeFields,
          items: [
            { ...item, origin_branch_id: 140, origin_branch: { id: 140, name: 'Sede Calle 80', organization_id: 77 } },
            { ...item, id: 101, line_number: 2, origin_branch_id: 150, origin_branch: { id: 150, name: 'Sede Sur', organization_id: 80 } },
          ],
        }),
      })
      render(<UnloadRequestDetailScreen unloadRequestId={12} />)
      await screen.findByText('SOL-1-ABCDEFGH')

      expect(within(screen.getByText('Sede de Origen', { selector: 'span' }).parentElement!).getByText('Varias sedes (ver líneas)')).toBeInTheDocument()
      expect(screen.getByRole('columnheader', { name: 'Sede de Origen' })).toBeInTheDocument()
      expect(screen.getByText('Sede Calle 80')).toBeInTheDocument()
      expect(screen.getByText('Sede Sur')).toBeInTheDocument()
    })

    test('panel de la cita: Generador "Varios generadores del recorrido" y sin receiving_branch_id', async () => {
      currentUser = { id: 1, is_platform_staff: false, permissions: ['unload_requests.read', 'plant_reception_schedules.read'], tenant_organization_id: 1 }
      const schedule = receptionSchedule({
        status: 'SCHEDULED',
        last_notified_at: '2026-07-21T10:00:00Z',
        unload_request: { id: 12, request_number: 'SOL-1-ABCDEFGH', service_modality: 'COLLECTION', estimated_arrival_at: null, generator_organization: null },
      })
      delete (schedule as Record<string, unknown>).receiving_branch_id
      fetchUnloadRequestMock.mockResolvedValue({
        unload_request: baseUnloadRequest({
          ...routeFields,
          unload_request_status: { id: 3, code: 'APPROVED', name: 'Aprobada', is_final: false },
          active_reception_schedule: schedule,
        }),
      })
      render(<UnloadRequestDetailScreen unloadRequestId={12} />)
      await screen.findByText('SOL-1-ABCDEFGH')

      const panel = screen.getByTestId('reception-schedule-panel')
      expect(within(panel).getByText('Varios generadores del recorrido')).toBeInTheDocument()
      expect(within(panel).getByTestId('reception-slot')).not.toHaveTextContent('—')
    })
  })

  test('el estado Cancelada se muestra con su etiqueta (spec 012, D5)', async () => {
    currentUser = { id: 1, is_platform_staff: false, permissions: ['unload_requests.read'], tenant_organization_id: 1 }
    fetchUnloadRequestMock.mockResolvedValue({
      unload_request: baseUnloadRequest({ unload_request_status: { id: 9, code: 'CANCELLED', name: 'Cancelada' } }),
    })
    render(<UnloadRequestDetailScreen unloadRequestId={1} />)
    const badge = await screen.findByText('Cancelada')
    expect(badge.closest('[data-slot="badge"]') ?? badge).toBeInTheDocument()
  })
})
