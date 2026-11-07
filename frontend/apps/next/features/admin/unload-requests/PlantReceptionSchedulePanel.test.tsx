// Zona fija (America/Bogota, UTC-5): las franjas viajan en UTC y se muestran
// y capturan en hora local. Se restaura al final para no afectar a otros
// archivos del mismo worker.
const originalTz = process.env.TZ
process.env.TZ = 'America/Bogota'

import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import { afterAll, afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { ApiValidationError, ConflictError, type AdminPlantReceptionSchedule } from 'app/features/admin/api'
import { PlantReceptionSchedulePanel } from './PlantReceptionSchedulePanel'

const fetchBranchLocationsMock = vi.fn()
const proposePlantReceptionScheduleMock = vi.fn()
const counterProposePlantReceptionScheduleMock = vi.fn()
const confirmPlantReceptionScheduleMock = vi.fn()
const reschedulePlantReceptionScheduleMock = vi.fn()

vi.mock('app/features/admin/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/api')>()
  return {
    ...actual,
    fetchBranchLocations: (...args: unknown[]) => fetchBranchLocationsMock(...args),
    proposePlantReceptionSchedule: (...args: unknown[]) => proposePlantReceptionScheduleMock(...args),
    counterProposePlantReceptionSchedule: (...args: unknown[]) => counterProposePlantReceptionScheduleMock(...args),
    confirmPlantReceptionSchedule: (...args: unknown[]) => confirmPlantReceptionScheduleMock(...args),
    reschedulePlantReceptionSchedule: (...args: unknown[]) => reschedulePlantReceptionScheduleMock(...args),
  }
})

afterAll(() => {
  if (originalTz === undefined) delete process.env.TZ
  else process.env.TZ = originalTz
})

function baseSchedule(overrides: Partial<Record<string, unknown>> = {}) {
  return {
    id: 77,
    uuid: 'prs-77',
    tenant_organization_id: 1,
    unload_request_id: 12,
    receiving_branch_id: 3,
    dock_location_id: 8,
    scheduled_date: '2026-07-23',
    scheduled_start_at: '2026-07-23T07:00:00Z',
    scheduled_end_at: '2026-07-23T10:00:00Z',
    proposed_by_role: 'RECEPTION_COORDINATOR',
    proposed_by_side: 'receiving',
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
    confirmed_at: null,
    status: 'PROPOSED',
    reschedule_reason: null,
    rejection_reason: null,
    version_number: 1,
    parent_schedule_id: null,
    is_active: true,
    dock_location: { id: 8, code: 'M3', name: 'Muelle 3' },
    ...overrides,
  } as unknown as AdminPlantReceptionSchedule
}

