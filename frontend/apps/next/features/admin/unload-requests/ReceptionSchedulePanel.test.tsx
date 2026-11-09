import { fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { ApiValidationError, ConflictError, RateLimitError, type AdminReceptionSchedule } from 'app/features/admin/api'
import { isoToDateTimeLocal, toLocalIsoWithOffset } from 'app/features/admin/dateTimeLocal'
import { ReceptionSchedulePanel } from './ReceptionSchedulePanel'

const createReceptionScheduleMock = vi.fn()
const updateReceptionScheduleMock = vi.fn()
const notifyReceptionScheduleMock = vi.fn()
const removeReceptionScheduleMock = vi.fn()
const fetchReceptionScheduleNotificationsMock = vi.fn()

vi.mock('app/features/admin/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/api')>()
  return {
    ...actual,
    createReceptionSchedule: (...args: unknown[]) => createReceptionScheduleMock(...args),
    updateReceptionSchedule: (...args: unknown[]) => updateReceptionScheduleMock(...args),
    notifyReceptionSchedule: (...args: unknown[]) => notifyReceptionScheduleMock(...args),
    removeReceptionSchedule: (...args: unknown[]) => removeReceptionScheduleMock(...args),
    fetchReceptionScheduleNotifications: (...args: unknown[]) => fetchReceptionScheduleNotificationsMock(...args),
  }
})

function schedule(overrides: Partial<AdminReceptionSchedule> = {}): AdminReceptionSchedule {
  return {
    id: 77,
    unload_request_id: 12,
    receiving_branch_id: 3,
    status: 'DRAFT',
    scheduled_date: '2030-11-11',
    scheduled_start_at: '2030-11-11T13:00:00Z',
    scheduled_end_at: '2030-11-11T14:00:00Z',
    has_unnotified_changes: false,
    last_notified_at: null,
    last_notified_start_at: null,
    last_notified_end_at: null,
    is_active: true,
    updated_at: '2030-11-10T15:00:00Z',
    unload_request: {
      id: 12,
      request_number: 'SOL-1-ABCDEFGH',
      service_modality: 'COLLECTION',
      estimated_arrival_at: null,
      generator_organization: { id: 1, legal_name: 'Inmetal S.A.S.' },
    },
    ...overrides,
  }
}

const notification = {
  id: 3,
  kind: 'SCHEDULED',
  slot_start_at: '2030-11-11T13:00:00Z',
  previous_start_at: null,
  notified_at: '2030-11-10T17:00:00Z',
  recipients: [{ email: 'a***@immetal.com', source: 'LOGISTICS', status: 'QUEUED' }],
}

type PanelProps = Parameters<typeof ReceptionSchedulePanel>[0]

function renderPanel(props: Partial<PanelProps> = {}) {
  const onChanged = props.onChanged ?? vi.fn()
  render(
    <ReceptionSchedulePanel
      unloadRequestId={12}
      unloadRequestStatusCode="APPROVED"
      schedule={null}
      isReceivingSide
      canManage
      desiredArrivalAt={null}
      {...props}
      onChanged={onChanged}
    />
  )
  return { onChanged }
}

function fillSlot(start: string, end: string) {
  fireEvent.change(screen.getByLabelText(/^Inicio/), { target: { value: start } })
  fireEvent.change(screen.getByLabelText(/^Fin estimado/), { target: { value: end } })
}

