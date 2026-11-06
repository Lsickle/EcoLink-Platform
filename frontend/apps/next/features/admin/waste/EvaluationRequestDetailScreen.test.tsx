import { act, fireEvent, render, screen } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { ApiValidationError } from 'app/features/admin/api'
import { EvaluationRequestDetailScreen } from './EvaluationRequestDetailScreen'

const fetchEvaluationRequestMock = vi.fn()
const assignEvaluationRequestTreatmentMock = vi.fn()
const fetchBranchTreatmentsMock = vi.fn()
const forwardEvaluationRequestMock = vi.fn()
const declineEvaluationRequestMock = vi.fn()
const fetchSubgestorGestorRelationshipsMock = vi.fn()
const fetchAvailableBranchTreatmentsMock = vi.fn()
const createDelegatedTreatmentApprovalMock = vi.fn()
const pushMock = vi.fn()

vi.mock('app/features/admin/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/api')>()
  return {
    ...actual,
    fetchEvaluationRequest: (...args: unknown[]) => fetchEvaluationRequestMock(...args),
    assignEvaluationRequestTreatment: (...args: unknown[]) => assignEvaluationRequestTreatmentMock(...args),
    fetchBranchTreatments: (...args: unknown[]) => fetchBranchTreatmentsMock(...args),
    forwardEvaluationRequest: (...args: unknown[]) => forwardEvaluationRequestMock(...args),
    declineEvaluationRequest: (...args: unknown[]) => declineEvaluationRequestMock(...args),
    fetchSubgestorGestorRelationships: (...args: unknown[]) => fetchSubgestorGestorRelationshipsMock(...args),
    fetchAvailableBranchTreatments: (...args: unknown[]) => fetchAvailableBranchTreatmentsMock(...args),
    createDelegatedTreatmentApproval: (...args: unknown[]) => createDelegatedTreatmentApprovalMock(...args),
  }
})

vi.mock('next/navigation', () => ({
  useRouter: () => ({ push: pushMock }),
}))

let currentUser: { id: number; is_platform_staff: boolean; tenant_organization_id: number | null; permissions: string[] } = {
  id: 5,
  is_platform_staff: false,
  tenant_organization_id: 3,
  permissions: ['treatment_approvals.read', 'treatment_approvals.evaluate'],
}

vi.mock('app/provider/auth', () => ({
  useAuth: () => ({ user: currentUser, isLoading: false, refresh: vi.fn(), logout: vi.fn() }),
  useRequireAuth: () => ({ isAuthorized: true, user: currentUser, isLoading: false }),
}))

function detail(overrides: Partial<Record<string, unknown>> = {}) {
  return {
    id: 70,
    uuid: 'er-70',
    waste_id: 20,
    requested_by_organization: { id: 1, legal_name: 'Hospital San José' },
    recipient_organization: { id: 3, legal_name: 'EcoTrata S.A.S.' },
    recipient_role: 'GESTOR',
    parent_request_id: null,
    status: 'PENDING',
    waste_treatment_approval_id: null,
    decline_reason: null,
    declined_at: null,
    created_at: '2026-11-06T10:00:00Z',
    waste: {
      id: 20,
      code: 'RES-0001',
      name: 'Aceite Lubricante Usado',
      description: 'Aceite de motor',
      status: 'REV',
      quantity: '85.00',
      organization: { id: 1, legal_name: 'Hospital San José' },
      waste_category: { id: 1, name: 'Industrial' },
      physical_state: { id: 1, name: 'Líquido' },
      measurement_unit: { id: 1, code: 'KG', name: 'Kilogramo' },
      generation_frequency: { id: 1, name: 'Mensual' },
      waste_stream_assignments: [
        { id: 1, waste_stream_id: 1, is_primary: true, waste_stream: { id: 1, code: 'Y8', name: 'Aceites minerales', tipo: 'Y' } },
      ],
      waste_un_codes: [{ id: 1, un_code_id: 5, is_primary: true, un_code: { id: 5, code: 'UN3082', name: 'Peligroso ambiental' } }],
      waste_hazard_characteristics: [
        { id: 1, hazard_characteristic_id: 2, hazard_characteristic: { id: 2, code: 'TOXICO', name: 'Tóxico' } },
      ],
      files: [{ id: 900, original_filename: 'sds-aceite.pdf', file_category: 'SDS' }],
    },
    ...overrides,
  }
}

