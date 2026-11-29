import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { ServiceRequestDetailScreen } from './ServiceRequestDetailScreen'

const fetchServiceRequestMock = vi.fn()
const submitServiceRequestMock = vi.fn()
const reopenServiceRequestMock = vi.fn()
const cancelServiceRequestMock = vi.fn()
const fetchCancellationReasonsMock = vi.fn()
const approveServiceRequestMock = vi.fn()
const rejectServiceRequestMock = vi.fn()
const downloadManifestLoadPdfMock = vi.fn()
const fetchManifestLoadMock = vi.fn()
const correctWasteQuantityMock = vi.fn()

vi.mock('app/features/admin/receivedLotsApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/receivedLotsApi')>()
  return { ...actual, correctWasteQuantity: (...args: unknown[]) => correctWasteQuantityMock(...args) }
})

vi.mock('app/features/admin/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/api')>()
  return {
    ...actual,
    fetchServiceRequest: (...args: unknown[]) => fetchServiceRequestMock(...args),
    submitServiceRequest: (...args: unknown[]) => submitServiceRequestMock(...args),
    reopenServiceRequest: (...args: unknown[]) => reopenServiceRequestMock(...args),
    cancelServiceRequest: (...args: unknown[]) => cancelServiceRequestMock(...args),
    fetchCancellationReasons: (...args: unknown[]) => fetchCancellationReasonsMock(...args),
    approveServiceRequest: (...args: unknown[]) => approveServiceRequestMock(...args),
    rejectServiceRequest: (...args: unknown[]) => rejectServiceRequestMock(...args),
    downloadManifestLoadPdf: (...args: unknown[]) => downloadManifestLoadPdfMock(...args),
    fetchManifestLoad: (...args: unknown[]) => fetchManifestLoadMock(...args),
  }
})

let currentUser: { id: number; is_platform_staff: boolean; permissions: string[]; tenant_organization_id: number } | null = null

vi.mock('app/provider/auth', () => ({
  useAuth: () => ({ user: currentUser, isLoading: false, refresh: vi.fn(), logout: vi.fn() }),
  useRequireAuth: () => ({ isAuthorized: true, user: currentUser, isLoading: false }),
}))

const DRAFT_STATUS = {
  id: 1,
  code: 'DRAFT',
  name: 'Borrador',
  sequence_order: 1,
  is_initial_status: true,
  is_terminal_status: false,
  is_system_status: true,
  blocks_editing: false,
}

function baseServiceRequest(overrides: Partial<Record<string, unknown>> = {}) {
  return {
    id: 7,
    uuid: 'sr-7',
    organization_id: 1,
    branch_id: 3,
    request_code: 'SR-1-ABCDEFGH',
    service_status_id: 1,
    requested_at: '2026-07-01T00:00:00Z',
    requested_collection_date: '2026-08-01',
    estimated_ready_date: null,
    scheduled_collection_date: null,
    estimated_total_weight: '850.00',
    estimated_total_volume: null,
    measurement_unit_id: null,
    packaging_type: null,
    requires_lift_platform: false,
    requires_audit: false,
    requires_photo_record: false,
    requires_container_return: false,
    estimated_height: null,
    estimated_width: null,
    estimated_length: null,
    observations: 'Coordinar con el jefe de bodega.',
    request_source: 'PORTAL',
    priority: 'HIGH',
    requested_by: null,
    cancellation_reason_id: null,
    cancellation_details: null,
    cancelled_by: null,
    cancelled_at: null,
    is_active: true,
    metadata: null,
    created_at: '2026-07-01T00:00:00Z',
    updated_at: '2026-07-01T00:00:00Z',
    organization: { id: 1, legal_name: 'Hospital San José' },
    counterparty_organization_id: 5,
    gestor_organization_id: 5,
    counterparty_organization: { id: 5, legal_name: 'EcoGestor SAS' },
    gestor_organization: { id: 5, legal_name: 'EcoGestor SAS' },
    branch: { id: 3, name: 'Sede Principal' },
    service_status: DRAFT_STATUS,
    cancellation_reason: null,
    measurement_unit: null,
    // Spec 011
    is_exclusive_service: false,
    rejection_reason: null,
    intermediary_decided_at: null,
    intermediary_decided_by_user: null,
    decided_at: null,
    decided_by_user: null,
    pending_decider_organization_id: null,
    requires_intermediary_approval: false,
    rejected_step: null,
    items: [
      {
        id: 40,
        uuid: 'sri-40',
        service_request_id: 7,
        item_sequence: 1,
        waste_id: 20,
        waste_treatment_approval_id: 100,
        waste_name_snapshot: 'Aceite Lubricante Usado',
        waste_code_snapshot: 'RSI-001',
        treatment_snapshot: 'Coprocesamiento',
        estimated_quantity: '850.00',
        actual_quantity: null,
        estimated_weight: null,
        actual_weight: null,
        measurement_unit_id: 1,
        packaging_type: 'Tambor',
        physical_state_id: null,
        is_stackable: false,
        requires_forklift: false,
        requires_isolation: false,
        height: null,
        width: null,
        length: null,
        calculated_volume: null,
        item_status_id: 1,
        observations: null,
        is_active: true,
        metadata: null,
        created_at: '',
        updated_at: '',
        waste: { id: 20, name: 'Aceite Lubricante Usado', code: 'RSI-001', organization_id: 1 },
        waste_treatment_approval: {
          id: 100,
          organization: { id: 2, legal_name: 'EcoGestor SAS' },
          branch_treatment: { id: 10, treatment: { id: 3, name: 'Coprocesamiento' } },
        },
        item_status: { id: 1, code: 'PENDING', name: 'Pendiente' },
        measurement_unit: { id: 1, uuid: 'mu-1', code: 'KG', name: 'Kilogramo', is_system: true, is_active: true, created_at: '', updated_at: '' },
        physical_state: null,
      },
    ],
    ...overrides,
  }
}