describe('ReceptionSchedulePanel (spec 010, T029)', () => {
  beforeEach(() => {
    vi.useFakeTimers({ toFake: ['Date'] })
    vi.setSystemTime(new Date(2030, 10, 10, 12, 0, 0))
    fetchReceptionScheduleNotificationsMock.mockResolvedValue({ notifications: [] })
    createReceptionScheduleMock.mockResolvedValue({ plant_reception_schedule: schedule() })
    updateReceptionScheduleMock.mockResolvedValue({ plant_reception_schedule: schedule() })
  })

  afterEach(() => {
    vi.useRealTimers()
    for (const mock of [
      createReceptionScheduleMock,
      updateReceptionScheduleMock,
      notifyReceptionScheduleMock,
      removeReceptionScheduleMock,
      fetchReceptionScheduleNotificationsMock,
    ]) {
      mock.mockReset()
    }
  })

  test('si la solicitud no está Aprobada solo muestra un aviso', () => {
    renderPanel({ unloadRequestStatusCode: 'SUBMITTED', schedule: schedule() })

    expect(screen.getByText('La cita de recepción se programa cuando la solicitud esté Aprobada.')).toBeInTheDocument()
    expect(screen.queryByRole('button')).not.toBeInTheDocument()
  })

  describe('lado que recibe', () => {
    test('crea la cita en Borrador con inicio y fin en hora local (día local de inicio)', async () => {
      const { onChanged } = renderPanel()

      fireEvent.click(screen.getByRole('button', { name: 'Programar cita' }))
      fillSlot('2030-11-11T08:00', '2030-11-11T09:30')
      fireEvent.click(screen.getByRole('button', { name: 'Guardar en Borrador' }))

      await waitFor(() =>
        expect(createReceptionScheduleMock).toHaveBeenCalledWith(12, {
          scheduled_date: '2030-11-11',
          scheduled_start_at: toLocalIsoWithOffset(new Date(2030, 10, 11, 8, 0)),
          scheduled_end_at: toLocalIsoWithOffset(new Date(2030, 10, 11, 9, 30)),
        })
      )
      expect(onChanged).toHaveBeenCalled()
    })

    test('los campos de inicio y fin son obligatorios (Label required)', () => {
      renderPanel()
      fireEvent.click(screen.getByRole('button', { name: 'Programar cita' }))

      expect(screen.getByLabelText(/^Inicio/)).toHaveAttribute('aria-required', 'true')
      expect(screen.getByLabelText(/^Fin estimado/)).toHaveAttribute('aria-required', 'true')
    })

    test('propone la llegada deseada del Generador como inicio, con 1 hora de duración', () => {
      renderPanel({ desiredArrivalAt: '2030-11-11T13:00:00Z' })
      fireEvent.click(screen.getByRole('button', { name: 'Programar cita' }))

      expect(screen.getByLabelText(/^Inicio/)).toHaveValue(isoToDateTimeLocal('2030-11-11T13:00:00Z'))
      expect(screen.getByLabelText(/^Fin estimado/)).toHaveValue(isoToDateTimeLocal('2030-11-11T14:00:00Z'))
    })

    test('no deja guardar una hora que ya pasó ni una duración fuera de 15 min a 24 h', async () => {
      renderPanel()
      fireEvent.click(screen.getByRole('button', { name: 'Programar cita' }))

      fillSlot('2030-11-10T09:00', '2030-11-10T10:00')
      fireEvent.click(screen.getByRole('button', { name: 'Guardar en Borrador' }))
      expect(await screen.findByRole('alert')).toHaveTextContent(/pasó/)

      fillSlot('2030-11-11T08:00', '2030-11-11T08:10')
      fireEvent.click(screen.getByRole('button', { name: 'Guardar en Borrador' }))
      expect(await screen.findByRole('alert')).toHaveTextContent(/15 minutos/)

      expect(createReceptionScheduleMock).not.toHaveBeenCalled()
    })

    test('muestra el 422 del backend al crear', async () => {
      createReceptionScheduleMock.mockRejectedValue(
        new ApiValidationError('Error', { scheduled_start_at: ['La cita debe empezar en un múltiplo de 15 minutos.'] })
      )
      renderPanel()
      fireEvent.click(screen.getByRole('button', { name: 'Programar cita' }))
      fillSlot('2030-11-11T08:00', '2030-11-11T09:00')
      fireEvent.click(screen.getByRole('button', { name: 'Guardar en Borrador' }))

      expect(await screen.findByRole('alert')).toHaveTextContent('La cita debe empezar en un múltiplo de 15 minutos.')
    })

    test('un 409 al crear avisa y recarga (FR-020)', async () => {
      createReceptionScheduleMock.mockRejectedValue(new ConflictError('Esta solicitud ya tiene una cita vigente.'))
      const { onChanged } = renderPanel()
      fireEvent.click(screen.getByRole('button', { name: 'Programar cita' }))
      fillSlot('2030-11-11T08:00', '2030-11-11T09:00')
      fireEvent.click(screen.getByRole('button', { name: 'Guardar en Borrador' }))

      expect(await screen.findByRole('alert')).toHaveTextContent(/cambió mientras la revisaba/)
      expect(onChanged).toHaveBeenCalled()
    })

    test('edita el horario de una cita existente', async () => {
      const { onChanged } = renderPanel({ schedule: schedule() })

      fireEvent.click(screen.getByRole('button', { name: 'Editar horario' }))
      expect(screen.getByLabelText(/^Inicio/)).toHaveValue(isoToDateTimeLocal('2030-11-11T13:00:00Z'))
      fillSlot('2030-11-11T10:00', '2030-11-11T11:00')
      fireEvent.click(screen.getByRole('button', { name: 'Guardar horario' }))

      await waitFor(() =>
        // /code-review: concurrencia optimista con el `updated_at` de la cita vista.
        expect(updateReceptionScheduleMock).toHaveBeenCalledWith(77, {
          scheduled_date: '2030-11-11',
          scheduled_start_at: toLocalIsoWithOffset(new Date(2030, 10, 11, 10, 0)),
          scheduled_end_at: toLocalIsoWithOffset(new Date(2030, 10, 11, 11, 0)),
          expected_updated_at: '2030-11-10T15:00:00Z',
        })
      )
      expect(onChanged).toHaveBeenCalled()
    })

    test('muestra la marca "Cambios sin notificar"', () => {
      renderPanel({ schedule: schedule({ status: 'SCHEDULED', has_unnotified_changes: true }) })
      expect(screen.getByText('Cambios sin notificar')).toBeInTheDocument()
    })

    test('"Notificar agendamiento" notifica, muestra los destinatarios del envío y recarga', async () => {
      notifyReceptionScheduleMock.mockResolvedValue({
        plant_reception_schedule: schedule({ status: 'SCHEDULED' }),
        notification,
      })
      const { onChanged } = renderPanel({ schedule: schedule() })

      fireEvent.click(screen.getByRole('button', { name: 'Notificar agendamiento' }))

      await waitFor(() =>
        expect(notifyReceptionScheduleMock).toHaveBeenCalledWith(77, { expectedUpdatedAt: '2030-11-10T15:00:00Z' })
      )
      expect(await screen.findByText('a***@immetal.com')).toBeInTheDocument()
      expect(screen.getByText('En cola')).toBeInTheDocument()
      expect(onChanged).toHaveBeenCalled()
    })

    test('notificar sin destinatarios (422) muestra el aviso y no recarga (FR-016)', async () => {
      notifyReceptionScheduleMock.mockRejectedValue(
        new ApiValidationError('Error', { recipients: ['No hay destinatarios con correo para notificar este agendamiento.'] })
      )
      const { onChanged } = renderPanel({ schedule: schedule() })

      fireEvent.click(screen.getByRole('button', { name: 'Notificar agendamiento' }))

      expect(await screen.findByRole('alert')).toHaveTextContent('No hay destinatarios con correo')
      expect(onChanged).not.toHaveBeenCalled()
    })

    test('notificar con 409 recarga', async () => {
      notifyReceptionScheduleMock.mockRejectedValue(new ConflictError('La cita cambió mientras tanto.'))
      const { onChanged } = renderPanel({ schedule: schedule() })

      fireEvent.click(screen.getByRole('button', { name: 'Notificar agendamiento' }))

      await waitFor(() => expect(onChanged).toHaveBeenCalled())
    })

    // Bug en navegador (2026-11-07): tras notificar, "Quitar" usaba el updated_at viejo.
    test('tras notificar, "Cancelar y notificar" usa el updated_at que devolvió la notificación', async () => {
      notifyReceptionScheduleMock.mockResolvedValue({
        plant_reception_schedule: schedule({ status: 'SCHEDULED', updated_at: '2030-11-10T15:10:00Z' }),
        notification,
      })
      removeReceptionScheduleMock.mockResolvedValue({
        plant_reception_schedule: schedule({ status: 'CANCELLED', is_active: false }),
        notification: { ...notification, kind: 'CANCELLED' },
      })
      // `onChanged` no recarga en el test: el panel debe usar la cita de la respuesta.
      renderPanel({ schedule: schedule() })

      fireEvent.click(screen.getByRole('button', { name: 'Notificar agendamiento' }))
      fireEvent.click(await screen.findByRole('button', { name: 'Cancelar y notificar' }))
      fireEvent.click(screen.getByRole('button', { name: 'Sí, cancelar y notificar' }))

      await waitFor(() =>
        expect(removeReceptionScheduleMock).toHaveBeenCalledWith(77, { expectedUpdatedAt: '2030-11-10T15:10:00Z' })
      )
    })

    test('tras editar el horario, el siguiente cambio usa el updated_at de la respuesta', async () => {
      updateReceptionScheduleMock.mockResolvedValue({
        plant_reception_schedule: schedule({
          scheduled_start_at: '2030-11-11T15:00:00Z',
          scheduled_end_at: '2030-11-11T16:00:00Z',
          updated_at: '2030-11-10T15:20:00Z',
        }),
      })
      notifyReceptionScheduleMock.mockResolvedValue({ plant_reception_schedule: schedule({ status: 'SCHEDULED' }), notification })
      renderPanel({ schedule: schedule() })

      fireEvent.click(screen.getByRole('button', { name: 'Editar horario' }))
      fillSlot('2030-11-11T10:00', '2030-11-11T11:00')
      fireEvent.click(screen.getByRole('button', { name: 'Guardar horario' }))
      fireEvent.click(await screen.findByRole('button', { name: 'Notificar agendamiento' }))

      await waitFor(() =>
        expect(notifyReceptionScheduleMock).toHaveBeenCalledWith(77, { expectedUpdatedAt: '2030-11-10T15:20:00Z' })
      )
    })

    test('"Quitar" un Borrador lo quita y recarga', async () => {
      removeReceptionScheduleMock.mockResolvedValue(null)
      const { onChanged } = renderPanel({ schedule: schedule() })

      fireEvent.click(screen.getByRole('button', { name: 'Quitar' }))

      await waitFor(() =>
        expect(removeReceptionScheduleMock).toHaveBeenCalledWith(77, { expectedUpdatedAt: '2030-11-10T15:00:00Z' })
      )
      expect(onChanged).toHaveBeenCalled()
    })

    test('"Cancelar y notificar" una Programada pide confirmación (decisión 13)', async () => {
      removeReceptionScheduleMock.mockResolvedValue({
        plant_reception_schedule: schedule({ status: 'CANCELLED', is_active: false }),
        notification: { ...notification, kind: 'CANCELLED' },
      })
      const { onChanged } = renderPanel({ schedule: schedule({ status: 'SCHEDULED' }) })
      expect(screen.queryByRole('button', { name: 'Quitar' })).not.toBeInTheDocument()

      fireEvent.click(screen.getByRole('button', { name: 'Cancelar y notificar' }))
      expect(removeReceptionScheduleMock).not.toHaveBeenCalled()
      fireEvent.click(screen.getByRole('button', { name: 'Sí, cancelar y notificar' }))

      await waitFor(() =>
        expect(removeReceptionScheduleMock).toHaveBeenCalledWith(77, { expectedUpdatedAt: '2030-11-10T15:00:00Z' })
      )
      expect(onChanged).toHaveBeenCalled()
    })

    test('carga el historial de envíos con el resultado por destinatario', async () => {
      fetchReceptionScheduleNotificationsMock.mockResolvedValue({
        notifications: [{ ...notification, recipients: [{ email: 'c***@gmail.com', source: 'DRIVER', status: 'FAILED', error: 'Rebotado' }] }],
      })
      renderPanel({ schedule: schedule({ status: 'SCHEDULED' }) })

      expect(await screen.findByText('c***@gmail.com')).toBeInTheDocument()
      expect(screen.getByText(/Falló/)).toBeInTheDocument()
      expect(fetchReceptionScheduleNotificationsMock).toHaveBeenCalledWith(77)
    })

    test('dos destinatarios con el mismo correo enmascarado y fuente se listan sin clave repetida', async () => {
      const consoleError = vi.spyOn(console, 'error').mockImplementation(() => {})
      fetchReceptionScheduleNotificationsMock.mockResolvedValue({
        notifications: [
          {
            ...notification,
            recipients: [
              { email: 'a***@gmail.com', source: 'CREATOR', status: 'SENT' },
              { email: 'a***@gmail.com', source: 'CREATOR', status: 'SENT' },
            ],
          },
        ],
      })
      renderPanel({ schedule: schedule({ status: 'SCHEDULED' }) })

      expect(await screen.findAllByText('a***@gmail.com')).toHaveLength(2)
      const duplicateKey = consoleError.mock.calls.some((call) => call.some((arg) => String(arg).includes('same key')))
      consoleError.mockRestore()
      expect(duplicateKey).toBe(false)
    })

    // Límite de frecuencia (revisión de seguridad): se muestra, no se reintenta.
    test('notificar con 429 muestra el mensaje del límite y no recarga', async () => {
      notifyReceptionScheduleMock.mockRejectedValue(new RateLimitError(30))
      const { onChanged } = renderPanel({ schedule: schedule() })

      fireEvent.click(screen.getByRole('button', { name: 'Notificar agendamiento' }))

      expect(await screen.findByRole('alert')).toHaveTextContent(/30 segundos/)
      expect(notifyReceptionScheduleMock).toHaveBeenCalledTimes(1)
      expect(onChanged).not.toHaveBeenCalled()
    })

    test('crear con 429 muestra el mensaje del límite', async () => {
      createReceptionScheduleMock.mockRejectedValue(new RateLimitError(20))
      const { onChanged } = renderPanel()
      fireEvent.click(screen.getByRole('button', { name: 'Programar cita' }))
      fillSlot('2030-11-11T08:00', '2030-11-11T09:00')
      fireEvent.click(screen.getByRole('button', { name: 'Guardar en Borrador' }))

      expect(await screen.findByRole('alert')).toHaveTextContent(/20 segundos/)
      expect(onChanged).not.toHaveBeenCalled()
    })

    test('cancelar y notificar con 429 muestra el mensaje y no quita la cita', async () => {
      removeReceptionScheduleMock.mockRejectedValue(new RateLimitError(10))
      const { onChanged } = renderPanel({ schedule: schedule({ status: 'SCHEDULED' }) })

      fireEvent.click(screen.getByRole('button', { name: 'Cancelar y notificar' }))
      fireEvent.click(screen.getByRole('button', { name: 'Sí, cancelar y notificar' }))

      expect(await screen.findByRole('alert')).toHaveTextContent(/10 segundos/)
      expect(onChanged).not.toHaveBeenCalled()
      expect(screen.getByRole('button', { name: 'Cancelar y notificar' })).toBeInTheDocument()
    })

    test('muestra el error de envío de cada destinatario tal como llega', async () => {
      fetchReceptionScheduleNotificationsMock.mockResolvedValue({
        notifications: [
          {
            ...notification,
            recipients: [
              { email: 'c***@gmail.com', source: 'DRIVER', status: 'FAILED', error: 'Rechazado por el servidor de correo' },
            ],
          },
        ],
      })
      renderPanel({ schedule: schedule({ status: 'SCHEDULED' }) })

      expect(await screen.findByText(/Rechazado por el servidor de correo/)).toBeInTheDocument()
    })

    // Decisión 17: la cita Confirmada migrada trae una entrada sin destinatarios ni autor.
    test('muestra la notificación migrada desde el flujo anterior, sin tabla de destinatarios', async () => {
      fetchReceptionScheduleNotificationsMock.mockResolvedValue({
        notifications: [
          {
            id: 9,
            kind: 'SCHEDULED',
            is_migrated: true,
            slot_start_at: '2026-07-22T13:00:00Z',
            slot_end_at: '2026-07-22T15:00:00Z',
            previous_start_at: null,
            previous_end_at: null,
            notified_at: '2026-07-20T01:00:00Z',
            notified_by: null,
            recipients: [],
          },
        ],
      })
      renderPanel({ schedule: schedule({ status: 'SCHEDULED' }) })

      expect(await screen.findByText(/Migrada desde el flujo anterior \(confirmada el .+\)/)).toBeInTheDocument()
      expect(screen.queryByRole('table')).not.toBeInTheDocument()
      expect(screen.queryByText('Sin destinatarios registrados.')).not.toBeInTheDocument()
    })

    test('tolera una notificación sin destinatarios ni autor que no viene marcada como migrada', async () => {
      fetchReceptionScheduleNotificationsMock.mockResolvedValue({
        notifications: [{ ...notification, notified_by: null, recipients: [] }],
      })
      renderPanel({ schedule: schedule({ status: 'SCHEDULED' }) })

      expect(await screen.findByText('Sin destinatarios registrados.')).toBeInTheDocument()
      expect(screen.queryByRole('table')).not.toBeInTheDocument()
    })

    test('enlaza al calendario', () => {
      renderPanel({ schedule: schedule() })
      expect(screen.getByRole('link', { name: 'Abrir en el calendario' })).toHaveAttribute('href', '/admin/unload-requests/agenda')
    })

    // Pedido del usuario (2026-11-07): el acceso al calendario se ve como un
    // botón junto a "Programar cita", no como un enlace suelto en el encabezado.
    test('sin cita, "Abrir en el calendario" es un botón junto a "Programar cita"', () => {
      renderPanel({ schedule: null })

      const calendar = screen.getByRole('link', { name: 'Abrir en el calendario' })
      const program = screen.getByRole('button', { name: 'Programar cita' })
      expect(calendar.parentElement).toBe(program.parentElement)
      expect(calendar.className).toMatch(/border/)
    })

    test('con cita, "Abrir en el calendario" va junto a las acciones de la cita', () => {
      renderPanel({ schedule: schedule() })

      const calendar = screen.getByRole('link', { name: 'Abrir en el calendario' })
      const edit = screen.getByRole('button', { name: 'Editar horario' })
      expect(calendar.parentElement).toBe(edit.parentElement)
    })

    test('sin permiso para gestionar, la planta ve la cita sin acciones', () => {
      renderPanel({ schedule: schedule(), canManage: false })

      expect(screen.getByText('Borrador')).toBeInTheDocument()
      expect(screen.queryByRole('button', { name: 'Notificar agendamiento' })).not.toBeInTheDocument()
      expect(screen.queryByRole('button', { name: 'Editar horario' })).not.toBeInTheDocument()
    })
  })

  describe('lado que pide', () => {
    test('ve la cita Programada en solo lectura, con la última notificación y el aviso de desacuerdo', async () => {
      renderPanel({
        isReceivingSide: false,
        canManage: false,
        schedule: schedule({ status: 'SCHEDULED', last_notified_at: '2030-11-10T17:00:00Z' }),
      })

      const card = screen.getByTestId('reception-schedule-panel')
      expect(within(card).getByTestId('reception-slot')).toHaveTextContent(/–/)
      expect(within(card).getByTestId('reception-last-notified')).not.toHaveTextContent('Sin notificar')
      expect(within(card).getByText(/Si no está de acuerdo, comuníquese directamente con la planta receptora/)).toBeInTheDocument()
      expect(within(card).queryByRole('button')).not.toBeInTheDocument()
      expect(within(card).queryByRole('link', { name: 'Abrir en el calendario' })).not.toBeInTheDocument()
      expect(fetchReceptionScheduleNotificationsMock).not.toHaveBeenCalled()
    })

    test('sin cita notificada lo dice, y nunca muestra un Borrador', () => {
      renderPanel({ isReceivingSide: false, canManage: false, schedule: schedule({ status: 'DRAFT' }) })

      expect(screen.getByText('La planta receptora todavía no ha notificado la cita de recepción.')).toBeInTheDocument()
      expect(screen.queryByText('Borrador')).not.toBeInTheDocument()
    })
  })
})