// `abilities` las calcula el backend (contracts/api.md, 2026-11-05); el cliente
// no deduce permisos.
const ASSIGNABLE = { can_assign: true, can_forward: false, can_decline: true, can_register_delegated: false }
const READ_ONLY = { can_assign: false, can_forward: false, can_decline: false, can_register_delegated: false }

// Spec 006, FR-019 (T027c): tratamientos PROPIOS vía `available?own_only=1`,
// con la compatibilidad como recomendación (el backend ya devuelve solo activos).
function ownTreatments() {
  return {
    branch_treatments: [
      { id: 10, treatment_name: 'Incineración', organization_name: 'EcoTrata S.A.S.', branch_name: 'Planta Norte', max_capacity: null, capacity_unit: 'KG', compatibility: 'match' },
      { id: 12, treatment_name: 'Compostaje', organization_name: 'EcoTrata S.A.S.', branch_name: 'Planta Sur', max_capacity: null, capacity_unit: 'KG', compatibility: 'mismatch' },
      { id: 13, treatment_name: 'Coprocesamiento', organization_name: 'EcoTrata S.A.S.', branch_name: 'Planta Este', max_capacity: null, capacity_unit: 'KG', compatibility: 'unrestricted' },
    ],
  }
}

async function chooseTreatment(name: RegExp) {
  await act(async () => {
    fireEvent.click(screen.getByRole('combobox', { name: /Tratamiento de sede/ }))
  })
  const option = await screen.findByRole('option', { name })
  await act(async () => {
    fireEvent.pointerDown(option)
    fireEvent.click(option)
  })
}

