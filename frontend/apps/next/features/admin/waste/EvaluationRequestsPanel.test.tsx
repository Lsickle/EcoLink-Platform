import { act, fireEvent, render, screen, within } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { EvaluationRequestsPanel } from './EvaluationRequestsPanel'

const fetchEvaluationRequestsMock = vi.fn()
const pushMock = vi.fn()

vi.mock('app/features/admin/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/api')>()
  return {
    ...actual,
    fetchEvaluationRequests: (...args: unknown[]) => fetchEvaluationRequestsMock(...args),
  }
})

vi.mock('next/navigation', () => ({
  useRouter: () => ({ push: pushMock }),
}))

function evaluationRequest(overrides: Partial<Record<string, unknown>> = {}) {
  return {
    id: 70,
    uuid: 'er-70',
    waste_id: 20,
    waste: { id: 20, code: 'RES-0001', name: 'Aceite Lubricante Usado' },
    requested_by_organization: { id: 1, legal_name: 'Hospital San José' },
    recipient_organization: { id: 3, legal_name: 'EcoTrata S.A.S.' },
    recipient_role: 'GESTOR',
    parent_request_id: null,
    status: 'PENDING',
    waste_treatment_approval_id: null,
    decline_reason: null,
    declined_at: null,
    created_at: '2026-11-06T10:00:00Z',
    ...overrides,
  }
}

function page(data: unknown[]) {
  return { data, current_page: 1, last_page: 1, total: data.length, per_page: 15 }
}

// Spec 006, US2 (FR-006): el Gestor ve la solicitud recibida como "pendiente de
// asignar tratamiento"; el Generador ve las que envió.
describe('EvaluationRequestsPanel', () => {
  beforeEach(() => {
    fetchEvaluationRequestsMock.mockResolvedValue(page([evaluationRequest()]))
  })

  afterEach(() => {
    vi.clearAllMocks()
  })

  test('lista las recibidas con "Pendiente de asignar tratamiento"', async () => {
    render(<EvaluationRequestsPanel />)

    const row = (await screen.findByText(/Aceite Lubricante Usado/)).closest('tr') as HTMLElement
    expect(fetchEvaluationRequestsMock).toHaveBeenCalledWith(expect.objectContaining({ scope: 'received', page: 1 }))
    expect(within(row).getByText('RES-0001', { exact: false })).toBeInTheDocument()
    expect(within(row).getByText('Hospital San José')).toBeInTheDocument()
    expect(within(row).getByText('Pendiente de asignar tratamiento')).toBeInTheDocument()
  })

  test('cambia a enviadas y muestra el destinatario', async () => {
    render(<EvaluationRequestsPanel />)
    await screen.findByText(/Aceite Lubricante Usado/)

    fireEvent.click(screen.getByRole('tab', { name: 'Enviadas' }))
    await act(async () => {})

    expect(fetchEvaluationRequestsMock).toHaveBeenLastCalledWith(expect.objectContaining({ scope: 'sent', page: 1 }))
    const row = (await screen.findByText(/Aceite Lubricante Usado/)).closest('tr') as HTMLElement
    expect(within(row).getByText('EcoTrata S.A.S.')).toBeInTheDocument()
    expect(within(row).getByText('Gestor')).toBeInTheDocument()
  })

  test('filtra por estado con opciones reales', async () => {
    render(<EvaluationRequestsPanel />)
    await screen.findByText(/Aceite Lubricante Usado/)

    fireEvent.click(screen.getByRole('combobox', { name: 'Filtrar solicitudes por estado' }))
    const option = await screen.findByRole('option', { name: 'Pendientes' })
    await act(async () => {
      fireEvent.pointerDown(option)
      fireEvent.click(option)
    })

    expect(fetchEvaluationRequestsMock).toHaveBeenLastCalledWith(
      expect.objectContaining({ scope: 'received', status: 'PENDING', page: 1 })
    )
  })

  test('abrir una fila lleva al detalle de la solicitud', async () => {
    render(<EvaluationRequestsPanel />)

    fireEvent.click(await screen.findByText(/Aceite Lubricante Usado/))

    expect(pushMock).toHaveBeenCalledWith('/admin/evaluation-requests/70')
  })

  test('estado vacío', async () => {
    fetchEvaluationRequestsMock.mockResolvedValue(page([]))
    render(<EvaluationRequestsPanel />)

    expect(await screen.findByText('No tiene solicitudes de evaluación recibidas.')).toBeInTheDocument()
  })

  test('muestra el error si no se puede cargar', async () => {
    fetchEvaluationRequestsMock.mockRejectedValue(new Error('Error del servidor.'))
    render(<EvaluationRequestsPanel />)

    expect(await screen.findByText('Error del servidor.')).toBeInTheDocument()
  })
})
