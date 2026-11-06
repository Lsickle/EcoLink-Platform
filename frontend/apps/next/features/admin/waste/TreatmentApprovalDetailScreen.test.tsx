import { fireEvent, render, screen, within } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { TreatmentApprovalDetailScreen } from './TreatmentApprovalDetailScreen'

const fetchTreatmentApprovalMock = vi.fn()
const updateTreatmentApprovalMock = vi.fn()
const approveTreatmentApprovalTechnicalMock = vi.fn()
const rejectTreatmentApprovalTechnicalMock = vi.fn()
const approveTreatmentApprovalCommercialMock = vi.fn()
const rejectTreatmentApprovalCommercialMock = vi.fn()
const quoteTreatmentApprovalMock = vi.fn()
const negotiateTreatmentApprovalMock = vi.fn()
const cancelTreatmentApprovalMock = vi.fn()
const approveIntermediaryTechnicalMock = vi.fn()
const rejectIntermediaryTechnicalMock = vi.fn()
const quoteIntermediaryMock = vi.fn()
const negotiateIntermediaryMock = vi.fn()
const approveIntermediaryCommercialMock = vi.fn()
const rejectIntermediaryCommercialMock = vi.fn()
const cancelIntermediaryMock = vi.fn()

vi.mock('app/features/admin/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/api')>()
  return {
    ...actual,
    fetchTreatmentApproval: (...args: unknown[]) => fetchTreatmentApprovalMock(...args),
    updateTreatmentApproval: (...args: unknown[]) => updateTreatmentApprovalMock(...args),
    approveTreatmentApprovalTechnical: (...args: unknown[]) => approveTreatmentApprovalTechnicalMock(...args),
    rejectTreatmentApprovalTechnical: (...args: unknown[]) => rejectTreatmentApprovalTechnicalMock(...args),
    approveTreatmentApprovalCommercial: (...args: unknown[]) => approveTreatmentApprovalCommercialMock(...args),
    rejectTreatmentApprovalCommercial: (...args: unknown[]) => rejectTreatmentApprovalCommercialMock(...args),
    quoteTreatmentApproval: (...args: unknown[]) => quoteTreatmentApprovalMock(...args),
    negotiateTreatmentApproval: (...args: unknown[]) => negotiateTreatmentApprovalMock(...args),
    cancelTreatmentApproval: (...args: unknown[]) => cancelTreatmentApprovalMock(...args),
    approveTreatmentApprovalIntermediaryTechnical: (...args: unknown[]) => approveIntermediaryTechnicalMock(...args),
    rejectTreatmentApprovalIntermediaryTechnical: (...args: unknown[]) => rejectIntermediaryTechnicalMock(...args),
    quoteTreatmentApprovalIntermediary: (...args: unknown[]) => quoteIntermediaryMock(...args),
    negotiateTreatmentApprovalIntermediary: (...args: unknown[]) => negotiateIntermediaryMock(...args),
    approveTreatmentApprovalIntermediaryCommercial: (...args: unknown[]) => approveIntermediaryCommercialMock(...args),
    rejectTreatmentApprovalIntermediaryCommercial: (...args: unknown[]) => rejectIntermediaryCommercialMock(...args),
    cancelTreatmentApprovalIntermediary: (...args: unknown[]) => cancelIntermediaryMock(...args),
  }
})

let currentUser: { id: number; is_platform_staff: boolean; permissions: string[]; tenant_organization_id?: number } | null =
  {
    id: 1,
    is_platform_staff: false,
    permissions: ['treatment_approvals.read', 'treatment_approvals.update', 'treatment_approvals.evaluate'],
    tenant_organization_id: 2,
  }

vi.mock('app/provider/auth', () => ({
  useAuth: () => ({ user: currentUser, isLoading: false, refresh: vi.fn(), logout: vi.fn() }),
  useRequireAuth: () => ({ isAuthorized: true, user: currentUser, isLoading: false }),
}))