describe('ServiceRequestDetailScreen', () => {
  beforeEach(() => {
    submitServiceRequestMock.mockResolvedValue({ service_request: { id: 7 } })
    cancelServiceRequestMock.mockResolvedValue({ service_request: { id: 7 } })
    fetchCancellationReasonsMock.mockResolvedValue({
      data: [
        { id: 1, code: 'NO_LONGER_NEEDED', name: 'Ya no se necesita el servicio', is_other: false, is_system: true, is_active: true },
        { id: 2, code: 'OTHER', name: 'Otra razón', is_other: true, is_system: true, is_active: true },
      ],
    })
    approveServiceRequestMock.mockResolvedValue({ service_request: { id: 7 } })
    rejectServiceRequestMock.mockResolvedValue({ service_request: { id: 7 } })
  })

  afterEach(() => {
    vi.clearAllMocks()
  })

  test('the owning Generador sees the full item and header actions (Enviar/Cancelar) in DRAFT', async () => {
    currentUser = { id: 1, is_platform_staff: false, permissions: ['service_requests.update', 'service_requests.cancel'], tenant_organization_id: 1 }
    fetchServiceRequestMock.mockResolvedValue({ service_request: baseServiceRequest() })

    render(<ServiceRequestDetailScreen serviceRequestId={7} />)

    await screen.findByText('SR-1-ABCDEFGH')
    expect(screen.getByText('Aceite Lubricante Usado')).toBeInTheDocument()
    expect(screen.getByText('Coprocesamiento')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Enviar Solicitud' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Cancelar Solicitud' })).toBeInTheDocument()
  })

  // Spec 014 (T058, US5, FR-035, FR-036, contracts §3).
  test('el residuo agregado en el punto lleva su marca, quién y cuándo; el retirado, su motivo', async () => {
    currentUser = { id: 1, is_platform_staff: false, permissions: [], tenant_organization_id: 1 }
    const base = baseServiceRequest()
    const item = (base.items as Array<Record<string, unknown>>)[0]!
    fetchServiceRequestMock.mockResolvedValue({
      service_request: baseServiceRequest({
        items: [
          { ...item, added_on_site: null, withdrawn: null },
          { ...item, id: 41, item_sequence: 2, waste_name_snapshot: 'Baterías', added_on_site: { at: '2026-11-12T15:30:00Z', by: { name: 'Logística Uno' } }, withdrawn: null },
          {
            ...item,
            id: 42,
            item_sequence: 3,
            waste_name_snapshot: 'Tóner',
            added_on_site: { at: '2026-11-12T15:31:00Z', by: { name: 'Logística Uno' } },
            withdrawn: { at: '2026-11-12T15:40:00Z', reason: 'Agregado por error.' },
          },
        ],
      }),
    })
    render(<ServiceRequestDetailScreen serviceRequestId={7} />)
    const added = (await screen.findByText('Baterías')).closest('tr') as HTMLElement
    expect(within(added).getByText('Incluido en sitio a solicitud del Generador')).toBeInTheDocument()
    expect(within(added).getByText('Agregado por Logística Uno el 12/11/2026, 10:30')).toBeInTheDocument()
    const withdrawn = screen.getByText('Tóner').closest('tr') as HTMLElement
    expect(within(withdrawn).getByText('Retirado')).toBeInTheDocument()
    expect(within(withdrawn).getByText('Retirado el 12/11/2026, 10:40. Motivo: Agregado por error.')).toBeInTheDocument()
    const original = screen.getByText('Aceite Lubricante Usado').closest('tr') as HTMLElement
    expect(within(original).queryByText('Incluido en sitio a solicitud del Generador')).not.toBeInTheDocument()
  })

  test('clicking "Cancelar Solicitud" loads the real motives catalog and confirms with the selected reason', async () => {
    currentUser = { id: 1, is_platform_staff: false, permissions: ['service_requests.update', 'service_requests.cancel'], tenant_organization_id: 1 }
    fetchServiceRequestMock.mockResolvedValue({ service_request: baseServiceRequest() })

    render(<ServiceRequestDetailScreen serviceRequestId={7} />)
    await screen.findByText('SR-1-ABCDEFGH')

    fireEvent.click(screen.getByRole('button', { name: 'Cancelar Solicitud' }))

    await vi.waitFor(() => expect(fetchCancellationReasonsMock).toHaveBeenCalledWith({ activeOnly: true }))
    const confirmButton = await screen.findByRole('button', { name: 'Confirmar Cancelación' })
    expect(confirmButton).toBeDisabled()

    await act(async () => {
      fireEvent.click(screen.getByLabelText('Motivo de Cancelación'))
    })
    const reasonOption = await screen.findByRole('option', { name: 'Ya no se necesita el servicio' })
    await act(async () => {
      fireEvent.pointerDown(reasonOption)
      fireEvent.click(reasonOption)
    })

    expect(confirmButton).toBeEnabled()
    fireEvent.click(confirmButton)

    await vi.waitFor(() =>
      expect(cancelServiceRequestMock).toHaveBeenCalledWith(7, { cancellation_reason_id: 1, cancellation_details: undefined })
    )
  })

  test('selecting the "Otra razón" motive requires cancellation details before confirming', async () => {
    currentUser = { id: 1, is_platform_staff: false, permissions: ['service_requests.update', 'service_requests.cancel'], tenant_organization_id: 1 }
    fetchServiceRequestMock.mockResolvedValue({ service_request: baseServiceRequest() })

    render(<ServiceRequestDetailScreen serviceRequestId={7} />)
    await screen.findByText('SR-1-ABCDEFGH')

    fireEvent.click(screen.getByRole('button', { name: 'Cancelar Solicitud' }))
    const confirmButton = await screen.findByRole('button', { name: 'Confirmar Cancelación' })

    await act(async () => {
      fireEvent.click(screen.getByLabelText('Motivo de Cancelación'))
    })
    // `*` dinámico: el detalle solo es obligatorio con el motivo "Otra razón".
    expect(screen.getByText('Motivo de Cancelación', { selector: 'label' })).toHaveAttribute('data-required')
    expect(screen.getByText('Detalle de la cancelación', { selector: 'label' })).not.toHaveAttribute('data-required')
    expect(screen.getByLabelText(/Detalle de la cancelación/)).toHaveAttribute('aria-required', 'false')
    expect(screen.queryByText(/\(opcional\)/)).not.toBeInTheDocument()

    const otherOption = await screen.findByRole('option', { name: 'Otra razón' })
    await act(async () => {
      fireEvent.pointerDown(otherOption)
      fireEvent.click(otherOption)
    })

    expect(confirmButton).toBeDisabled()
    expect(screen.getByText('Detalle de la cancelación', { selector: 'label' })).toHaveAttribute('data-required')
    expect(screen.getByLabelText(/Detalle de la cancelación/)).toHaveAttribute('aria-required', 'true')

    fireEvent.change(screen.getByLabelText(/Detalle de la cancelación/), { target: { value: 'Cambio de proveedor.' } })
    expect(confirmButton).toBeEnabled()

    fireEvent.click(confirmButton)
    await vi.waitFor(() =>
      expect(cancelServiceRequestMock).toHaveBeenCalledWith(7, {
        cancellation_reason_id: 2,
        cancellation_details: 'Cambio de proveedor.',
      })
    )
  })

  test('clicking "Enviar Solicitud" calls submitServiceRequest and reloads', async () => {
    currentUser = { id: 1, is_platform_staff: false, permissions: ['service_requests.update'], tenant_organization_id: 1 }
    fetchServiceRequestMock.mockResolvedValue({ service_request: baseServiceRequest() })

    render(<ServiceRequestDetailScreen serviceRequestId={7} />)
    await screen.findByText('SR-1-ABCDEFGH')

    fireEvent.click(screen.getByRole('button', { name: 'Enviar Solicitud' }))

    await vi.waitFor(() => expect(submitServiceRequestMock).toHaveBeenCalledWith(7))
    await vi.waitFor(() => expect(fetchServiceRequestMock).toHaveBeenCalledTimes(2))
  })

  // ---------------------------------------------------------------------
  // Spec 011 (US5, FR-024/FR-025): decisión sobre la solicitud completa.
  // ---------------------------------------------------------------------
  describe('decisión de la Solicitud de Cargue (spec 011)', () => {
    const status = (code: string, name: string, is_terminal_status = false) => ({
      ...DRAFT_STATUS,
      code,
      name,
      is_initial_status: false,
      is_terminal_status,
    })

    // Vía directa: el destinatario (5) es el Gestor.
    const pendingDirect = (overrides: Partial<Record<string, unknown>> = {}) =>
      baseServiceRequest({
        service_status: status('UNDER_REVIEW', 'En revisión'),
        pending_decider_organization_id: 5,
        ...overrides,
      })

    // Cadena: el destinatario (4) es un Subgestor y el Gestor (5) trata.
    const chain = (overrides: Partial<Record<string, unknown>> = {}) =>
      baseServiceRequest({
        counterparty_organization_id: 4,
        counterparty_organization: { id: 4, legal_name: 'Logística Verde SAS' },
        gestor_organization_id: 5,
        gestor_organization: { id: 5, legal_name: 'Gestor Externo SAS' },
        requires_intermediary_approval: true,
        ...overrides,
      })

    test('banner "Pendiente del Subgestor" en el primer paso de la cadena', async () => {
      currentUser = { id: 4, is_platform_staff: false, permissions: [], tenant_organization_id: 4 }
      fetchServiceRequestMock.mockResolvedValue({
        service_request: chain({ service_status: status('UNDER_REVIEW', 'En revisión'), pending_decider_organization_id: 4 }),
      })

      render(<ServiceRequestDetailScreen serviceRequestId={7} />)

      expect(await screen.findByText('Pendiente del Subgestor')).toBeInTheDocument()
    })

    test('banner "Pendiente del Gestor" en la vía directa', async () => {
      currentUser = { id: 5, is_platform_staff: false, permissions: [], tenant_organization_id: 5 }
      fetchServiceRequestMock.mockResolvedValue({ service_request: pendingDirect() })

      render(<ServiceRequestDetailScreen serviceRequestId={7} />)

      expect(await screen.findByText('Pendiente del Gestor')).toBeInTheDocument()
    })

    test('banner "Pendiente de la aprobación final del Gestor" y quién aprobó el primer paso', async () => {
      currentUser = { id: 4, is_platform_staff: false, permissions: [], tenant_organization_id: 4 }
      fetchServiceRequestMock.mockResolvedValue({
        service_request: chain({
          service_status: status('INTERMEDIARY_APPROVED', 'Aprobada por el Subgestor'),
          pending_decider_organization_id: 5,
          intermediary_decided_at: '2026-11-08T15:00:00Z',
          intermediary_decided_by_user: { id: 7, username: 'ana.ruiz' },
        }),
      })

      render(<ServiceRequestDetailScreen serviceRequestId={7} />)

      expect(await screen.findByText('Pendiente de la aprobación final del Gestor')).toBeInTheDocument()
      expect(screen.getByText('Aprobación del Subgestor')).toBeInTheDocument()
      expect(screen.getByText(/ana\.ruiz/)).toBeInTheDocument()
    })

    test('banner "Aprobada" con quién dio la aprobación final', async () => {
      currentUser = { id: 5, is_platform_staff: false, permissions: [], tenant_organization_id: 5 }
      fetchServiceRequestMock.mockResolvedValue({
        service_request: pendingDirect({
          service_status: status('APPROVED', 'Aprobada'),
          pending_decider_organization_id: null,
          decided_at: '2026-11-08T16:00:00Z',
          decided_by_user: { id: 8, username: 'luis.gestor' },
        }),
      })

      render(<ServiceRequestDetailScreen serviceRequestId={7} />)

      expect(await screen.findByText('Aprobada', { selector: '[data-slot="decision-step"]' })).toBeInTheDocument()
      expect(screen.getByText('Aprobación final')).toBeInTheDocument()
      expect(screen.getByText(/luis\.gestor/)).toBeInTheDocument()
    })

    test('banner "Rechazada" con el motivo y el paso en que se rechazó', async () => {
      currentUser = { id: 4, is_platform_staff: false, permissions: [], tenant_organization_id: 4 }
      fetchServiceRequestMock.mockResolvedValue({
        service_request: chain({
          service_status: status('REJECTED', 'Rechazada', true),
          rejection_reason: 'Las cantidades no corresponden a lo acordado.',
          rejected_step: 'INTERMEDIARY',
          decided_at: '2026-11-08T16:00:00Z',
          decided_by_user: { id: 9, username: 'sub.user' },
        }),
      })

      render(<ServiceRequestDetailScreen serviceRequestId={7} />)

      expect(await screen.findByText('Rechazada por el Subgestor')).toBeInTheDocument()
      expect(screen.getByText('Las cantidades no corresponden a lo acordado.')).toBeInTheDocument()
      expect(screen.getByText(/sub\.user/)).toBeInTheDocument()
    })

    test('rechazo en el paso final de la cadena se atribuye al Gestor', async () => {
      currentUser = { id: 4, is_platform_staff: false, permissions: [], tenant_organization_id: 4 }
      fetchServiceRequestMock.mockResolvedValue({
        service_request: chain({
          service_status: status('REJECTED', 'Rechazada', true),
          rejection_reason: 'No hay capacidad.',
          rejected_step: 'FINAL',
          intermediary_decided_at: '2026-11-08T15:00:00Z',
          intermediary_decided_by_user: { id: 7, username: 'ana.ruiz' },
          decided_at: '2026-11-08T16:00:00Z',
          decided_by_user: null,
        }),
      })

      render(<ServiceRequestDetailScreen serviceRequestId={7} />)

      expect(await screen.findByText('Rechazada por el Gestor')).toBeInTheDocument()
      expect(screen.getByText('Rechazo')).toBeInTheDocument()
    })

    // Decisión del usuario (2026-11-09): el Generador no ve los pasos de la
    // cadena -- solo "En revisión" y, al final, la decisión con su motivo.
    describe('vista del Generador', () => {
      test('ve "En revisión", sin el paso del Subgestor ni del Gestor', async () => {
        currentUser = { id: 1, is_platform_staff: false, permissions: [], tenant_organization_id: 1 }
        fetchServiceRequestMock.mockResolvedValue({
          service_request: chain({
            service_status: status('UNDER_REVIEW', 'En revisión'),
            pending_decider_organization_id: 4,
            requires_intermediary_approval: false,
          }),
        })

        render(<ServiceRequestDetailScreen serviceRequestId={7} />)

        expect(await screen.findByText('En revisión', { selector: '[data-slot="decision-step"]' })).toBeInTheDocument()
        expect(screen.queryByText(/Pendiente del/)).not.toBeInTheDocument()
      })

      test('aunque llegara INTERMEDIARY_APPROVED, ve "En revisión" y no la aprobación del Subgestor', async () => {
        currentUser = { id: 1, is_platform_staff: false, permissions: [], tenant_organization_id: 1 }
        fetchServiceRequestMock.mockResolvedValue({
          service_request: chain({
            service_status: status('INTERMEDIARY_APPROVED', 'Aprobada por el Subgestor'),
            intermediary_decided_at: '2026-11-08T15:00:00Z',
            intermediary_decided_by_user: { id: 7, username: 'ana.ruiz' },
          }),
        })

        render(<ServiceRequestDetailScreen serviceRequestId={7} />)

        expect(await screen.findByText('En revisión', { selector: '[data-slot="decision-step"]' })).toBeInTheDocument()
        expect(screen.queryByText('Aprobación del Subgestor')).not.toBeInTheDocument()
        expect(screen.queryByText(/ana\.ruiz/)).not.toBeInTheDocument()
      })

      test('rechazada: ve "Rechazada" y el motivo, sin el paso', async () => {
        currentUser = { id: 1, is_platform_staff: false, permissions: [], tenant_organization_id: 1 }
        fetchServiceRequestMock.mockResolvedValue({
          service_request: chain({
            service_status: status('REJECTED', 'Rechazada', true),
            rejection_reason: 'No hay capacidad.',
            rejected_step: 'FINAL',
            decided_at: '2026-11-08T16:00:00Z',
            decided_by_user: null,
          }),
        })

        render(<ServiceRequestDetailScreen serviceRequestId={7} />)

        expect(await screen.findByText('Rechazada', { selector: '[data-slot="decision-step"]' })).toBeInTheDocument()
        expect(screen.getByText('No hay capacidad.')).toBeInTheDocument()
        expect(screen.queryByText(/Rechazada por el/)).not.toBeInTheDocument()
      })
    })

    test('quien decide ve "Aprobar solicitud"/"Rechazar solicitud"; no hay acciones por ítem', async () => {
      currentUser = { id: 2, is_platform_staff: false, permissions: ['service_requests.evaluate'], tenant_organization_id: 5 }
      fetchServiceRequestMock.mockResolvedValue({ service_request: pendingDirect() })

      render(<ServiceRequestDetailScreen serviceRequestId={7} />)
      await screen.findByText('SR-1-ABCDEFGH')

      expect(screen.getByRole('button', { name: 'Aprobar solicitud' })).toBeInTheDocument()
      expect(screen.getByRole('button', { name: 'Rechazar solicitud' })).toBeInTheDocument()
      expect(screen.queryByRole('button', { name: 'Aprobar' })).not.toBeInTheDocument()
      expect(screen.queryByRole('button', { name: 'Rechazar' })).not.toBeInTheDocument()
      expect(screen.queryByRole('columnheader', { name: 'Acciones' })).not.toBeInTheDocument()
      expect(screen.queryByRole('button', { name: 'Enviar Solicitud' })).not.toBeInTheDocument()
    })

    test('no ve el panel una organización a la que no le toca el paso', async () => {
      // El Gestor (5) en el primer paso de la cadena: decide el Subgestor (4).
      currentUser = { id: 2, is_platform_staff: false, permissions: ['service_requests.evaluate'], tenant_organization_id: 5 }
      fetchServiceRequestMock.mockResolvedValue({
        service_request: chain({ service_status: status('UNDER_REVIEW', 'En revisión'), pending_decider_organization_id: 4 }),
      })

      render(<ServiceRequestDetailScreen serviceRequestId={7} />)
      await screen.findByText('SR-1-ABCDEFGH')

      expect(screen.queryByRole('button', { name: 'Aprobar solicitud' })).not.toBeInTheDocument()
    })

    test('no ve el panel sin el permiso service_requests.evaluate', async () => {
      currentUser = { id: 2, is_platform_staff: false, permissions: ['service_requests.read'], tenant_organization_id: 5 }
      fetchServiceRequestMock.mockResolvedValue({ service_request: pendingDirect() })

      render(<ServiceRequestDetailScreen serviceRequestId={7} />)
      await screen.findByText('SR-1-ABCDEFGH')

      expect(screen.queryByRole('button', { name: 'Aprobar solicitud' })).not.toBeInTheDocument()
    })

    test('no se puede decidir un Borrador', async () => {
      currentUser = { id: 2, is_platform_staff: false, permissions: ['service_requests.evaluate'], tenant_organization_id: 5 }
      fetchServiceRequestMock.mockResolvedValue({ service_request: baseServiceRequest({ pending_decider_organization_id: 5 }) })

      render(<ServiceRequestDetailScreen serviceRequestId={7} />)
      await screen.findByText('SR-1-ABCDEFGH')

      expect(screen.queryByRole('button', { name: 'Aprobar solicitud' })).not.toBeInTheDocument()
    })

    test('"Aprobar solicitud" manda el estado visto y recarga', async () => {
      currentUser = { id: 2, is_platform_staff: false, permissions: ['service_requests.evaluate'], tenant_organization_id: 5 }
      fetchServiceRequestMock.mockResolvedValue({ service_request: pendingDirect() })

      render(<ServiceRequestDetailScreen serviceRequestId={7} />)
      fireEvent.click(await screen.findByRole('button', { name: 'Aprobar solicitud' }))

      await vi.waitFor(() => expect(approveServiceRequestMock).toHaveBeenCalledWith(7, { expectedStatus: 'UNDER_REVIEW' }))
      await vi.waitFor(() => expect(fetchServiceRequestMock).toHaveBeenCalledTimes(2))
    })

    test('rechazar exige motivo antes de confirmar', async () => {
      currentUser = { id: 2, is_platform_staff: false, permissions: ['service_requests.evaluate'], tenant_organization_id: 5 }
      fetchServiceRequestMock.mockResolvedValue({ service_request: pendingDirect() })

      render(<ServiceRequestDetailScreen serviceRequestId={7} />)
      fireEvent.click(await screen.findByRole('button', { name: 'Rechazar solicitud' }))

      const confirmButton = await screen.findByRole('button', { name: 'Confirmar rechazo' })
      expect(confirmButton).toBeDisabled()
      expect(screen.getByText('Motivo del rechazo', { selector: 'label' })).toHaveAttribute('data-required')

      fireEvent.change(screen.getByLabelText(/Motivo del rechazo/), { target: { value: 'No cumple con el empaque requerido.' } })
      expect(confirmButton).toBeEnabled()
      fireEvent.click(confirmButton)

      await vi.waitFor(() =>
        expect(rejectServiceRequestMock).toHaveBeenCalledWith(7, {
          expectedStatus: 'UNDER_REVIEW',
          reason: 'No cumple con el empaque requerido.',
        })
      )
    })

    test('ante un 409 avisa que la solicitud cambió y recarga', async () => {
      const { ConflictError } = await import('app/features/admin/api')
      currentUser = { id: 2, is_platform_staff: false, permissions: ['service_requests.evaluate'], tenant_organization_id: 5 }
      fetchServiceRequestMock.mockResolvedValue({ service_request: pendingDirect() })
      approveServiceRequestMock.mockRejectedValue(new ConflictError('La solicitud ya fue decidida.'))

      render(<ServiceRequestDetailScreen serviceRequestId={7} />)
      fireEvent.click(await screen.findByRole('button', { name: 'Aprobar solicitud' }))

      expect(await screen.findByText(/La solicitud cambió mientras la revisabas/)).toBeInTheDocument()
      await vi.waitFor(() => expect(fetchServiceRequestMock).toHaveBeenCalledTimes(2))
    })

    test('muestra la insignia de servicio exclusivo', async () => {
      currentUser = { id: 1, is_platform_staff: false, permissions: [], tenant_organization_id: 1 }
      fetchServiceRequestMock.mockResolvedValue({ service_request: baseServiceRequest({ is_exclusive_service: true }) })

      render(<ServiceRequestDetailScreen serviceRequestId={7} />)

      expect(await screen.findByText('Servicio exclusivo')).toBeInTheDocument()
    })
  })

  test('renders reduced items (other Gestor) with the "other_items_count" badge, without leaking their data', async () => {
    currentUser = { id: 2, is_platform_staff: false, permissions: [], tenant_organization_id: 2 }
    fetchServiceRequestMock.mockResolvedValue({
      service_request: baseServiceRequest({
        items: [
          { id: 40, item_sequence: 1 },
          {
            id: 41,
            uuid: 'sri-41',
            service_request_id: 7,
            item_sequence: 2,
            waste_id: 21,
            waste_treatment_approval_id: 101,
            waste_name_snapshot: 'Envases Contaminados',
            waste_code_snapshot: 'RSI-003',
            treatment_snapshot: 'Reciclaje',
            estimated_quantity: '100.00',
            actual_quantity: null,
            estimated_weight: null,
            actual_weight: null,
            measurement_unit_id: 1,
            packaging_type: null,
            physical_state_id: null,
            is_stackable: false,
            requires_forklift: false,
            requires_isolation: false,
            height: null,
            width: null,
            length: null,
            calculated_volume: null,
            item_status_id: 1,
            observations: null,
            is_active: true,
            metadata: null,
            created_at: '',
            updated_at: '',
            waste: { id: 21, name: 'Envases Contaminados', code: 'RSI-003', organization_id: 1 },
            waste_treatment_approval: {
              id: 101,
              organization: { id: 2, legal_name: 'EcoGestor SAS' },
              branch_treatment: { id: 11, treatment: { id: 5, name: 'Reciclaje' } },
            },
            item_status: { id: 1, code: 'PENDING', name: 'Pendiente' },
            measurement_unit: { id: 1, uuid: 'mu-1', code: 'KG', name: 'Kilogramo', is_system: true, is_active: true, created_at: '', updated_at: '' },
            physical_state: null,
          },
        ],
        other_items_count: 1,
      }),
    })

    render(<ServiceRequestDetailScreen serviceRequestId={7} />)
    await screen.findByText('SR-1-ABCDEFGH')

    expect(screen.getByText('+1 ítem(s) de otros Gestores')).toBeInTheDocument()
    expect(screen.getByText('Ítem de otro Gestor -- sin acceso al detalle.')).toBeInTheDocument()
    expect(screen.getByText('Envases Contaminados')).toBeInTheDocument()
  })

  // ---------------------------------------------------------------------
  // Destinatario (2026-08-18/19): a quién va dirigida, y quién puede evaluar.
  // ---------------------------------------------------------------------
  describe('destinatario', () => {
    test('muestra el destinatario de la solicitud', async () => {
      fetchServiceRequestMock.mockResolvedValue({ service_request: baseServiceRequest() })

      render(<ServiceRequestDetailScreen serviceRequestId={7} />)

      await screen.findByText('SR-1-ABCDEFGH')
      expect(screen.getByText('Destinatario')).toBeInTheDocument()
      expect(screen.getAllByText('EcoGestor SAS').length).toBeGreaterThan(0)
    })

    // Con un Subgestor de por medio, contraparte y Gestor son distintos: saber
    // ambas cosas importa -- con el Subgestor es con quien se habla, el Gestor
    // es quien recibe el residuo.
    test('cuando hay un Subgestor de por medio, muestra también el Gestor que trata', async () => {
      fetchServiceRequestMock.mockResolvedValue({
        service_request: {
          ...baseServiceRequest(),
          counterparty_organization_id: 4,
          counterparty_organization: { id: 4, legal_name: 'Logística Verde SAS' },
          gestor_organization_id: 5,
          gestor_organization: { id: 5, legal_name: 'Gestor Externo SAS' },
        },
      })

      render(<ServiceRequestDetailScreen serviceRequestId={7} />)

      await screen.findByText('SR-1-ABCDEFGH')
      expect(screen.getByText('Logística Verde SAS')).toBeInTheDocument()
      expect(screen.getByText('Gestor que trata')).toBeInTheDocument()
      expect(screen.getByText('Gestor Externo SAS')).toBeInTheDocument()
    })

    // No se repite el dato cuando es la misma organización.
    test('en la vía directa no repite el Gestor', async () => {
      fetchServiceRequestMock.mockResolvedValue({ service_request: baseServiceRequest() })

      render(<ServiceRequestDetailScreen serviceRequestId={7} />)

      await screen.findByText('SR-1-ABCDEFGH')
      expect(screen.queryByText('Gestor que trata')).not.toBeInTheDocument()
    })
  })

  // ---------------------------------------------------------------------
  // Reapertura (D-S23, 2026-08-19). Antes una solicitud rechazada era un
  // punto final: la transición estaba sembrada pero sin endpoint.
  // ---------------------------------------------------------------------
  describe('reabrir una solicitud rechazada', () => {
    const rejected = () => ({
      ...baseServiceRequest(),
      service_status: { ...DRAFT_STATUS, code: 'REJECTED', name: 'Rechazada', is_terminal_status: true },
    })

    test('el Generador dueño ve la acción de reabrir', async () => {
      currentUser = { id: 1, is_platform_staff: false, permissions: ['service_requests.update'], tenant_organization_id: 1 }
      fetchServiceRequestMock.mockResolvedValue({ service_request: rejected() })

      render(<ServiceRequestDetailScreen serviceRequestId={7} />)

      expect(await screen.findByRole('button', { name: 'Reabrir Solicitud' })).toBeInTheDocument()
    })

    test('reabrir llama al endpoint y recarga', async () => {
      currentUser = { id: 1, is_platform_staff: false, permissions: ['service_requests.update'], tenant_organization_id: 1 }
      fetchServiceRequestMock.mockResolvedValue({ service_request: rejected() })
      reopenServiceRequestMock.mockResolvedValue({ service_request: baseServiceRequest() })

      render(<ServiceRequestDetailScreen serviceRequestId={7} />)
      fireEvent.click(await screen.findByRole('button', { name: 'Reabrir Solicitud' }))

      await vi.waitFor(() => expect(reopenServiceRequestMock).toHaveBeenCalledWith(7))
    })

    // El destinatario rechazó: reintentar es decisión de quien pide.
    test('el destinatario NO ve la acción de reabrir', async () => {
      currentUser = { id: 2, is_platform_staff: false, permissions: ['service_requests.update'], tenant_organization_id: 5 }
      fetchServiceRequestMock.mockResolvedValue({ service_request: rejected() })

      render(<ServiceRequestDetailScreen serviceRequestId={7} />)

      await screen.findByText('SR-1-ABCDEFGH')
      expect(screen.queryByRole('button', { name: 'Reabrir Solicitud' })).not.toBeInTheDocument()
    })

    test('no aparece si la solicitud no está rechazada', async () => {
      currentUser = { id: 1, is_platform_staff: false, permissions: ['service_requests.update'], tenant_organization_id: 1 }
      fetchServiceRequestMock.mockResolvedValue({ service_request: baseServiceRequest() })

      render(<ServiceRequestDetailScreen serviceRequestId={7} />)

      await screen.findByText('SR-1-ABCDEFGH')
      expect(screen.queryByRole('button', { name: 'Reabrir Solicitud' })).not.toBeInTheDocument()
    })
  })
  // Corrección de seguridad A2 (spec 006, FR-013): para el Generador con
  // intermediario, `items.*.waste_treatment_approval` llega sin
  // `branch_treatment`, con `treatment` y `organization` = el Subgestor.
  test('el Generador ve un ítem con evaluación enmascarada (Subgestor, sin branch_treatment)', async () => {
    currentUser = { id: 1, is_platform_staff: false, permissions: ['service_requests.update', 'service_requests.cancel'], tenant_organization_id: 1 }
    const base = baseServiceRequest()
    const [item] = base.items as Record<string, unknown>[]
    fetchServiceRequestMock.mockResolvedValue({
      service_request: {
        ...base,
        items: [
          {
            ...item,
            waste_treatment_approval: {
              id: 100,
              organization: { id: 9, legal_name: 'Intermedia S.A.S.' },
              treatment: { id: 3, name: 'Coprocesamiento' },
            },
          },
        ],
      },
    })

    render(<ServiceRequestDetailScreen serviceRequestId={7} />)

    await screen.findByText('SR-1-ABCDEFGH')
    // El destinatario de la cabecera puede ser otra organización; aquí solo
    // importa lo que dice la fila del ítem.
    const row = screen.getByText('Aceite Lubricante Usado').closest('tr') as HTMLElement
    expect(within(row).getByText('Coprocesamiento')).toBeInTheDocument()
    expect(within(row).getByText('Intermedia S.A.S.')).toBeInTheDocument()
    expect(within(row).queryByText('EcoGestor SAS')).not.toBeInTheDocument()
  })

  // Spec 025 (T019, US4 escenario 3, FR-016, contracts §12): estado de
  // tratamiento por residuo para el generador y el Subgestor, sin evidencias
  // ni observaciones del gestor.
  test('spec 025 FR-016 cada residuo muestra su estado de tratamiento con fechas', async () => {
    currentUser = { id: 1, is_platform_staff: false, permissions: [], tenant_organization_id: 1 }
    const base = baseServiceRequest()
    const item = (base.items as Array<Record<string, unknown>>)[0]!
    fetchServiceRequestMock.mockResolvedValue({
      service_request: baseServiceRequest({
        items: [
          { ...item, treatment_status: 'TREATED', treated_from: '2026-11-21', treated_until: '2026-11-22' },
          { ...item, id: 41, item_sequence: 2, waste_name_snapshot: 'Baterías', treatment_status: 'IN_PROGRESS', treated_from: '2026-11-23', treated_until: null },
          { ...item, id: 42, item_sequence: 3, waste_name_snapshot: 'Tóner', treatment_status: 'PENDING', treated_from: null, treated_until: null },
        ],
      }),
    })
    render(<ServiceRequestDetailScreen serviceRequestId={7} />)
    await screen.findByText('Baterías')
    expect(screen.getByRole('columnheader', { name: 'Tratamiento del gestor' })).toBeInTheDocument()
    const treated = screen.getByText('Aceite Lubricante Usado').closest('tr') as HTMLElement
    expect(within(treated).getByText('Tratado')).toBeInTheDocument()
    expect(within(treated).getByText('Del 21/11/2026 al 22/11/2026')).toBeInTheDocument()
    const inProgress = screen.getByText('Baterías').closest('tr') as HTMLElement
    expect(within(inProgress).getByText('En tratamiento')).toBeInTheDocument()
    expect(within(inProgress).getByText('Desde el 23/11/2026')).toBeInTheDocument()
    const pending = screen.getByText('Tóner').closest('tr') as HTMLElement
    expect(within(pending).getByText('Pendiente de tratar')).toBeInTheDocument()
  })

  // Revisión de seguridad (Clarification 15): `treatment_status` null en los ítems que trata otro gestor.
  test('spec 025 FR-016 un ítem con treatment_status null muestra "—"', async () => {
    currentUser = { id: 1, is_platform_staff: false, permissions: [], tenant_organization_id: 5 }
    const base = baseServiceRequest()
    const item = (base.items as Array<Record<string, unknown>>)[0]!
    fetchServiceRequestMock.mockResolvedValue({
      service_request: baseServiceRequest({
        items: [
          { ...item, treatment_status: 'TREATED', treated_from: '2026-11-21', treated_until: '2026-11-22' },
          { ...item, id: 41, item_sequence: 2, waste_name_snapshot: 'Baterías', treatment_status: null, treated_from: null, treated_until: null },
        ],
      }),
    })
    render(<ServiceRequestDetailScreen serviceRequestId={7} />)
    const other = (await screen.findByText('Baterías')).closest('tr') as HTMLElement
    const cells = within(other).getAllByRole('cell')
    expect(cells.at(-1)).toHaveTextContent(/^—$/)
    expect(within(other).queryByText(/Pendiente de tratar|En tratamiento|Tratado/)).not.toBeInTheDocument()
  })

  // Spec 028 (T021, FR-015, R6): estado nuevo `CERTIFIED`.
  test('spec 028 FR-015 un residuo certificado muestra "Certificado"', async () => {
    currentUser = { id: 1, is_platform_staff: false, permissions: [], tenant_organization_id: 1 }
    const base = baseServiceRequest()
    const item = (base.items as Array<Record<string, unknown>>)[0]!
    fetchServiceRequestMock.mockResolvedValue({
      service_request: baseServiceRequest({ items: [{ ...item, treatment_status: 'CERTIFIED', treated_from: '2026-11-21', treated_until: '2026-11-24' }] }),
    })
    render(<ServiceRequestDetailScreen serviceRequestId={7} />)
    const row = (await screen.findByText('Aceite Lubricante Usado')).closest('tr') as HTMLElement
    expect(within(row).getByText('Certificado')).toBeInTheDocument()
  })

  // Spec 028 (T021, US7, FR-019, FR-024, contracts §5).
  test('spec 028 FR-019 el resumen de cantidades aparece bajo los ítems y se actualiza al corregir', async () => {
    currentUser = { id: 1, is_platform_staff: false, permissions: ['waste_quantities.correct'], tenant_organization_id: 1 }
    const base = baseServiceRequest()
    const item = (base.items as Array<Record<string, unknown>>)[0]!
    fetchServiceRequestMock.mockResolvedValue({
      service_request: baseServiceRequest({
        items: [{ ...item, quantities: { initial_kg: '50.000', loaded_kg: null, unloaded_kg: null, conciliated_kg: null, distributed_kg: null, treated_kg: null, certified_kg: null }, can_correct: ['INITIAL'] }],
      }),
    })
    correctWasteQuantityMock.mockResolvedValue({ id: 40, quantities: { initial_kg: '55.000', loaded_kg: null, unloaded_kg: null, conciliated_kg: null, distributed_kg: null, treated_kg: null, certified_kg: null }, can_correct: ['INITIAL'] })
    render(<ServiceRequestDetailScreen serviceRequestId={7} />)
    const table = await screen.findByRole('table', { name: 'Cantidades por etapa' })
    expect(within(table).getByText('50 kg')).toBeInTheDocument()

    fireEvent.click(within(table).getByRole('button', { name: 'Corregir cantidad · Aceite Lubricante Usado' }))
    const dialog = await screen.findByRole('dialog', { name: 'Corregir cantidad · Aceite Lubricante Usado' })
    fireEvent.change(within(dialog).getByRole('textbox', { name: /Nuevo valor/ }), { target: { value: '55' } })
    fireEvent.change(within(dialog).getByRole('textbox', { name: /Motivo/ }), { target: { value: 'Peso mal digitado' } })
    fireEvent.click(within(dialog).getByRole('button', { name: 'Guardar corrección' }))
    await waitFor(() => expect(correctWasteQuantityMock).toHaveBeenCalledWith(40, { stage: 'INITIAL', value_kg: 55, reason: 'Peso mal digitado' }))
    expect(await within(screen.getByRole('table', { name: 'Cantidades por etapa' })).findByText('55 kg')).toBeInTheDocument()
  })

  test('spec 025 sin treatment_status en los ítems no aparece la columna', async () => {
    currentUser = { id: 1, is_platform_staff: false, permissions: [], tenant_organization_id: 1 }
    fetchServiceRequestMock.mockResolvedValue({ service_request: baseServiceRequest() })
    render(<ServiceRequestDetailScreen serviceRequestId={7} />)
    await screen.findByText('Aceite Lubricante Usado')
    expect(screen.queryByRole('columnheader', { name: 'Tratamiento del gestor' })).not.toBeInTheDocument()
  })

  // Spec 012 (FR-007, FR-018, D9): recolecciones del Generador y estado de programación.
  describe('recolecciones (spec 012)', () => {
    const APPROVED = { ...DRAFT_STATUS, id: 5, code: 'APPROVED', name: 'Aprobada', is_initial_status: false }
    const collection = {
      transport_schedule_id: 3301,
      date: '2026-11-12',
      pickup_window_start: '2026-11-12T13:00:00Z',
      pickup_window_end: '2026-11-12T14:00:00Z',
      status: 'CONFIRMED',
      vehicle: { plate_number: 'TSX123' },
      driver: { full_name: 'Luis Pérez' },
      items: [{ waste_service_request_item_id: 40, scheduled_quantity: 850, actual_quantity: null }],
      not_collected_reason: null,
      reception: { status: 'SCHEDULED', date: '2026-11-12', start_at: '2026-11-12T15:00:00Z', end_at: '2026-11-12T16:00:00Z' },
    }

    test('flujo directo: fecha, franja, estado, placa, conductor, residuos, recepción y planta', async () => {
      currentUser = { id: 1, is_platform_staff: false, permissions: ['service_requests.read'], tenant_organization_id: 1 }
      fetchServiceRequestMock.mockResolvedValue({
        service_request: baseServiceRequest({
          service_status: APPROVED,
          scheduling_status: 'PARTIAL',
          collections: [{ ...collection, plant: { name: 'Planta Mosquera', address: 'Km 3 vía Mosquera' } }],
        }),
      })
      render(<ServiceRequestDetailScreen serviceRequestId={7} />)

      const block = await screen.findByRole('region', { name: 'Recolecciones' })
      expect(screen.getByText('Programada parcialmente')).toBeInTheDocument()
      expect(within(block).getByText('12/11/2026')).toBeInTheDocument()
      expect(within(block).getByText('08:00 – 09:00')).toBeInTheDocument()
      expect(within(block).getByText('Confirmada')).toBeInTheDocument()
      expect(within(block).getByText('TSX123')).toBeInTheDocument()
      expect(within(block).getByText('Luis Pérez')).toBeInTheDocument()
      expect(within(block).getByText(/Aceite Lubricante Usado · 850/)).toBeInTheDocument()
      expect(within(block).getByText('Recepción en planta: 12/11/2026, 10:00 – 11:00 (Programada)')).toBeInTheDocument()
      expect(within(block).getByText('Planta Mosquera · Km 3 vía Mosquera')).toBeInTheDocument()
      // Sin códigos internos.
      expect(within(block).queryByText('CONFIRMED')).not.toBeInTheDocument()
    })

    test('cadena (D9): sin planta; solo fecha, horario y estado de la recepción', async () => {
      currentUser = { id: 1, is_platform_staff: false, permissions: ['service_requests.read'], tenant_organization_id: 1 }
      fetchServiceRequestMock.mockResolvedValue({
        service_request: baseServiceRequest({ service_status: APPROVED, scheduling_status: 'SCHEDULED', collections: [collection] }),
      })
      render(<ServiceRequestDetailScreen serviceRequestId={7} />)

      const block = await screen.findByRole('region', { name: 'Recolecciones' })
      expect(screen.getByText('Programada')).toBeInTheDocument()
      expect(within(block).getByText(/Recepción en planta: 12\/11\/2026/)).toBeInTheDocument()
      expect(within(block).queryByText(/Planta/)).not.toBeInTheDocument()
    })

    test('No recogida muestra el motivo; sin recolecciones confirmadas muestra el aviso', async () => {
      currentUser = { id: 1, is_platform_staff: false, permissions: ['service_requests.read'], tenant_organization_id: 1 }
      fetchServiceRequestMock.mockResolvedValue({
        service_request: baseServiceRequest({
          service_status: APPROVED,
          collections: [{ ...collection, status: 'NOT_COLLECTED', reception: null, not_collected_reason: 'El Generador no estaba.' }],
        }),
      })
      const { unmount } = render(<ServiceRequestDetailScreen serviceRequestId={7} />)
      const block = await screen.findByRole('region', { name: 'Recolecciones' })
      expect(within(block).getByText('No recogida')).toBeInTheDocument()
      expect(within(block).getByText('Motivo: El Generador no estaba.')).toBeInTheDocument()
      unmount()

      fetchServiceRequestMock.mockResolvedValue({ service_request: baseServiceRequest({ service_status: APPROVED, collections: [] }) })
      render(<ServiceRequestDetailScreen serviceRequestId={7} />)
      expect(await screen.findByText('Todavía no hay recolecciones confirmadas para esta solicitud.')).toBeInTheDocument()
    })

    // Spec 013 (T086, T063, P9): manifiesto de cada recolección del Generador.
    test('manifiesto de la recolección: estado, "Ver manifiesto", "Descargar PDF" y, si can_sign, "Firmar manifiesto"', async () => {
      currentUser = { id: 1, is_platform_staff: false, permissions: ['service_requests.read'], tenant_organization_id: 1 }
      fetchManifestLoadMock.mockReturnValue(new Promise(() => {}))
      fetchServiceRequestMock.mockResolvedValue({
        service_request: baseServiceRequest({
          service_status: APPROVED,
          collections: [
            {
              ...collection,
              status: 'COLLECTED',
              manifest_load: { id: 77, manifest_number: 'MAN-2026-000123', status: { code: 'GENERATED', name: 'Generado' }, pdf_available: false, can_sign: true },
            },
            {
              ...collection,
              transport_schedule_id: 3302,
              status: 'COLLECTED',
              manifest_load: { id: 78, manifest_number: 'MAN-2026-000124', status: { code: 'SIGNED', name: 'Firmado' }, pdf_available: true, can_sign: false },
            },
          ],
        }),
      })
      render(<ServiceRequestDetailScreen serviceRequestId={7} />)
      const block = await screen.findByRole('region', { name: 'Recolecciones' })

      const pending = within(block).getByText('MAN-2026-000123').closest('li') as HTMLElement
      expect(within(pending).getByText('Generado')).toBeInTheDocument()
      expect(within(pending).getByRole('link', { name: 'Ver manifiesto MAN-2026-000123' })).toHaveAttribute('href', '/admin/manifest-loads/77')
      expect(within(pending).queryByRole('button', { name: 'Descargar PDF' })).not.toBeInTheDocument()

      const signed = within(block).getByText('MAN-2026-000124').closest('li') as HTMLElement
      expect(within(signed).queryByRole('button', { name: 'Firmar manifiesto' })).not.toBeInTheDocument()
      fireEvent.click(within(signed).getByRole('button', { name: 'Descargar PDF' }))
      await waitFor(() => expect(downloadManifestLoadPdfMock).toHaveBeenCalledWith(78, 'MAN-2026-000124'))

      fireEvent.click(within(pending).getByRole('button', { name: 'Firmar manifiesto' }))
      expect(await screen.findByTestId('manifest-signing-dialog')).toBeInTheDocument()
      expect(fetchManifestLoadMock).toHaveBeenCalledWith(77)
    })

    test('quien no es el Generador no ve el bloque', async () => {
      currentUser = { id: 2, is_platform_staff: false, permissions: ['service_requests.read'], tenant_organization_id: 5 }
      fetchServiceRequestMock.mockResolvedValue({ service_request: baseServiceRequest({ service_status: APPROVED, scheduling_status: 'UNSCHEDULED' }) })
      render(<ServiceRequestDetailScreen serviceRequestId={7} />)
      await screen.findByText('SR-1-ABCDEFGH')
      expect(screen.queryByRole('region', { name: 'Recolecciones' })).not.toBeInTheDocument()
      expect(screen.getByText('Sin programar')).toBeInTheDocument()
    })
  })
})
