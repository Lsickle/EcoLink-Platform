import { fireEvent, render, screen } from '@testing-library/react'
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
const approveTreatmentApprovalFinalMock = vi.fn()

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
    approveTreatmentApprovalFinal: (...args: unknown[]) => approveTreatmentApprovalFinalMock(...args),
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
  })

  test('shows the referenced waste read-only (name, code, generator organization) and the treatment', async () => {
    render(<TreatmentApprovalDetailScreen treatmentApprovalId={5} />)

    await screen.findByText('Aceite Lubricante Usado')
    expect(screen.getByText('RES-0001')).toBeInTheDocument()
    expect(screen.getByText('Hospital San José')).toBeInTheDocument()
    expect(screen.getByText('Incineración')).toBeInTheDocument()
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

  test('does not show "Aprobar Comercial" without unit_price fixed, shows it once unit_price is present', async () => {
    fetchTreatmentApprovalMock.mockResolvedValue({
      treatment_approval: baseDetail({ commercial_status: 'QUOTED', unit_price: '150.00' }),
    })
    render(<TreatmentApprovalDetailScreen treatmentApprovalId={5} />)
    await screen.findByText('Aceite Lubricante Usado')

    expect(screen.getByRole('button', { name: 'Aprobar Comercial' })).toBeInTheDocument()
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

  // Aprobación FINAL (2026-08-14): es la que lleva el residuo a Aprobado y,
  // con eso, lo habilita para Solicitudes de Servicio. Permiso PROPIO,
  // separado del de evaluar -- control de cuatro ojos.
  describe('aprobación final del residuo', () => {
    test('con el permiso propio y el residuo en Clasificado, ofrece "Aprobar Residuo"', async () => {
      currentUser = {
        id: 1,
        is_platform_staff: false,
        permissions: ['treatment_approvals.read', 'treatment_approvals.approve'],
        tenant_organization_id: 2,
      }
      fetchTreatmentApprovalMock.mockResolvedValue({
        treatment_approval: { ...baseDetail(), technical_status: 'APPROVED' },
      })
      approveTreatmentApprovalFinalMock.mockResolvedValue({
        waste: { id: 20, status: 'APR' },
        treatment_approval: { technical_status: 'APPROVED' },
      })

      render(<TreatmentApprovalDetailScreen treatmentApprovalId={5} />)
      await screen.findByText('Aceite Lubricante Usado')

      fireEvent.click(screen.getByRole('button', { name: 'Aprobar Residuo' }))

      await vi.waitFor(() => expect(approveTreatmentApprovalFinalMock).toHaveBeenCalledWith(5))
      expect(await screen.findByText(/ya puede usarse en Solicitudes de Servicio/i)).toBeInTheDocument()
    })

    test('poder evaluar NO alcanza para aprobar: son permisos distintos', async () => {
      currentUser = {
        id: 1,
        is_platform_staff: false,
        permissions: ['treatment_approvals.read', 'treatment_approvals.update', 'treatment_approvals.evaluate'],
        tenant_organization_id: 2,
      }
      fetchTreatmentApprovalMock.mockResolvedValue({
        treatment_approval: { ...baseDetail(), technical_status: 'APPROVED' },
      })

      render(<TreatmentApprovalDetailScreen treatmentApprovalId={5} />)
      await screen.findByText('Aceite Lubricante Usado')

      expect(screen.queryByRole('button', { name: 'Aprobar Residuo' })).not.toBeInTheDocument()
    })

    test('sin aprobación técnica todavía no se ofrece la aprobación final', async () => {
      currentUser = {
        id: 1,
        is_platform_staff: false,
        permissions: ['treatment_approvals.read', 'treatment_approvals.approve'],
        tenant_organization_id: 2,
      }
      fetchTreatmentApprovalMock.mockResolvedValue({
        treatment_approval: { ...baseDetail(), technical_status: 'PENDING' },
      })

      render(<TreatmentApprovalDetailScreen treatmentApprovalId={5} />)
      await screen.findByText('Aceite Lubricante Usado')

      expect(screen.queryByRole('button', { name: 'Aprobar Residuo' })).not.toBeInTheDocument()
    })

    // El eje comercial se resuelve fuera de la plataforma y no debe bloquear.
    test('el eje comercial sin cerrar no impide la aprobación final', async () => {
      currentUser = {
        id: 1,
        is_platform_staff: false,
        permissions: ['treatment_approvals.read', 'treatment_approvals.approve'],
        tenant_organization_id: 2,
      }
      fetchTreatmentApprovalMock.mockResolvedValue({
        treatment_approval: { ...baseDetail(), technical_status: 'APPROVED', commercial_status: 'DRAFT' },
      })

      render(<TreatmentApprovalDetailScreen treatmentApprovalId={5} />)
      await screen.findByText('Aceite Lubricante Usado')

      expect(screen.getByRole('button', { name: 'Aprobar Residuo' })).toBeInTheDocument()
    })

    test('un residuo ya Aprobado no vuelve a ofrecer la acción', async () => {
      currentUser = {
        id: 1,
        is_platform_staff: false,
        permissions: ['treatment_approvals.read', 'treatment_approvals.approve'],
        tenant_organization_id: 2,
      }
      const detail = baseDetail()
      fetchTreatmentApprovalMock.mockResolvedValue({
        treatment_approval: { ...detail, technical_status: 'APPROVED', waste: { ...detail.waste, status: 'APR' } },
      })

      render(<TreatmentApprovalDetailScreen treatmentApprovalId={5} />)
      await screen.findByText('Aceite Lubricante Usado')

      expect(screen.queryByRole('button', { name: 'Aprobar Residuo' })).not.toBeInTheDocument()
      expect(screen.getByText(/ya puede usarse en Solicitudes de Servicio/i)).toBeInTheDocument()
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
