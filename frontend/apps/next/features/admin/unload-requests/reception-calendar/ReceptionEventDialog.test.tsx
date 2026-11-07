import { fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import type { AdminReceptionSchedule, ReceptionScheduleNotification } from 'app/features/admin/api'
import { ReceptionEventDialog } from './ReceptionEventDialog'

const fetchReceptionScheduleNotificationsMock = vi.fn()

vi.mock('app/features/admin/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/api')>()
  return {
    ...actual,
    fetchReceptionScheduleNotifications: (...args: unknown[]) => fetchReceptionScheduleNotificationsMock(...args),
  }
})

function schedule(overrides: Partial<AdminReceptionSchedule> = {}): AdminReceptionSchedule {
  return {
    id: 12,
    unload_request_id: 8,
    receiving_branch_id: 27,
    status: 'DRAFT',
    scheduled_date: '2030-11-11',
    scheduled_start_at: '2030-11-11T13:00:00Z',
    scheduled_end_at: '2030-11-11T14:30:00Z',
    has_unnotified_changes: false,
    last_notified_at: null,
    last_notified_start_at: null,
    last_notified_end_at: null,
    is_active: true,
    updated_at: '2030-11-10T15:00:00Z',
    unload_request: {
      id: 8,
      request_number: 'SOL-2-0008',
      service_modality: 'SELF_TRANSPORT',
      estimated_arrival_at: '2030-11-11T12:00:00Z',
      generator_organization: { id: 2, legal_name: 'Inmetal S.A.S.' },
    },
    ...overrides,
  }
}

const notification: ReceptionScheduleNotification = {
  id: 3,
  kind: 'SCHEDULED',
  slot_start_at: '2030-11-11T13:00:00Z',
  previous_start_at: null,
  notified_at: '2030-11-10T17:00:00Z',
  recipients: [
    { email: 'a***@immetal.com', source: 'LOGISTICS', status: 'SENT' },
    { email: 'c***@gmail.com', source: 'DRIVER', status: 'FAILED', error: 'Buzón inexistente' },
  ],
}

function renderDialog(props: Partial<Parameters<typeof ReceptionEventDialog>[0]> = {}) {
  const onNotify = props.onNotify ?? vi.fn().mockResolvedValue({ ok: true, message: 'Se notificó el agendamiento por correo.' })
  const onRemove = props.onRemove ?? vi.fn().mockResolvedValue({ ok: true })
  const onOpenChange = props.onOpenChange ?? vi.fn()
  render(
    <ReceptionEventDialog
      open
      schedule={schedule()}
      canManage
      lastNotification={null}
      {...props}
      onNotify={onNotify}
      onRemove={onRemove}
      onOpenChange={onOpenChange}
    />
  )
  return { onNotify, onRemove, onOpenChange }
}