describe('PlantReceptionSchedulePanel', () => {
  beforeEach(() => {
    fetchBranchLocationsMock.mockResolvedValue({
      data: [{ id: 8, code: 'M3', name: 'Muelle 3', branch_id: 3, is_active: true, uuid: 'bl-8', tenant_organization_id: 1, created_at: '', updated_at: '' }],
      current_page: 1,
      last_page: 1,
      total: 1,
      per_page: 100,
    })
  })

  afterEach(() => {
    fetchBranchLocationsMock.mockReset()
    proposePlantReceptionScheduleMock.mockReset()
    counterProposePlantReceptionScheduleMock.mockReset()
    confirmPlantReceptionScheduleMock.mockReset()
    reschedulePlantReceptionScheduleMock.mockReset()
  })

  test('shows a note instead of the panel when the request is not Approved', async () => {
    render(
      <PlantReceptionSchedulePanel
        unloadRequestId={12}
        unloadRequestStatusCode="SUBMITTED"
        receivingBranchId={3}
        schedule={null}
        canManage
        onChanged={vi.fn()}
      />
    )

    expect(screen.getByText(/solo puede proponerse sobre una solicitud Aprobada/)).toBeInTheDocument()
  })

  test('shows "+ Programar Recepción" when Approved without an active schedule, and proposes', async () => {
    const onChanged = vi.fn()
    proposePlantReceptionScheduleMock.mockResolvedValue({ plant_reception_schedule: baseSchedule() })
    render(
      <PlantReceptionSchedulePanel
        unloadRequestId={12}
        unloadRequestStatusCode="APPROVED"
        receivingBranchId={3}
        schedule={null}
        canManage
        onChanged={onChanged}
      />
    )

    fireEvent.click(await screen.findByRole('button', { name: '+ Programar Recepción' }))
    expect(screen.getByText('Hora de Inicio', { selector: 'label' })).toHaveAttribute('data-required')
    expect(screen.getByLabelText('Hora de Inicio')).toHaveAttribute('aria-required', 'true')
    expect(screen.getByText('Hora de Fin Estimada', { selector: 'label' })).toHaveAttribute('data-required')
    // El día es el de la hora de inicio: un campo de fecha aparte podía contradecirla.
    expect(screen.queryByLabelText('Fecha de Recepción')).not.toBeInTheDocument()
    fireEvent.change(screen.getByLabelText('Hora de Inicio'), { target: { value: '2026-07-23T08:00' } })
    fireEvent.change(screen.getByLabelText('Hora de Fin Estimada'), { target: { value: '2026-07-23T10:00' } })
    fireEvent.click(screen.getByRole('button', { name: '✓ Confirmar Recepción' }))

    // 08:00 en Bogotá = 13:00Z.
    await waitFor(() =>
      expect(proposePlantReceptionScheduleMock).toHaveBeenCalledWith(12, {
        dock_location_id: undefined,
        scheduled_date: '2026-07-23',
        scheduled_start_at: '2026-07-23T13:00:00.000Z',
        scheduled_end_at: '2026-07-23T15:00:00.000Z',
      })
    )
    expect(onChanged).toHaveBeenCalled()
  })

  test('shows the original proposal and a "Contraproponer"/"Confirmar" pair when PROPOSED', async () => {
    render(
      <PlantReceptionSchedulePanel
        unloadRequestId={12}
        unloadRequestStatusCode="APPROVED"
        receivingBranchId={3}
        schedule={baseSchedule()}
        canManage
        onChanged={vi.fn()}
      />
    )

    expect(screen.getByText('Propuesta Original')).toBeInTheDocument()
    // Sin usernames: el rol de quien propuso.
    expect(screen.getByText('Planta receptora')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Contraproponer' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Confirmar' })).toBeInTheDocument()
    // Sin franja CONFIRMED todavía -- "Reprogramar" no aplica.
    expect(screen.queryByRole('button', { name: 'Reprogramar' })).not.toBeInTheDocument()
  })

  test('shows both slots (original + counter-proposal) when COUNTER_PROPOSED', async () => {
    render(
      <PlantReceptionSchedulePanel
        unloadRequestId={12}
        unloadRequestStatusCode="APPROVED"
        receivingBranchId={3}
        schedule={baseSchedule({
          status: 'COUNTER_PROPOSED',
          counter_proposed_date: '2026-07-24',
          counter_proposed_start_at: '2026-07-24T09:00:00Z',
          counter_proposed_end_at: '2026-07-24T11:00:00Z',
          counter_proposed_by_role: 'GENERATOR',
          counter_proposed_by_side: 'requesting',
        })}
        canManage
        onChanged={vi.fn()}
      />
    )

    expect(screen.getByText('Propuesta Original')).toBeInTheDocument()
    // "Contrapropuesta" aparece 2 veces (badge de estado + título del bloque).
    expect(screen.getAllByText('Contrapropuesta').length).toBeGreaterThanOrEqual(2)
    expect(screen.queryByText('Usuario #5')).not.toBeInTheDocument()
  })

  test('submits a counter-proposal', async () => {
    const onChanged = vi.fn()
    counterProposePlantReceptionScheduleMock.mockResolvedValue({ plant_reception_schedule: baseSchedule({ status: 'COUNTER_PROPOSED' }) })
    render(
      <PlantReceptionSchedulePanel
        unloadRequestId={12}
        unloadRequestStatusCode="APPROVED"
        receivingBranchId={3}
        schedule={baseSchedule()}
        canManage
        onChanged={onChanged}
      />
    )

    fireEvent.click(screen.getByRole('button', { name: 'Contraproponer' }))
    fireEvent.change(screen.getByLabelText('Hora de Inicio'), { target: { value: '2026-07-24T21:00' } })
    fireEvent.change(screen.getByLabelText('Hora de Fin Estimada'), { target: { value: '2026-07-24T23:00' } })
    fireEvent.click(screen.getByRole('button', { name: 'Contraproponer' }))

    // 21:00 en Bogotá ya es el 25 en UTC: el día que se manda es el local.
    await waitFor(() =>
      expect(counterProposePlantReceptionScheduleMock).toHaveBeenCalledWith(77, {
        counter_proposed_date: '2026-07-24',
        counter_proposed_start_at: '2026-07-25T02:00:00.000Z',
        counter_proposed_end_at: '2026-07-25T04:00:00.000Z',
      })
    )
    expect(onChanged).toHaveBeenCalled()
  })

  test('surfaces the backend 422 self-confirmation error clearly', async () => {
    confirmPlantReceptionScheduleMock.mockRejectedValue(
      new ApiValidationError('Error de validación.', {
        confirmed_by: ['No puede confirmar esta franja: pertenece a la misma organización que realizó la última propuesta.'],
      })
    )
    render(
      <PlantReceptionSchedulePanel
        unloadRequestId={12}
        unloadRequestStatusCode="APPROVED"
        receivingBranchId={3}
        schedule={baseSchedule()}
        canManage
        onChanged={vi.fn()}
      />
    )

    fireEvent.click(screen.getByRole('button', { name: 'Confirmar' }))

    expect(await screen.findByRole('alert')).toHaveTextContent(/No puede confirmar esta franja/)
  })

  test('shows "Reprogramar" only when CONFIRMED', async () => {
    render(
      <PlantReceptionSchedulePanel
        unloadRequestId={12}
        unloadRequestStatusCode="APPROVED"
        receivingBranchId={3}
        schedule={baseSchedule({ status: 'CONFIRMED', confirmed_at: '2026-07-20T12:00:00Z' })}
        canManage
        onChanged={vi.fn()}
      />
    )

    expect(screen.getByRole('button', { name: 'Reprogramar' })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Contraproponer' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Confirmar' })).not.toBeInTheDocument()
  })

  test('reschedules with the slot in UTC and the local day', async () => {
    reschedulePlantReceptionScheduleMock.mockResolvedValue({ plant_reception_schedule: baseSchedule() })
    render(
      <PlantReceptionSchedulePanel
        unloadRequestId={12}
        unloadRequestStatusCode="APPROVED"
        receivingBranchId={3}
        schedule={baseSchedule({ status: 'CONFIRMED', confirmed_at: '2026-07-20T12:00:00Z' })}
        canManage
        onChanged={vi.fn()}
      />
    )

    fireEvent.click(screen.getByRole('button', { name: 'Reprogramar' }))
    fireEvent.change(screen.getByLabelText('Hora de Inicio'), { target: { value: '2026-07-30T08:00' } })
    fireEvent.change(screen.getByLabelText('Hora de Fin Estimada'), { target: { value: '2026-07-30T09:30' } })
    fireEvent.change(screen.getByLabelText('Motivo de la Reprogramación'), { target: { value: 'Mantenimiento del muelle' } })
    fireEvent.click(screen.getAllByRole('button', { name: /Reprogramar/ }).at(-1)!)

    await waitFor(() =>
      expect(reschedulePlantReceptionScheduleMock).toHaveBeenCalledWith(
        77,
        expect.objectContaining({
          scheduled_date: '2026-07-30',
          scheduled_start_at: '2026-07-30T13:00:00.000Z',
          scheduled_end_at: '2026-07-30T14:30:00.000Z',
          reschedule_reason: 'Mantenimiento del muelle',
        })
      )
    )
  })

  test('rejects an end time that is not after the start time', async () => {
    render(
      <PlantReceptionSchedulePanel
        unloadRequestId={12}
        unloadRequestStatusCode="APPROVED"
        receivingBranchId={3}
        schedule={null}
        canManage
        onChanged={vi.fn()}
      />
    )

    fireEvent.click(await screen.findByRole('button', { name: '+ Programar Recepción' }))
    fireEvent.change(screen.getByLabelText('Hora de Inicio'), { target: { value: '2026-07-23T10:00' } })
    fireEvent.change(screen.getByLabelText('Hora de Fin Estimada'), { target: { value: '2026-07-23T09:00' } })
    fireEvent.click(screen.getByRole('button', { name: '✓ Confirmar Recepción' }))

    expect(await screen.findByText('La hora de fin debe ser posterior a la de inicio.')).toBeInTheDocument()
    expect(proposePlantReceptionScheduleMock).not.toHaveBeenCalled()
  })

  test('shows the slot in local time, not UTC', () => {
    render(
      <PlantReceptionSchedulePanel
        unloadRequestId={12}
        unloadRequestStatusCode="APPROVED"
        receivingBranchId={3}
        // 13:00Z-15:00Z = 08:00-10:00 en Bogotá. El día local es el 23 aunque
        // otra franja de la noche ya sea el 24 en UTC.
        schedule={baseSchedule({ scheduled_start_at: '2026-07-23T13:00:00Z', scheduled_end_at: '2026-07-23T15:00:00Z' })}
        canManage={false}
        onChanged={vi.fn()}
      />
    )

    expect(screen.getByText(/08:00.*–.*10:00/)).toBeInTheDocument()
    expect(screen.queryByText(/01:00/)).not.toBeInTheDocument()
    expect(screen.getByText('23/07/2026')).toBeInTheDocument()
  })

  test('shows the local day of a late-night slot', () => {
    render(
      <PlantReceptionSchedulePanel
        unloadRequestId={12}
        unloadRequestStatusCode="APPROVED"
        receivingBranchId={3}
        // 03:00Z del 24 = 22:00 del 23 en Bogotá.
        schedule={baseSchedule({
          scheduled_date: '2026-07-23',
          scheduled_start_at: '2026-07-24T03:00:00Z',
          scheduled_end_at: '2026-07-24T04:00:00Z',
        })}
        canManage={false}
        onChanged={vi.fn()}
      />
    )

    expect(screen.getByText('23/07/2026')).toBeInTheDocument()
    expect(screen.getByText(/10:00.*–.*11:00/)).toBeInTheDocument()
  })

  test('hides all management actions without permission', async () => {
    render(
      <PlantReceptionSchedulePanel
        unloadRequestId={12}
        unloadRequestStatusCode="APPROVED"
        receivingBranchId={3}
        schedule={baseSchedule()}
        canManage={false}
        onChanged={vi.fn()}
      />
    )

    expect(screen.queryByRole('button', { name: 'Contraproponer' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Confirmar' })).not.toBeInTheDocument()
  })
})

// Spec 009, decisión 14: el Subgestor de la US3 va del lado que pide, como el
// Generador. Confirma lo que propone el lado receptor, no lo de su propio lado.
// El backend expone el lado (`*_by_side`) y si es de quien mira (`*_by_me`);
// a quien no es personal de EcoLink ya no le llegan ids ni usernames.
describe('PlantReceptionSchedulePanel -- lado de quien mira (spec 009)', () => {
  beforeEach(() => {
    fetchBranchLocationsMock.mockResolvedValue({ data: [], current_page: 1, last_page: 1, total: 0, per_page: 100 })
  })

  afterEach(() => {
    fetchBranchLocationsMock.mockReset()
    confirmPlantReceptionScheduleMock.mockReset()
    counterProposePlantReceptionScheduleMock.mockReset()
    proposePlantReceptionScheduleMock.mockReset()
  })

  function renderPanel(
    schedule: AdminPlantReceptionSchedule | null,
    viewer: { side: 'REQUESTING' | 'RECEIVING' | 'STAFF'; sameOrganizationOnBothSides?: boolean },
    onChanged = vi.fn()
  ) {
    render(
      <PlantReceptionSchedulePanel
        unloadRequestId={12}
        unloadRequestStatusCode="APPROVED"
        receivingBranchId={3}
        schedule={schedule}
        canManage
        viewer={{ sameOrganizationOnBothSides: false, ...viewer }}
        onChanged={onChanged}
      />
    )
    return onChanged
  }

  const requestingProposal = (role: string, overrides: Record<string, unknown> = {}) =>
    baseSchedule({ proposed_by_role: role, proposed_by_side: 'requesting', proposed_by_me: false, ...overrides })

  const counterProposal = (overrides: Record<string, unknown> = {}) =>
    baseSchedule({
      status: 'COUNTER_PROPOSED',
      counter_proposed_date: '2026-07-24',
      counter_proposed_start_at: '2026-07-24T13:00:00Z',
      counter_proposed_end_at: '2026-07-24T15:00:00Z',
      counter_proposed_at: '2026-07-21T15:00:00Z',
      ...overrides,
    })

  test('labels the viewer\'s own proposal as "Tú (rol)"', () => {
    renderPanel(requestingProposal('INTERMEDIARY', { proposed_by_me: true }), { side: 'REQUESTING' })

    expect(screen.getByText('Tú (Subgestor)')).toBeInTheDocument()
  })

  test('labels a proposal by the Subgestor as "Subgestor"', () => {
    renderPanel(requestingProposal('INTERMEDIARY'), { side: 'RECEIVING' })

    expect(screen.getByText('Subgestor')).toBeInTheDocument()
  })

  test('labels the counter-proposal by its role, and "Tú (rol)" when it is the viewer\'s', () => {
    renderPanel(
      counterProposal({ counter_proposed_by_role: 'GENERATOR', counter_proposed_by_side: 'requesting', counter_proposed_by_me: true }),
      { side: 'REQUESTING' }
    )

    expect(screen.getByText('Tú (Generador)')).toBeInTheDocument()
  })

  test('the Subgestor confirms what the receiving Gestor proposed', () => {
    renderPanel(baseSchedule(), { side: 'REQUESTING' })

    expect(screen.getByRole('button', { name: 'Confirmar' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Contraproponer' })).toBeInTheDocument()
  })

  test.each(['GENERATOR', 'INTERMEDIARY', 'LOGISTICS_COORDINATOR'])(
    'the requesting side does not confirm a proposal by %s, but can counter-propose',
    (role) => {
      renderPanel(requestingProposal(role), { side: 'REQUESTING' })

      expect(screen.queryByRole('button', { name: 'Confirmar' })).not.toBeInTheDocument()
      expect(screen.getByRole('button', { name: 'Contraproponer' })).toBeInTheDocument()
      expect(screen.getByText(/Debe confirmarla la otra parte/)).toBeInTheDocument()
    }
  )

  test('the receiving side confirms what the Subgestor proposed', () => {
    renderPanel(requestingProposal('INTERMEDIARY'), { side: 'RECEIVING' })

    expect(screen.getByRole('button', { name: 'Confirmar' })).toBeInTheDocument()
  })

  // El hueco que quedaba abierto: el Generador no confirma lo que contrapropuso el Subgestor.
  test('the Generator does not confirm a counter-proposal by the Subgestor (same side)', () => {
    renderPanel(
      counterProposal({ counter_proposed_by_role: 'INTERMEDIARY', counter_proposed_by_side: 'requesting', counter_proposed_by_me: false }),
      { side: 'REQUESTING' }
    )

    expect(screen.queryByRole('button', { name: 'Confirmar' })).not.toBeInTheDocument()
    expect(screen.getByText('Subgestor')).toBeInTheDocument()
  })

  test('the requesting side confirms a counter-proposal by the receiving side', () => {
    renderPanel(
      counterProposal({ counter_proposed_by_role: 'RECEPTION_COORDINATOR', counter_proposed_by_side: 'receiving', counter_proposed_by_me: false }),
      { side: 'REQUESTING' }
    )

    expect(screen.getByRole('button', { name: 'Confirmar' })).toBeInTheDocument()
  })

  test('nobody confirms their own counter-proposal', () => {
    renderPanel(
      counterProposal({ counter_proposed_by_role: 'RECEPTION_COORDINATOR', counter_proposed_by_side: 'receiving', counter_proposed_by_me: true }),
      { side: 'RECEIVING', sameOrganizationOnBothSides: true }
    )

    expect(screen.queryByRole('button', { name: 'Confirmar' })).not.toBeInTheDocument()
  })

  test('with the same organization on both sides, only the proposing user is blocked', () => {
    renderPanel(baseSchedule({ proposed_by_me: false }), { side: 'RECEIVING', sameOrganizationOnBothSides: true })

    expect(screen.getByRole('button', { name: 'Confirmar' })).toBeInTheDocument()
  })

  test('platform staff always sees Confirmar', () => {
    renderPanel(requestingProposal('GENERATOR'), { side: 'STAFF' })

    expect(screen.getByRole('button', { name: 'Confirmar' })).toBeInTheDocument()
  })

  // 409: la franja cambió mientras tanto -> aviso y recarga.
  test('on 409 when confirming, warns and reloads the schedule', async () => {
    confirmPlantReceptionScheduleMock.mockRejectedValue(new ConflictError('La franja cambió.'))
    const onChanged = renderPanel(baseSchedule(), { side: 'REQUESTING' })

    fireEvent.click(screen.getByRole('button', { name: 'Confirmar' }))

    expect(await screen.findByText(/La cita cambió mientras la revisabas/)).toBeInTheDocument()
    expect(onChanged).toHaveBeenCalled()
  })

  test('on 409 when counter-proposing, closes the dialog, warns and reloads', async () => {
    counterProposePlantReceptionScheduleMock.mockRejectedValue(new ConflictError('La franja cambió.'))
    const onChanged = renderPanel(baseSchedule(), { side: 'REQUESTING' })

    fireEvent.click(screen.getByRole('button', { name: 'Contraproponer' }))
    fireEvent.change(screen.getByLabelText('Hora de Inicio'), { target: { value: '2026-07-24T08:00' } })
    fireEvent.change(screen.getByLabelText('Hora de Fin Estimada'), { target: { value: '2026-07-24T09:00' } })
    fireEvent.click(screen.getByRole('button', { name: 'Contraproponer' }))

    expect(await screen.findByText(/La cita cambió mientras la revisabas/)).toBeInTheDocument()
    expect(onChanged).toHaveBeenCalled()
    expect(screen.queryByRole('heading', { name: 'Contraproponer Franja' })).not.toBeInTheDocument()
  })

  test('on 409 when proposing, warns and reloads', async () => {
    proposePlantReceptionScheduleMock.mockRejectedValue(new ConflictError('Ya hay una franja.'))
    const onChanged = renderPanel(null, { side: 'REQUESTING' })

    fireEvent.click(await screen.findByRole('button', { name: '+ Programar Recepción' }))
    fireEvent.change(screen.getByLabelText('Hora de Inicio'), { target: { value: '2026-07-24T08:00' } })
    fireEvent.change(screen.getByLabelText('Hora de Fin Estimada'), { target: { value: '2026-07-24T09:00' } })
    fireEvent.click(screen.getByRole('button', { name: '✓ Confirmar Recepción' }))

    expect(await screen.findByText(/La cita cambió mientras la revisabas/)).toBeInTheDocument()
    expect(onChanged).toHaveBeenCalled()
  })
})