function baseDetail(overrides: Partial<Record<string, unknown>> = {}) {
  return {
    id: 5,
    uuid: 'ta-5',
    tenant_organization_id: 2,
    organization_id: 2,
    waste_id: 20,
    branch_treatment_id: 10,
    version: 1,
    commercial_status: 'DRAFT',
    technical_status: 'PENDING',
    unit_price: null,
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
    commercial_approved_at: null,
    valid_from: null,
    valid_until: null,
    detailed_notes: null,
    is_active: true,
    metadata: null,
    created_at: '2026-07-01T00:00:00Z',
    updated_at: '2026-07-01T00:00:00Z',
    organization: { id: 2, legal_name: 'EcoGestor SAS' },
    waste: {
      id: 20,
      name: 'Aceite Lubricante Usado',
      code: 'RES-0001',
      organization_id: 1,
      status: 'CLS',
      organization: { id: 1, legal_name: 'Hospital San José' },
      waste_stream_assignments: [
        { id: 1, waste_stream_id: 119, waste_stream: { id: 119, code: 'Y9', name: 'Mezclas y emulsiones de aceite y agua', tipo: 'Y' } },
      ],
      waste_un_codes: [],
      waste_hazard_characteristics: [
        { id: 1, hazard_characteristic_id: 5, hazard_characteristic: { id: 5, code: 'TOXICO', name: 'TOXICO', risk_level: 7 } },
      ],
    },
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
    technical_approved_by: null,
    commercial_approved_by: null,
    // Spec 008 (contracts/api.md): la UI decide qué acciones mostrar SOLO con
    // estas capacidades que calcula el backend. Por defecto, el Gestor
    // evaluador con permisos de evaluar y de aprobar, en una evaluación directa.
    can_evaluate_technical: true,
    can_evaluate_intermediary_technical: false,
    can_evaluate_commercial: true,
    can_evaluate_intermediary_commercial: false,
    pending_technical: ['GESTOR'],
    ...overrides,
  }
}