describe('ReceptionEventDialog (spec 010, T026, FR-011)', () => {
  beforeEach(() => {
    fetchReceptionScheduleNotificationsMock.mockResolvedValue({ notifications: [] })
  })

  afterEach(() => {
    fetchReceptionScheduleNotificationsMock.mockReset()
  })

  test('muestra número, Generador, estado, horario, fecha deseada y que aún no se notificó', async () => {
    renderDialog()
    const dialog = await screen.findByRole('dialog')

    expect(within(dialog).getByText('SOL-2-0008')).toBeInTheDocument()
    expect(within(dialog).getByText('Inmetal S.A.S.')).toBeInTheDocument()
    expect(within(dialog).getByText('Borrador')).toBeInTheDocument()
    expect(within(dialog).getByTestId('reception-slot')).toHaveTextContent(/–/)
    expect(within(dialog).getByTestId('reception-desired-arrival')).not.toHaveTextContent('Sin fecha deseada')
    expect(within(dialog).getByTestId('reception-last-notified')).toHaveTextContent('Sin notificar')
  })

  test('marca "Cambios sin notificar" en una Programada que se movió', async () => {
    renderDialog({ schedule: schedule({ status: 'SCHEDULED', has_unnotified_changes: true, last_notified_at: '2030-11-10T17:00:00Z' }) })
    const dialog = await screen.findByRole('dialog')

    expect(within(dialog).getByText('Programada')).toBeInTheDocument()
    expect(within(dialog).getByText('Cambios sin notificar')).toBeInTheDocument()
    expect(within(dialog).getByTestId('reception-last-notified')).not.toHaveTextContent('Sin notificar')
  })

  test('la planta ve los destinatarios del último envío con su resultado', async () => {
    renderDialog({ schedule: schedule({ status: 'SCHEDULED' }), lastNotification: notification })
    const dialog = await screen.findByRole('dialog')

    const table = within(dialog).getByRole('table')
    expect(within(table).getByText('a***@immetal.com')).toBeInTheDocument()
    expect(within(table).getByText('Logística')).toBeInTheDocument()
    expect(within(table).getByText('Enviado')).toBeInTheDocument()
    expect(within(table).getByText('Conductor')).toBeInTheDocument()
    expect(within(table).getByText(/Falló/)).toBeInTheDocument()
    expect(within(table).getByText(/Buzón inexistente/)).toBeInTheDocument()
  })

  test('sin notificación en memoria, la planta carga el historial y muestra el último envío', async () => {
    fetchReceptionScheduleNotificationsMock.mockResolvedValue({ notifications: [notification] })
    renderDialog({ schedule: schedule({ status: 'SCHEDULED' }) })

    expect(await screen.findByText('a***@immetal.com')).toBeInTheDocument()
    expect(fetchReceptionScheduleNotificationsMock).toHaveBeenCalledWith(12)
  })

  test('"Notificar agendamiento" llama a onNotify y muestra el resultado', async () => {
    const { onNotify } = renderDialog()
    fireEvent.click(await screen.findByRole('button', { name: 'Notificar agendamiento' }))

    await waitFor(() => expect(onNotify).toHaveBeenCalledTimes(1))
    expect(await screen.findByText('Se notificó el agendamiento por correo.')).toBeInTheDocument()
  })

  test('notificar sin destinatarios (422) muestra el aviso', async () => {
    renderDialog({
      onNotify: vi.fn().mockResolvedValue({ ok: false, message: 'No hay destinatarios con correo para notificar este agendamiento.' }),
    })
    fireEvent.click(await screen.findByRole('button', { name: 'Notificar agendamiento' }))

    expect(await screen.findByRole('alert')).toHaveTextContent('No hay destinatarios con correo para notificar este agendamiento.')
  })

  test('un 409 avisa que la cita cambió y cierra el diálogo, porque el calendario se recarga', async () => {
    const { onOpenChange } = renderDialog({
      onNotify: vi.fn().mockResolvedValue({ ok: false, message: 'La cita cambió mientras tanto.', conflict: true }),
    })
    fireEvent.click(await screen.findByRole('button', { name: 'Notificar agendamiento' }))

    await waitFor(() => expect(onOpenChange).toHaveBeenCalledWith(false))
  })

  test('"Quitar" en un Borrador lo quita sin pedir confirmación y cierra', async () => {
    const { onRemove, onOpenChange } = renderDialog()
    fireEvent.click(await screen.findByRole('button', { name: 'Quitar' }))

    await waitFor(() => expect(onRemove).toHaveBeenCalledTimes(1))
    await waitFor(() => expect(onOpenChange).toHaveBeenCalledWith(false))
  })

  test('en una Programada pide confirmar "Cancelar y notificar" antes de quitarla (decisión 13)', async () => {
    const { onRemove } = renderDialog({ schedule: schedule({ status: 'SCHEDULED' }) })
    expect(screen.queryByRole('button', { name: 'Quitar' })).not.toBeInTheDocument()

    fireEvent.click(await screen.findByRole('button', { name: 'Cancelar y notificar' }))
    expect(onRemove).not.toHaveBeenCalled()
    expect(screen.getByText(/se enviará un correo de cancelación/i)).toBeInTheDocument()

    fireEvent.click(screen.getByRole('button', { name: 'Sí, cancelar y notificar' }))
    await waitFor(() => expect(onRemove).toHaveBeenCalledTimes(1))
  })

  test('cancelar sin destinatarios (422) no cierra y muestra el aviso (FR-018)', async () => {
    const { onOpenChange } = renderDialog({
      schedule: schedule({ status: 'SCHEDULED' }),
      onRemove: vi.fn().mockResolvedValue({ ok: false, message: 'No hay destinatarios con correo para notificar este agendamiento.' }),
    })
    fireEvent.click(await screen.findByRole('button', { name: 'Cancelar y notificar' }))
    fireEvent.click(screen.getByRole('button', { name: 'Sí, cancelar y notificar' }))

    expect(await screen.findByRole('alert')).toHaveTextContent('No hay destinatarios')
    expect(onOpenChange).not.toHaveBeenCalledWith(false)
  })

  test('"Ver solicitud" lleva al detalle de la solicitud', async () => {
    renderDialog()
    const link = await screen.findByRole('link', { name: 'Ver solicitud' })
    expect(link).toHaveAttribute('href', '/admin/unload-requests/8')
  })

  test('el lado que pide ve la cita sin acciones, con el aviso de desacuerdo y sin pedir el historial', async () => {
    renderDialog({ canManage: false, schedule: schedule({ status: 'SCHEDULED', last_notified_at: '2030-11-10T17:00:00Z' }) })
    const dialog = await screen.findByRole('dialog')

    expect(within(dialog).queryByRole('button', { name: 'Notificar agendamiento' })).not.toBeInTheDocument()
    expect(within(dialog).queryByRole('button', { name: 'Cancelar y notificar' })).not.toBeInTheDocument()
    expect(within(dialog).getByText(/comuníquese directamente con la planta receptora/)).toBeInTheDocument()
    expect(within(dialog).getByRole('link', { name: 'Ver solicitud' })).toBeInTheDocument()
    expect(fetchReceptionScheduleNotificationsMock).not.toHaveBeenCalled()
  })
})