// Spec 006, US2 (FR-006, FR-007): el Gestor destinatario revisa el residuo y
// asigna un tratamiento de una sede propia.
describe('EvaluationRequestDetailScreen', () => {
  beforeEach(() => {
    currentUser = {
      id: 5,
      is_platform_staff: false,
      tenant_organization_id: 3,
      permissions: ['treatment_approvals.read', 'treatment_approvals.evaluate'],
    }
    fetchEvaluationRequestMock.mockResolvedValue({ evaluation_request: detail(), abilities: ASSIGNABLE })
    fetchAvailableBranchTreatmentsMock.mockResolvedValue(ownTreatments())
  })

  afterEach(() => {
    vi.clearAllMocks()
  })

  test('muestra los datos técnicos del residuo', async () => {
    render(<EvaluationRequestDetailScreen evaluationRequestId={70} />)

    expect(await screen.findByText('Aceite Lubricante Usado')).toBeInTheDocument()
    expect(fetchEvaluationRequestMock).toHaveBeenCalledWith(70)
    expect(screen.getByText('Pendiente de asignar tratamiento')).toBeInTheDocument()
    expect(screen.getByText(/Y8/)).toBeInTheDocument()
    expect(screen.getByText(/UN3082/)).toBeInTheDocument()
    expect(screen.getByText('Tóxico')).toBeInTheDocument()
    expect(screen.getByText('85.00 KG')).toBeInTheDocument()
    expect(screen.getByText('Industrial')).toBeInTheDocument()
    expect(screen.getByText('sds-aceite.pdf')).toBeInTheDocument()
  })

  test('el Gestor elige un tratamiento propio activo y lo asigna', async () => {
    assignEvaluationRequestTreatmentMock.mockResolvedValue({ treatment_approval: { id: 300 } })
    fetchEvaluationRequestMock
      .mockResolvedValueOnce({ evaluation_request: detail(), abilities: ASSIGNABLE })
      .mockResolvedValue({
        evaluation_request: detail({ status: 'ASSIGNED', waste_treatment_approval_id: 300 }),
        abilities: READ_ONLY,
      })
    render(<EvaluationRequestDetailScreen evaluationRequestId={70} />)
    await screen.findByText('Aceite Lubricante Usado')

    expect(screen.getByRole('button', { name: 'Asignar tratamiento' })).toBeDisabled()
    await chooseTreatment(/Incineración/)
    expect(fetchAvailableBranchTreatmentsMock).toHaveBeenCalledWith(
      expect.objectContaining({ ownOnly: true, wasteId: 20, wasteStreamIds: [1], unCodeIds: [5] })
    )
    expect(fetchBranchTreatmentsMock).not.toHaveBeenCalled()
    fireEvent.click(screen.getByRole('button', { name: 'Asignar tratamiento' }))

    await vi.waitFor(() => expect(assignEvaluationRequestTreatmentMock).toHaveBeenCalledWith(70, 10))
    expect(await screen.findByRole('status')).toHaveTextContent(/la evaluación quedó creada/i)
    expect(await screen.findByText('Tratamiento asignado')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Ver evaluación' })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Asignar tratamiento' })).not.toBeInTheDocument()
  })

  // FR-019: la compatibilidad es solo una recomendación y nunca bloquea.
  test('muestra la compatibilidad de cada tratamiento como recomendación y permite asignar uno que no coincide', async () => {
    assignEvaluationRequestTreatmentMock.mockResolvedValue({ evaluation_request: detail(), treatment_approval: { id: 301 } })
    render(<EvaluationRequestDetailScreen evaluationRequestId={70} />)
    await screen.findByText('Aceite Lubricante Usado')

    expect(
      await screen.findByText('Recomendación según las corrientes registradas en el tratamiento; no impide asignarlo')
    ).toBeInTheDocument()
    await act(async () => {
      fireEvent.click(screen.getByRole('combobox', { name: /Tratamiento de sede/ }))
    })
    expect(await screen.findByRole('option', { name: /Incineración.*Compatible/ })).toBeInTheDocument()
    expect(screen.getByRole('option', { name: /Coprocesamiento.*Sin restricción/ })).toBeInTheDocument()
    const mismatch = screen.getByRole('option', { name: /Compostaje.*No coincide/ })
    await act(async () => {
      fireEvent.pointerDown(mismatch)
      fireEvent.click(mismatch)
    })
    fireEvent.click(screen.getByRole('button', { name: 'Asignar tratamiento' }))

    await vi.waitFor(() => expect(assignEvaluationRequestTreatmentMock).toHaveBeenCalledWith(70, 12))
  })

  test('muestra el 422 del backend', async () => {
    assignEvaluationRequestTreatmentMock.mockRejectedValue(
      new ApiValidationError('Datos inválidos.', {
        branch_treatment_id: ['El tratamiento no puede tratar este residuo.'],
      })
    )
    render(<EvaluationRequestDetailScreen evaluationRequestId={70} />)
    await screen.findByText('Aceite Lubricante Usado')

    await chooseTreatment(/Incineración/)
    fireEvent.click(screen.getByRole('button', { name: 'Asignar tratamiento' }))

    expect(await screen.findByText('El tratamiento no puede tratar este residuo.')).toBeInTheDocument()
  })

  // El backend decide quién asigna (`abilities.can_assign`): aunque el usuario
  // sea del Gestor destinatario y tenga `treatment_approvals.evaluate`, con
  // can_assign false no se ofrece.
  test('con abilities.can_assign false no se ofrece asignar ni se piden tratamientos', async () => {
    fetchEvaluationRequestMock.mockResolvedValue({ evaluation_request: detail(), abilities: READ_ONLY })
    render(<EvaluationRequestDetailScreen evaluationRequestId={70} />)
    await screen.findByText('Aceite Lubricante Usado')

    expect(screen.queryByRole('button', { name: 'Asignar tratamiento' })).not.toBeInTheDocument()
    expect(fetchAvailableBranchTreatmentsMock).not.toHaveBeenCalled()
  })

  // Y al revés: el cliente no vuelve a filtrar por organización ni permisos.
  test('con abilities.can_assign true se ofrece asignar sin deducir nada del usuario', async () => {
    currentUser = { ...currentUser, tenant_organization_id: 999, permissions: [] }
    render(<EvaluationRequestDetailScreen evaluationRequestId={70} />)
    await screen.findByText('Aceite Lubricante Usado')

    expect(screen.getByRole('button', { name: 'Asignar tratamiento' })).toBeInTheDocument()
    await vi.waitFor(() => expect(fetchAvailableBranchTreatmentsMock).toHaveBeenCalled())
  })

  test('una solicitud ya asignada enlaza a su evaluación', async () => {
    fetchEvaluationRequestMock.mockResolvedValue({
      evaluation_request: detail({ status: 'ASSIGNED', waste_treatment_approval_id: 300 }),
      abilities: READ_ONLY,
    })
    render(<EvaluationRequestDetailScreen evaluationRequestId={70} />)
    await screen.findByText('Aceite Lubricante Usado')

    fireEvent.click(screen.getByRole('button', { name: 'Ver evaluación' }))
    expect(pushMock).toHaveBeenCalledWith('/admin/treatment-approvals/300')
    expect(screen.queryByRole('button', { name: 'Asignar tratamiento' })).not.toBeInTheDocument()
  })

  test('muestra el error si no se puede cargar la solicitud', async () => {
    fetchEvaluationRequestMock.mockRejectedValue(new Error('No autorizado.'))
    render(<EvaluationRequestDetailScreen evaluationRequestId={70} />)

    expect(await screen.findByText('No autorizado.')).toBeInTheDocument()
  })
  // Spec 006, etapa 2. Las acciones dependen de `abilities` (backend).
  describe('Subgestor destinatario (T019/T020)', () => {
    const SUBGESTOR = { can_assign: false, can_forward: true, can_decline: true, can_register_delegated: true }

    function relationships() {
      return {
        data: [
          {
            id: 1, uuid: 'sg-1', subgestor_organization_id: 9, gestor_organization_id: 7, is_active: true,
            gestor_organization: { id: 7, legal_name: 'Gestor Plataforma S.A.S.', is_reference_gestor: false },
          },
          {
            id: 2, uuid: 'sg-2', subgestor_organization_id: 9, gestor_organization_id: 8, is_active: true,
            gestor_organization: { id: 8, legal_name: 'Gestor Externo S.A.S.', is_reference_gestor: true },
          },
        ],
        current_page: 1, last_page: 1, total: 2, per_page: 100,
      }
    }

    beforeEach(() => {
      fetchEvaluationRequestMock.mockResolvedValue({
        evaluation_request: detail({ recipient_role: 'SUBGESTOR', recipient_organization: { id: 9, legal_name: 'Intermedia S.A.S.' } }),
        abilities: SUBGESTOR,
      })
      fetchSubgestorGestorRelationshipsMock.mockResolvedValue(relationships())
    })

    async function chooseGestor(name: RegExp) {
      await act(async () => {
        fireEvent.click(screen.getByRole('combobox', { name: /Gestor destinatario/ }))
      })
      const option = await screen.findByRole('option', { name })
      await act(async () => {
        fireEvent.pointerDown(option)
        fireEvent.click(option)
      })
    }

    test('reenvía a un Gestor vinculado que opera en EcoLink', async () => {
      forwardEvaluationRequestMock.mockResolvedValue({ evaluation_request: detail({ status: 'FORWARDED' }) })
      render(<EvaluationRequestDetailScreen evaluationRequestId={70} />)
      await screen.findByText('Aceite Lubricante Usado')

      expect(fetchSubgestorGestorRelationshipsMock).toHaveBeenCalledWith(expect.objectContaining({ activeOnly: true }))
      expect(screen.getByRole('button', { name: 'Reenviar' })).toBeDisabled()
      await chooseGestor(/Gestor Plataforma/)
      fireEvent.click(screen.getByRole('button', { name: 'Reenviar' }))

      await vi.waitFor(() => expect(forwardEvaluationRequestMock).toHaveBeenCalledWith(70, 7))
      expect(await screen.findByRole('status')).toHaveTextContent(/reenviada/i)
    })

    // Revisión de código: el selector trae TODAS las relaciones activas, no
    // solo la primera página.
    test('trae todas las páginas de Gestores vinculados', async () => {
      fetchSubgestorGestorRelationshipsMock.mockImplementation(async (params: { page?: number } = {}) =>
        params.page === 2
          ? {
              data: [
                { id: 3, uuid: 'sg-3', subgestor_organization_id: 9, gestor_organization_id: 12, is_active: true, gestor_organization: { id: 12, legal_name: 'Gestor Página Dos S.A.S.', is_reference_gestor: false } },
              ],
              current_page: 2, last_page: 2, total: 101, per_page: 100,
            }
          : { ...relationships(), current_page: 1, last_page: 2, total: 101 }
      )
      render(<EvaluationRequestDetailScreen evaluationRequestId={70} />)
      await screen.findByText('Aceite Lubricante Usado')

      await vi.waitFor(() =>
        expect(fetchSubgestorGestorRelationshipsMock).toHaveBeenCalledWith(expect.objectContaining({ activeOnly: true, page: 2 }))
      )
      await act(async () => {
        fireEvent.click(screen.getByRole('combobox', { name: /Gestor destinatario/ }))
      })
      expect(await screen.findByRole('option', { name: /Gestor Plataforma/ })).toBeInTheDocument()
      expect(screen.getByRole('option', { name: /Gestor Página Dos/ })).toBeInTheDocument()
    })

    test('un Gestor externo (sin usuarios en EcoLink) no se ofrece para reenviar', async () => {
      render(<EvaluationRequestDetailScreen evaluationRequestId={70} />)
      await screen.findByText('Aceite Lubricante Usado')

      await act(async () => {
        fireEvent.click(screen.getByRole('combobox', { name: /Gestor destinatario/ }))
      })
      await screen.findByRole('option', { name: /Gestor Plataforma/ })
      expect(screen.queryByRole('option', { name: /Gestor Externo/ })).not.toBeInTheDocument()
    })

    test('muestra el 422 al reenviar', async () => {
      forwardEvaluationRequestMock.mockRejectedValue(
        new ApiValidationError('Datos inválidos.', {
          gestor_organization_id: ['Ese Gestor no opera en EcoLink: registre la evaluación externa.'],
        })
      )
      render(<EvaluationRequestDetailScreen evaluationRequestId={70} />)
      await screen.findByText('Aceite Lubricante Usado')

      await chooseGestor(/Gestor Plataforma/)
      fireEvent.click(screen.getByRole('button', { name: 'Reenviar' }))

      expect(await screen.findByText('Ese Gestor no opera en EcoLink: registre la evaluación externa.')).toBeInTheDocument()
    })

    test('registra la evaluación externa enlazando la solicitud', async () => {
      fetchAvailableBranchTreatmentsMock.mockResolvedValue({
        branch_treatments: [
          { id: 40, treatment_name: 'Coprocesamiento', organization_name: 'Gestor Externo S.A.S.', branch_name: 'Planta Sur', max_capacity: null, capacity_unit: 'KG' },
        ],
      })
      createDelegatedTreatmentApprovalMock.mockResolvedValue({ treatment_approval: { id: 500 } })
      render(<EvaluationRequestDetailScreen evaluationRequestId={70} />)
      await screen.findByText('Aceite Lubricante Usado')

      fireEvent.click(screen.getByRole('button', { name: 'Registrar evaluación externa' }))
      fireEvent.click(await screen.findByRole('button', { name: /Coprocesamiento/ }))
      fireEvent.change(screen.getByLabelText('Resultado de la evaluación'), { target: { value: 'Apto para coprocesar' } })
      fireEvent.click(screen.getByRole('button', { name: 'Registrar' }))

      await vi.waitFor(() =>
        expect(createDelegatedTreatmentApprovalMock).toHaveBeenCalledWith(20, {
          branch_treatment_id: 40,
          technical_notes: 'Apto para coprocesar',
          evaluation_request_id: 70,
        })
      )
      expect(fetchAvailableBranchTreatmentsMock).toHaveBeenCalledWith(
        expect.objectContaining({ delegatedOnly: true, wasteStreamIds: [1], unCodeIds: [5] })
      )
    })

    test('sin abilities de Subgestor no se ofrecen reenviar ni la evaluación externa', async () => {
      fetchEvaluationRequestMock.mockResolvedValue({ evaluation_request: detail(), abilities: READ_ONLY })
      render(<EvaluationRequestDetailScreen evaluationRequestId={70} />)
      await screen.findByText('Aceite Lubricante Usado')

      expect(screen.queryByRole('button', { name: 'Reenviar' })).not.toBeInTheDocument()
      expect(screen.queryByRole('button', { name: 'Registrar evaluación externa' })).not.toBeInTheDocument()
      expect(fetchSubgestorGestorRelationshipsMock).not.toHaveBeenCalled()
    })
  })

  describe('Declinar (T025)', () => {
    test('exige motivo y llama a declineEvaluationRequest', async () => {
      declineEvaluationRequestMock.mockResolvedValue({ evaluation_request: detail({ status: 'DECLINED' }) })
      fetchEvaluationRequestMock
        .mockResolvedValueOnce({ evaluation_request: detail(), abilities: ASSIGNABLE })
        .mockResolvedValue({ evaluation_request: detail({ status: 'DECLINED', decline_reason: 'No tratamos aceites' }), abilities: READ_ONLY })
      render(<EvaluationRequestDetailScreen evaluationRequestId={70} />)
      await screen.findByText('Aceite Lubricante Usado')

      fireEvent.click(screen.getByRole('button', { name: 'Declinar' }))
      expect(screen.getByText('Motivo', { selector: 'label' })).toHaveAttribute('data-required')
      expect(screen.getByRole('button', { name: 'Confirmar' })).toBeDisabled()
      fireEvent.change(screen.getByLabelText('Motivo'), { target: { value: 'No tratamos aceites' } })
      fireEvent.click(screen.getByRole('button', { name: 'Confirmar' }))

      await vi.waitFor(() => expect(declineEvaluationRequestMock).toHaveBeenCalledWith(70, 'No tratamos aceites'))
      expect(await screen.findByText('Declinada')).toBeInTheDocument()
      expect(screen.getByText(/No tratamos aceites/)).toBeInTheDocument()
      expect(screen.queryByRole('button', { name: 'Declinar' })).not.toBeInTheDocument()
    })

    test('muestra el 422 al declinar', async () => {
      declineEvaluationRequestMock.mockRejectedValue(
        new ApiValidationError('Datos inválidos.', { reason: ['El motivo no puede superar 1000 caracteres.'] })
      )
      render(<EvaluationRequestDetailScreen evaluationRequestId={70} />)
      await screen.findByText('Aceite Lubricante Usado')

      fireEvent.click(screen.getByRole('button', { name: 'Declinar' }))
      fireEvent.change(screen.getByLabelText('Motivo'), { target: { value: 'x' } })
      fireEvent.click(screen.getByRole('button', { name: 'Confirmar' }))

      expect(await screen.findByText('El motivo no puede superar 1000 caracteres.')).toBeInTheDocument()
    })

    test('sin can_decline no aparece', async () => {
      fetchEvaluationRequestMock.mockResolvedValue({ evaluation_request: detail(), abilities: READ_ONLY })
      render(<EvaluationRequestDetailScreen evaluationRequestId={70} />)
      await screen.findByText('Aceite Lubricante Usado')

      expect(screen.queryByRole('button', { name: 'Declinar' })).not.toBeInTheDocument()
    })
  })
  // Prueba en navegador (2026-11-06): tras reenviar, la insignia seguía en
  // "Pendiente" y los controles visibles hasta recargar. El detalle debe
  // reflejar la respuesta del POST de inmediato y ocultar las acciones,
  // aunque la recarga del detalle tarde.
  describe('el detalle se actualiza tras cada acción', () => {
    const SUBGESTOR = { can_assign: false, can_forward: true, can_decline: true, can_register_delegated: true }

    beforeEach(() => {
      fetchSubgestorGestorRelationshipsMock.mockResolvedValue({
        data: [
          { id: 1, uuid: 'sg-1', subgestor_organization_id: 9, gestor_organization_id: 7, is_active: true, gestor_organization: { id: 7, legal_name: 'Gestor Plataforma S.A.S.' } },
        ],
        current_page: 1, last_page: 1, total: 1, per_page: 100,
      })
    })

    test('Reenviar: muestra "Reenviada" y oculta los controles sin esperar la recarga', async () => {
      fetchEvaluationRequestMock
        .mockResolvedValueOnce({ evaluation_request: detail({ recipient_role: 'SUBGESTOR' }), abilities: SUBGESTOR })
        // La recarga queda colgada: la pantalla no puede depender de ella.
        .mockReturnValue(new Promise(() => {}))
      forwardEvaluationRequestMock.mockResolvedValue({
        evaluation_request: { ...detail({ recipient_role: 'SUBGESTOR', status: 'FORWARDED' }), waste: { id: 20, code: 'RES-0001', name: 'Aceite Lubricante Usado' } },
      })
      render(<EvaluationRequestDetailScreen evaluationRequestId={70} />)
      await screen.findByText('Aceite Lubricante Usado')

      await act(async () => {
        fireEvent.click(screen.getByRole('combobox', { name: /Gestor destinatario/ }))
      })
      const option = await screen.findByRole('option', { name: /Gestor Plataforma/ })
      await act(async () => {
        fireEvent.pointerDown(option)
        fireEvent.click(option)
      })
      fireEvent.click(screen.getByRole('button', { name: 'Reenviar' }))

      expect(await screen.findByText('Reenviada')).toBeInTheDocument()
      expect(screen.queryByRole('button', { name: 'Reenviar' })).not.toBeInTheDocument()
      expect(screen.queryByRole('button', { name: 'Declinar' })).not.toBeInTheDocument()
      expect(screen.queryByRole('button', { name: 'Registrar evaluación externa' })).not.toBeInTheDocument()
      // Los datos técnicos del residuo se conservan.
      expect(screen.getByText('Tóxico')).toBeInTheDocument()
      // Y además se vuelve a pedir el detalle para traer las abilities reales.
      expect(fetchEvaluationRequestMock).toHaveBeenCalledTimes(2)
    })

    test('Declinar: muestra "Declinada" y oculta los controles sin esperar la recarga', async () => {
      fetchEvaluationRequestMock
        .mockResolvedValueOnce({ evaluation_request: detail(), abilities: ASSIGNABLE })
        .mockReturnValue(new Promise(() => {}))
      declineEvaluationRequestMock.mockResolvedValue({
        evaluation_request: { ...detail({ status: 'DECLINED', decline_reason: 'No tratamos aceites' }), waste: { id: 20, code: 'RES-0001', name: 'Aceite Lubricante Usado' } },
      })
      render(<EvaluationRequestDetailScreen evaluationRequestId={70} />)
      await screen.findByText('Aceite Lubricante Usado')

      fireEvent.click(screen.getByRole('button', { name: 'Declinar' }))
      fireEvent.change(screen.getByLabelText('Motivo'), { target: { value: 'No tratamos aceites' } })
      fireEvent.click(screen.getByRole('button', { name: 'Confirmar' }))

      expect(await screen.findByText('Declinada')).toBeInTheDocument()
      expect(screen.queryByRole('button', { name: 'Declinar' })).not.toBeInTheDocument()
      expect(screen.queryByRole('button', { name: 'Asignar tratamiento' })).not.toBeInTheDocument()
    })
  })
  // Revisión de código (B2): una solicitud DECLINED llega con el residuo
  // reducido a {id, code, name}, sin datos técnicos. La pantalla muestra la
  // cabecera, el estado y el motivo, sin la sección técnica, y no se cae.
  test('abre una solicitud Declinada con la respuesta reducida del residuo', async () => {
    fetchEvaluationRequestMock.mockResolvedValue({
      evaluation_request: detail({
        status: 'DECLINED',
        decline_reason: 'No tratamos aceites',
        declined_at: '2026-11-06T12:00:00Z',
        waste: { id: 20, code: 'RES-0001', name: 'Aceite Lubricante Usado' },
      }),
      abilities: READ_ONLY,
    })
    render(<EvaluationRequestDetailScreen evaluationRequestId={70} />)

    expect(await screen.findByText('Aceite Lubricante Usado')).toBeInTheDocument()
    expect(screen.getByText('Declinada')).toBeInTheDocument()
    expect(screen.getByText(/No tratamos aceites/)).toBeInTheDocument()
    expect(screen.queryByText('Corrientes Y/A')).not.toBeInTheDocument()
    expect(screen.queryByText('Características de peligrosidad')).not.toBeInTheDocument()
  })
})