describe('TreatmentApprovalDetailScreen', () => {
  beforeEach(() => {
    currentUser = {
      id: 1,
      is_platform_staff: false,
      permissions: ['treatment_approvals.read', 'treatment_approvals.update', 'treatment_approvals.evaluate'],
      tenant_organization_id: 2,
    }
    fetchTreatmentApprovalMock.mockResolvedValue({ treatment_approval: baseDetail() })
  })

  afterEach(() => {
    fetchTreatmentApprovalMock.mockReset()
    updateTreatmentApprovalMock.mockReset()
    approveTreatmentApprovalTechnicalMock.mockReset()
    rejectTreatmentApprovalTechnicalMock.mockReset()
    approveTreatmentApprovalCommercialMock.mockReset()
    rejectTreatmentApprovalCommercialMock.mockReset()
    quoteTreatmentApprovalMock.mockReset()
    negotiateTreatmentApprovalMock.mockReset()
    cancelTreatmentApprovalMock.mockReset()
    approveIntermediaryTechnicalMock.mockReset()
    rejectIntermediaryTechnicalMock.mockReset()
    quoteIntermediaryMock.mockReset()
    negotiateIntermediaryMock.mockReset()
    approveIntermediaryCommercialMock.mockReset()
    rejectIntermediaryCommercialMock.mockReset()
    cancelIntermediaryMock.mockReset()
  })

  test('shows the referenced waste read-only (name, code, generator organization) and the treatment', async () => {
    render(<TreatmentApprovalDetailScreen treatmentApprovalId={5} />)

    await screen.findByText('Aceite Lubricante Usado')
    expect(screen.getByText('RES-0001')).toBeInTheDocument()
    expect(screen.getByText('Hospital San José')).toBeInTheDocument()
    expect(screen.getByText('Incineración')).toBeInTheDocument()
  })

  // Spec 008: en una cadena la máscara le entrega al Generador la moneda y la
  // unidad del Subgestor, que pueden venir en null. Un <input value={null}>
  // dispara el error de React "value prop should not be null".
  test('moneda y unidad en null se muestran vacías (sin value={null})', async () => {
    const consoleError = vi.spyOn(console, 'error').mockImplementation(() => {})
    fetchTreatmentApprovalMock.mockResolvedValue({ treatment_approval: baseDetail({ currency: null, billing_unit: null }) })

    render(<TreatmentApprovalDetailScreen treatmentApprovalId={5} />)
    await screen.findByText('Aceite Lubricante Usado')

    expect(screen.getByLabelText('Moneda')).toHaveValue('')
    expect(screen.getByLabelText('Unidad de Facturación')).toHaveValue('')
    const nullValueWarnings = consoleError.mock.calls.filter((call) => String(call[0]).includes('should not be null'))
    consoleError.mockRestore()
    expect(nullValueWarnings).toHaveLength(0)
  })

  // Cadena Generador -> Subgestor -> Gestor (confirmado por stakeholders reales, 2026-08-09)
  test('shows "Remitido por" with the Subgestor instead of "Organización Generadora" when forwarded_by_organization is present', async () => {
    fetchTreatmentApprovalMock.mockResolvedValue({
      treatment_approval: baseDetail({
        waste: { ...baseDetail().waste, organization: null },
        forwarded_by_organization_id: 9,
        forwarded_by_organization: { id: 9, legal_name: 'LogVerde SAS' },
      }),
    })

    render(<TreatmentApprovalDetailScreen treatmentApprovalId={5} />)

    await screen.findByText('Aceite Lubricante Usado')
    expect(screen.getByText('Remitido por')).toBeInTheDocument()
    expect(screen.getByText('LogVerde SAS')).toBeInTheDocument()
    expect(screen.queryByText('Organización Generadora')).not.toBeInTheDocument()
    expect(screen.queryByText('Hospital San José')).not.toBeInTheDocument()
  })

  test('shows the waste classification (corrientes/UN, hazard characteristics) via the eager-loaded relations', async () => {
    render(<TreatmentApprovalDetailScreen treatmentApprovalId={5} />)

    await screen.findByText('Aceite Lubricante Usado')
    expect(screen.getByText(/Y9/)).toBeInTheDocument()
    expect(screen.getByText(/TOXICO/)).toBeInTheDocument()
  })

  test('shows the "Aprobar Técnico"/"Rechazar Técnico" buttons when the actor is the evaluating Gestor and technical_status=PENDING', async () => {
    render(<TreatmentApprovalDetailScreen treatmentApprovalId={5} />)
    await screen.findByText('Aceite Lubricante Usado')

    expect(screen.getByRole('button', { name: 'Aprobar Técnico' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Rechazar Técnico' })).toBeInTheDocument()
  })

  test('hides evaluation buttons for the waste-owner side (not the evaluating Gestor)', async () => {
    currentUser = {
      id: 2,
      is_platform_staff: false,
      permissions: ['treatment_approvals.read'],
      tenant_organization_id: 1,
    }
    fetchTreatmentApprovalMock.mockResolvedValue({
      treatment_approval: baseDetail({
        can_evaluate_technical: false,
        can_evaluate_commercial: false,
      }),
    })
    render(<TreatmentApprovalDetailScreen treatmentApprovalId={5} />)
    await screen.findByText('Aceite Lubricante Usado')

    expect(screen.queryByRole('button', { name: 'Aprobar Técnico' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Guardar cambios' })).not.toBeInTheDocument()
  })

  test('"Aprobar Técnico" calls approveTreatmentApprovalTechnical', async () => {
    approveTreatmentApprovalTechnicalMock.mockResolvedValue({
      treatment_approval: { technical_status: 'APPROVED', commercial_status: 'DRAFT' },
    })
    render(<TreatmentApprovalDetailScreen treatmentApprovalId={5} />)
    await screen.findByText('Aceite Lubricante Usado')

    fireEvent.click(screen.getByRole('button', { name: 'Aprobar Técnico' }))

    await vi.waitFor(() => {
      expect(approveTreatmentApprovalTechnicalMock).toHaveBeenCalledWith(5, {})
    })
  })

  test('"Rechazar Técnico" requires technical_notes and calls rejectTreatmentApprovalTechnical', async () => {
    rejectTreatmentApprovalTechnicalMock.mockResolvedValue({
      treatment_approval: { technical_status: 'REJECTED', commercial_status: 'DRAFT' },
    })
    render(<TreatmentApprovalDetailScreen treatmentApprovalId={5} />)
    await screen.findByText('Aceite Lubricante Usado')

    fireEvent.click(screen.getByRole('button', { name: 'Rechazar Técnico' }))
    expect(screen.getByText('Motivo del rechazo técnico', { selector: 'label' })).toHaveAttribute('data-required')
    expect(screen.getByLabelText('Motivo del rechazo técnico')).toHaveAttribute('aria-required', 'true')
    // Términos comerciales: ninguno bloquea el guardado (todo `sometimes|nullable` en el backend).
    expect(screen.getByText('Precio Unitario', { selector: 'label' })).not.toHaveAttribute('data-required')
    expect(screen.getByText('Restricciones', { selector: 'label' })).not.toHaveAttribute('data-required')
    expect(screen.queryByText(/\(opcional\)/)).not.toBeInTheDocument()
    fireEvent.change(screen.getByLabelText('Motivo del rechazo técnico'), { target: { value: 'Falta caracterización' } })
    fireEvent.click(screen.getByRole('button', { name: 'Confirmar Rechazo Técnico' }))

    await vi.waitFor(() => {
      expect(rejectTreatmentApprovalTechnicalMock).toHaveBeenCalledWith(5, { technical_notes: 'Falta caracterización' })
    })
  })

  // Spec 008: el precio es opcional para aprobar lo comercial (FR-009).
  test('"Aprobar Comercial" se ofrece aunque no haya precio unitario', async () => {
    fetchTreatmentApprovalMock.mockResolvedValue({
      treatment_approval: baseDetail({ commercial_status: 'QUOTED', unit_price: null }),
    })
    approveTreatmentApprovalCommercialMock.mockResolvedValue({ treatment_approval: { commercial_status: 'APPROVED' } })
    render(<TreatmentApprovalDetailScreen treatmentApprovalId={5} />)
    await screen.findByText('Aceite Lubricante Usado')

    fireEvent.click(screen.getByRole('button', { name: 'Aprobar Comercial' }))
    await vi.waitFor(() => expect(approveTreatmentApprovalCommercialMock).toHaveBeenCalledWith(5))
  })

  test('editing commercial terms calls updateTreatmentApproval', async () => {
    updateTreatmentApprovalMock.mockResolvedValue({
      treatment_approval: { unit_price: '150.00', currency: 'COP', billing_unit: 'KG' },
    })
    render(<TreatmentApprovalDetailScreen treatmentApprovalId={5} />)
    await screen.findByText('Aceite Lubricante Usado')

    fireEvent.change(screen.getByLabelText('Precio Unitario'), { target: { value: '150' } })
    fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }))

    await vi.waitFor(() => {
      expect(updateTreatmentApprovalMock).toHaveBeenCalledWith(5, expect.objectContaining({ unit_price: 150 }))
    })
  })

  // ---- Spec 008 -------------------------------------------------------------
  // Solo lo técnico decide el Aprobado; se elimina "Aprobar Residuo"
  // (FR-006). Con Subgestor hacen falta la técnica del Gestor y luego la del
  // Subgestor (FR-002/FR-003). Lo comercial del Gestor y del Subgestor es
  // independiente (FR-008..FR-010). La UI no recalcula quién puede qué: usa
  // los `can_*` del backend.

  // Cadena con Subgestor tal como la ve el propio Subgestor (o EcoLink).
  function chainDetail(overrides: Partial<Record<string, unknown>> = {}) {
    return baseDetail({
      technical_status: 'APPROVED',
      commercial_status: 'NEGOTIATING',
      unit_price: '120.00',
      forwarded_by_organization_id: 9,
      forwarded_by_organization: { id: 9, legal_name: 'LogVerde SAS' },
      intermediary_technical_status: 'PENDING',
      intermediary_technical_notes: null,
      intermediary_commercial_status: 'DRAFT',
      intermediary_unit_price: null,
      intermediary_currency: 'COP',
      intermediary_billing_unit: 'KG',
      intermediary_commercial_notes: null,
      can_evaluate_technical: false,
      can_evaluate_intermediary_technical: true,
      can_evaluate_commercial: false,
      can_evaluate_intermediary_commercial: true,
      pending_technical: ['INTERMEDIARY'],
      ...overrides,
    })
  }

  function useSubgestor() {
    currentUser = {
      id: 3,
      is_platform_staff: false,
      permissions: ['treatment_approvals.read', 'treatment_approvals.evaluate', 'treatment_approvals.approve'],
      tenant_organization_id: 9,
    }
  }

  describe('spec 008 -- sin "Aprobar Residuo" (FR-006)', () => {
    test('con la técnica aprobada y el residuo Clasificado no existe el paso "Aprobar Residuo"', async () => {
      currentUser = {
        id: 1,
        is_platform_staff: false,
        permissions: ['treatment_approvals.read', 'treatment_approvals.approve', 'treatment_approvals.evaluate'],
        tenant_organization_id: 2,
      }
      fetchTreatmentApprovalMock.mockResolvedValue({
        treatment_approval: baseDetail({ technical_status: 'APPROVED', pending_technical: [] }),
      })

      render(<TreatmentApprovalDetailScreen treatmentApprovalId={5} />)
      await screen.findByText('Aceite Lubricante Usado')

      expect(screen.queryByRole('button', { name: 'Aprobar Residuo' })).not.toBeInTheDocument()
      expect(screen.queryByText(/visto bueno final/i)).not.toBeInTheDocument()
    })

    test('un residuo Aprobado se anuncia como utilizable en Solicitudes de Servicio', async () => {
      const detail = baseDetail({ technical_status: 'APPROVED', pending_technical: [] })
      fetchTreatmentApprovalMock.mockResolvedValue({
        treatment_approval: { ...detail, waste: { ...(detail.waste as object), status: 'APR' } },
      })

      render(<TreatmentApprovalDetailScreen treatmentApprovalId={5} />)

      expect(await screen.findByText(/ya puede usarse en Solicitudes de Servicio/i)).toBeInTheDocument()
    })

    test('tras "Aprobar Técnico" recarga la evaluación para reflejar el estado nuevo del residuo y de las capacidades', async () => {
      approveTreatmentApprovalTechnicalMock.mockResolvedValue({ treatment_approval: { technical_status: 'APPROVED' } })
      const approved = baseDetail({ technical_status: 'APPROVED', pending_technical: [] })
      fetchTreatmentApprovalMock
        .mockResolvedValueOnce({ treatment_approval: baseDetail() })
        .mockResolvedValueOnce({ treatment_approval: { ...approved, waste: { ...(approved.waste as object), status: 'APR' } } })

      render(<TreatmentApprovalDetailScreen treatmentApprovalId={5} />)
      await screen.findByText('Aceite Lubricante Usado')
      fireEvent.click(screen.getByRole('button', { name: 'Aprobar Técnico' }))

      expect(await screen.findByText(/ya puede usarse en Solicitudes de Servicio/i)).toBeInTheDocument()
      expect(fetchTreatmentApprovalMock).toHaveBeenCalledTimes(2)
      expect(screen.queryByText(/Falta la aprobación técnica/)).not.toBeInTheDocument()
    })
  })

  describe('spec 008 -- acciones técnicas por capacidad', () => {
    test('sin `can_evaluate_technical` no se ofrecen las acciones técnicas del Gestor, aunque el actor sea del Gestor', async () => {
      fetchTreatmentApprovalMock.mockResolvedValue({
        treatment_approval: baseDetail({ can_evaluate_technical: false }),
      })

      render(<TreatmentApprovalDetailScreen treatmentApprovalId={5} />)
      await screen.findByText('Aceite Lubricante Usado')

      expect(screen.queryByRole('button', { name: 'Aprobar Técnico' })).not.toBeInTheDocument()
      expect(screen.queryByRole('button', { name: 'Rechazar Técnico' })).not.toBeInTheDocument()
      // Lo comercial sigue disponible: son capacidades distintas.
      expect(screen.getByRole('button', { name: 'Cotizar' })).toBeInTheDocument()
    })

    test('sin `can_evaluate_commercial` no se ofrecen las acciones comerciales del Gestor', async () => {
      fetchTreatmentApprovalMock.mockResolvedValue({
        treatment_approval: baseDetail({ can_evaluate_commercial: false }),
      })

      render(<TreatmentApprovalDetailScreen treatmentApprovalId={5} />)
      await screen.findByText('Aceite Lubricante Usado')

      expect(screen.getByRole('button', { name: 'Aprobar Técnico' })).toBeInTheDocument()
      for (const name of ['Cotizar', 'Negociar', 'Aprobar Comercial', 'Rechazar Comercial']) {
        expect(screen.queryByRole('button', { name })).not.toBeInTheDocument()
      }
    })

    test('avisa qué aprobación técnica falta (FR-014): la del Gestor', async () => {
      render(<TreatmentApprovalDetailScreen treatmentApprovalId={5} />)
      expect(await screen.findByText('Falta la aprobación técnica del Gestor.')).toBeInTheDocument()
    })

    test('avisa qué aprobación técnica falta (FR-014): la del Subgestor', async () => {
      fetchTreatmentApprovalMock.mockResolvedValue({
        treatment_approval: chainDetail({ can_evaluate_intermediary_technical: false }),
      })
      render(<TreatmentApprovalDetailScreen treatmentApprovalId={5} />)
      expect(await screen.findByText('Falta la aprobación técnica del Subgestor.')).toBeInTheDocument()
    })

    test('avisa qué aprobación técnica falta (FR-014): las dos, en orden', async () => {
      fetchTreatmentApprovalMock.mockResolvedValue({
        treatment_approval: chainDetail({ technical_status: 'PENDING', pending_technical: ['GESTOR', 'INTERMEDIARY'] }),
      })
      render(<TreatmentApprovalDetailScreen treatmentApprovalId={5} />)
      expect(
        await screen.findByText('Falta la aprobación técnica del Gestor y, después, la del Subgestor.')
      ).toBeInTheDocument()
    })
  })

  describe('spec 008 -- aprobación técnica del Subgestor (US2)', () => {
    test('el Subgestor ve las dos aprobaciones técnicas y aprueba la suya', async () => {
      useSubgestor()
      fetchTreatmentApprovalMock.mockResolvedValue({ treatment_approval: chainDetail() })
      approveIntermediaryTechnicalMock.mockResolvedValue({
        treatment_approval: { intermediary_technical_status: 'APPROVED' },
      })

      render(<TreatmentApprovalDetailScreen treatmentApprovalId={5} />)
      await screen.findByText('Aceite Lubricante Usado')

      const section = screen.getByRole('region', { name: 'Aprobación técnica del Subgestor' })
      // Las acciones técnicas del Gestor no aparecen (can_evaluate_technical=false).
      expect(screen.getAllByRole('button', { name: 'Aprobar Técnico' })).toHaveLength(1)
      fireEvent.click(within(section).getByRole('button', { name: 'Aprobar Técnico' }))

      await vi.waitFor(() => expect(approveIntermediaryTechnicalMock).toHaveBeenCalledWith(5))
      expect(approveTreatmentApprovalTechnicalMock).not.toHaveBeenCalled()
    })

    test('el rechazo técnico del Subgestor exige motivo y lo envía como `notes`', async () => {
      useSubgestor()
      fetchTreatmentApprovalMock.mockResolvedValue({ treatment_approval: chainDetail() })
      rejectIntermediaryTechnicalMock.mockResolvedValue({
        treatment_approval: { intermediary_technical_status: 'REJECTED' },
      })

      render(<TreatmentApprovalDetailScreen treatmentApprovalId={5} />)
      await screen.findByText('Aceite Lubricante Usado')
      const section = screen.getByRole('region', { name: 'Aprobación técnica del Subgestor' })
      fireEvent.click(within(section).getByRole('button', { name: 'Rechazar Técnico' }))

      const label = within(section).getByText('Motivo del rechazo técnico del Subgestor', { selector: 'label' })
      expect(label).toHaveAttribute('data-required')
      const confirm = within(section).getByRole('button', { name: 'Confirmar Rechazo Técnico' })
      expect(confirm).toBeDisabled()

      fireEvent.change(within(section).getByLabelText('Motivo del rechazo técnico del Subgestor'), {
        target: { value: 'El Generador no puede cumplir el embalaje' },
      })
      fireEvent.click(confirm)

      await vi.waitFor(() =>
        expect(rejectIntermediaryTechnicalMock).toHaveBeenCalledWith(5, { notes: 'El Generador no puede cumplir el embalaje' })
      )
    })

    test('sin `can_evaluate_intermediary_technical` la sección muestra el estado pero no las acciones', async () => {
      useSubgestor()
      fetchTreatmentApprovalMock.mockResolvedValue({
        treatment_approval: chainDetail({
          technical_status: 'PENDING',
          can_evaluate_intermediary_technical: false,
          pending_technical: ['GESTOR', 'INTERMEDIARY'],
        }),
      })

      render(<TreatmentApprovalDetailScreen treatmentApprovalId={5} />)
      await screen.findByText('Aceite Lubricante Usado')

      const section = screen.getByRole('region', { name: 'Aprobación técnica del Subgestor' })
      expect(within(section).getByText('Pendiente')).toBeInTheDocument()
      expect(within(section).queryByRole('button')).not.toBeInTheDocument()
    })

    test('una evaluación directa no muestra secciones del Subgestor', async () => {
      render(<TreatmentApprovalDetailScreen treatmentApprovalId={5} />)
      await screen.findByText('Aceite Lubricante Usado')

      expect(screen.queryByRole('region', { name: 'Aprobación técnica del Subgestor' })).not.toBeInTheDocument()
      expect(screen.queryByRole('region', { name: 'Evaluación comercial del Subgestor' })).not.toBeInTheDocument()
    })
  })

  describe('spec 008 -- evaluación comercial del Subgestor (US4)', () => {
    test('el Subgestor gestiona su comercial con las rutas del intermediario, sin tocar la del Gestor', async () => {
      useSubgestor()
      fetchTreatmentApprovalMock.mockResolvedValue({ treatment_approval: chainDetail() })
      quoteIntermediaryMock.mockResolvedValue({ treatment_approval: {} })
      negotiateIntermediaryMock.mockResolvedValue({ treatment_approval: {} })
      approveIntermediaryCommercialMock.mockResolvedValue({ treatment_approval: {} })
      cancelIntermediaryMock.mockResolvedValue({ treatment_approval: {} })

      render(<TreatmentApprovalDetailScreen treatmentApprovalId={5} />)
      await screen.findByText('Aceite Lubricante Usado')

      const section = screen.getByRole('region', { name: 'Evaluación comercial del Subgestor' })
      // La comercial del Gestor (En Negociación) no ofrece acciones al Subgestor.
      expect(screen.getAllByRole('button', { name: 'Aprobar Comercial' })).toHaveLength(1)

      // Cada acción recarga la evaluación; se espera a que los botones se
      // vuelvan a habilitar antes de la siguiente.
      async function clickInSection(name: string) {
        const current = screen.getByRole('region', { name: 'Evaluación comercial del Subgestor' })
        await vi.waitFor(() => expect(within(current).getByRole('button', { name })).toBeEnabled())
        fireEvent.click(within(current).getByRole('button', { name }))
      }

      expect(within(section).getByText('Borrador')).toBeInTheDocument()
      await clickInSection('Cotizar')
      await vi.waitFor(() => expect(quoteIntermediaryMock).toHaveBeenCalledWith(5))
      await clickInSection('Negociar')
      await vi.waitFor(() => expect(negotiateIntermediaryMock).toHaveBeenCalledWith(5))
      // Sin precio: el precio es opcional (FR-009).
      await clickInSection('Aprobar Comercial')
      await vi.waitFor(() => expect(approveIntermediaryCommercialMock).toHaveBeenCalledWith(5))
      await clickInSection('Cancelar')
      await vi.waitFor(() => expect(cancelIntermediaryMock).toHaveBeenCalledWith(5))

      expect(quoteTreatmentApprovalMock).not.toHaveBeenCalled()
      expect(approveTreatmentApprovalCommercialMock).not.toHaveBeenCalled()
    })

    test('el rechazo comercial del Subgestor exige motivo', async () => {
      useSubgestor()
      fetchTreatmentApprovalMock.mockResolvedValue({ treatment_approval: chainDetail() })
      rejectIntermediaryCommercialMock.mockResolvedValue({ treatment_approval: {} })

      render(<TreatmentApprovalDetailScreen treatmentApprovalId={5} />)
      await screen.findByText('Aceite Lubricante Usado')
      const section = screen.getByRole('region', { name: 'Evaluación comercial del Subgestor' })
      fireEvent.click(within(section).getByRole('button', { name: 'Rechazar Comercial' }))

      expect(
        within(section).getByText('Motivo del rechazo comercial del Subgestor', { selector: 'label' })
      ).toHaveAttribute('data-required')
      fireEvent.change(within(section).getByLabelText('Motivo del rechazo comercial del Subgestor'), {
        target: { value: 'Precio fuera de mercado' },
      })
      fireEvent.click(within(section).getByRole('button', { name: 'Confirmar Rechazo Comercial' }))

      await vi.waitFor(() =>
        expect(rejectIntermediaryCommercialMock).toHaveBeenCalledWith(5, { notes: 'Precio fuera de mercado' })
      )
    })

    test('el Subgestor edita solo sus términos comerciales: el PUT no lleva los del Gestor', async () => {
      useSubgestor()
      fetchTreatmentApprovalMock.mockResolvedValue({ treatment_approval: chainDetail() })
      updateTreatmentApprovalMock.mockResolvedValue({ treatment_approval: { intermediary_unit_price: '180.00' } })

      render(<TreatmentApprovalDetailScreen treatmentApprovalId={5} />)
      await screen.findByText('Aceite Lubricante Usado')

      // Los términos del Gestor y los técnicos se ven, pero no se editan.
      expect(screen.getByLabelText('Precio Unitario')).toBeDisabled()
      expect(screen.getByLabelText('Restricciones')).toBeDisabled()
      // Bloqueado también a la vista: mismo estilo que los Input deshabilitados
      // (antes los textarea se veían blancos, como editables).
      for (const label of ['Restricciones', 'Notas Técnicas', 'Descripción Detallada']) {
        expect(screen.getByLabelText(label).className).toContain('disabled:bg-input/50')
        expect(screen.getByLabelText(label).className).toContain('disabled:cursor-not-allowed')
      }

      fireEvent.change(screen.getByLabelText('Precio Unitario del Subgestor'), { target: { value: '180' } })
      fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }))

      await vi.waitFor(() => expect(updateTreatmentApprovalMock).toHaveBeenCalled())
      const payload = updateTreatmentApprovalMock.mock.calls[0][1]
      expect(payload).toMatchObject({ intermediary_unit_price: 180, intermediary_currency: 'COP', intermediary_billing_unit: 'KG' })
      for (const key of ['unit_price', 'currency', 'restrictions', 'requires_sds', 'technical_notes', 'valid_from']) {
        expect(payload).not.toHaveProperty(key)
      }
    })

    test('el Gestor con solo la capacidad técnica guarda únicamente los términos técnicos', async () => {
      fetchTreatmentApprovalMock.mockResolvedValue({
        treatment_approval: baseDetail({ can_evaluate_commercial: false }),
      })
      updateTreatmentApprovalMock.mockResolvedValue({ treatment_approval: {} })

      render(<TreatmentApprovalDetailScreen treatmentApprovalId={5} />)
      await screen.findByText('Aceite Lubricante Usado')

      expect(screen.getByLabelText('Precio Unitario')).toBeDisabled()
      fireEvent.change(screen.getByLabelText('Restricciones'), { target: { value: 'Máximo 500 kg/mes' } })
      fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }))

      await vi.waitFor(() => expect(updateTreatmentApprovalMock).toHaveBeenCalled())
      const payload = updateTreatmentApprovalMock.mock.calls[0][1]
      expect(payload).toMatchObject({ restrictions: 'Máximo 500 kg/mes', requires_sds: false })
      expect(payload).not.toHaveProperty('currency')
      expect(payload).not.toHaveProperty('intermediary_currency')
    })

    test('los términos técnicos quedan bloqueados cuando la técnica del Gestor ya es final', async () => {
      fetchTreatmentApprovalMock.mockResolvedValue({
        treatment_approval: baseDetail({ technical_status: 'APPROVED', pending_technical: [] }),
      })

      render(<TreatmentApprovalDetailScreen treatmentApprovalId={5} />)
      await screen.findByText('Aceite Lubricante Usado')

      expect(screen.getByLabelText('Restricciones')).toBeDisabled()
      expect(screen.getByLabelText('Precio Unitario')).toBeEnabled()
    })

    test('el Gestor no recibe los términos del Subgestor: no se muestra esa sección', async () => {
      fetchTreatmentApprovalMock.mockResolvedValue({
        treatment_approval: baseDetail({
          technical_status: 'APPROVED',
          forwarded_by_organization_id: 9,
          forwarded_by_organization: { id: 9, legal_name: 'LogVerde SAS' },
          pending_technical: ['INTERMEDIARY'],
        }),
      })

      render(<TreatmentApprovalDetailScreen treatmentApprovalId={5} />)
      await screen.findByText('Aceite Lubricante Usado')

      expect(screen.queryByRole('region', { name: 'Evaluación comercial del Subgestor' })).not.toBeInTheDocument()
      expect(screen.queryByLabelText('Precio Unitario del Subgestor')).not.toBeInTheDocument()
      expect(screen.getByText('Falta la aprobación técnica del Subgestor.')).toBeInTheDocument()
    })
  })

  describe('spec 008 -- vista del Generador (R6)', () => {
    test('con la técnica del Subgestor pendiente muestra "En evaluación del Subgestor" y ninguna acción', async () => {
      currentUser = { id: 7, is_platform_staff: false, permissions: ['treatment_approvals.read'], tenant_organization_id: 1 }
      fetchTreatmentApprovalMock.mockResolvedValue({
        treatment_approval: baseDetail({
          technical_status: 'PENDING',
          technical_stage: 'INTERMEDIARY',
          commercial_status: 'QUOTED',
          organization: { id: 9, legal_name: 'LogVerde SAS' },
          can_evaluate_technical: false,
          can_evaluate_commercial: false,
          pending_technical: undefined,
        }),
      })

      render(<TreatmentApprovalDetailScreen treatmentApprovalId={5} />)
      await screen.findByText('Aceite Lubricante Usado')

      expect(screen.getByText('En evaluación del Subgestor')).toBeInTheDocument()
      expect(screen.getByText('Evaluación técnica')).toBeInTheDocument()
      expect(screen.getByText('Evaluación comercial')).toBeInTheDocument()
      expect(screen.getByText('Cotizado')).toBeInTheDocument()
      expect(screen.queryByRole('button', { name: /Aprobar|Rechazar|Cotizar|Negociar|Guardar/ })).not.toBeInTheDocument()
    })
  })
  // Corrección de seguridad A2 (spec 006, FR-013): del lado del Generador, con
  // intermediario, el backend no envía `branch_treatment`, `branch_treatment_id`,
  // `organization_id` ni `*_approved_by`; envía `organization` = el Subgestor y
  // `treatment: {id, name}`. La sede del Gestor oculto no se muestra.
  test('evaluación enmascarada para el Generador: tratamiento desde `treatment`, sin sede', async () => {
    currentUser = {
      id: 9,
      is_platform_staff: false,
      permissions: ['treatment_approvals.read'],
      tenant_organization_id: 1,
    }
    const masked: Record<string, unknown> = baseDetail({
      organization: { id: 9, legal_name: 'Intermedia S.A.S.' },
      treatment: { id: 3, name: 'Incineración' },
    })
    delete masked.branch_treatment
    delete masked.branch_treatment_id
    delete masked.organization_id
    delete masked.technical_approved_by
    delete masked.commercial_approved_by
    fetchTreatmentApprovalMock.mockResolvedValue({ treatment_approval: masked })

    render(<TreatmentApprovalDetailScreen treatmentApprovalId={5} />)

    expect(await screen.findByText('Incineración')).toBeInTheDocument()
    expect(screen.getAllByText(/Intermedia S\.A\.S\./).length).toBeGreaterThan(0)
    expect(screen.queryByText('Planta Norte')).not.toBeInTheDocument()
    expect(screen.queryByText('Sede del Tratamiento')).not.toBeInTheDocument()
    expect(screen.queryByText(/EcoGestor/)).not.toBeInTheDocument()
  })
})
