import { act, renderHook, waitFor } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { ApiValidationError, ConflictError, RateLimitError } from 'app/features/admin/api'
import { toLocalIsoWithOffset } from 'app/features/admin/dateTimeLocal'
import {
  RECEPTION_STATUS_STYLES,
  localDateOnly,
  toCalendarEvents,
  useReceptionBranchOptions,
  useReceptionCalendarState,
  validateSlot,
} from './useReceptionCalendarState'

const fetchUnloadRequestsMock = vi.fn()
const fetchPlantReceptionSchedulesMock = vi.fn()
const createReceptionScheduleMock = vi.fn()
const updateReceptionScheduleMock = vi.fn()
const notifyReceptionScheduleMock = vi.fn()
const removeReceptionScheduleMock = vi.fn()
const fetchReceptionBranchesMock = vi.fn()

vi.mock('app/features/admin/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/api')>()
  return {
    ...actual,
    fetchUnloadRequests: (...args: unknown[]) => fetchUnloadRequestsMock(...args),
    fetchPlantReceptionSchedules: (...args: unknown[]) => fetchPlantReceptionSchedulesMock(...args),
    createReceptionSchedule: (...args: unknown[]) => createReceptionScheduleMock(...args),
    updateReceptionSchedule: (...args: unknown[]) => updateReceptionScheduleMock(...args),
    notifyReceptionSchedule: (...args: unknown[]) => notifyReceptionScheduleMock(...args),
    removeReceptionSchedule: (...args: unknown[]) => removeReceptionScheduleMock(...args),
    fetchReceptionBranches: (...args: unknown[]) => fetchReceptionBranchesMock(...args),
  }
})

function page<T>(data: T[]) {
  return { data, current_page: 1, last_page: 1, total: data.length, per_page: 100 }
}

const pendingRequest = {
  id: 7,
  request_number: 'SOL-2-0007',
  receiving_branch_id: 27,
  service_modality: 'SELF_TRANSPORT',
  estimated_arrival_at: '2030-11-10T13:00:00Z',
  total_quantity: '120.50',
  unit_of_measure: 'KG',
  vehicle: { plate_number: 'ABC123' },
  origin_organization: { id: 2, legal_name: 'Inmetal S.A.S.' },
}

function schedule(overrides: Record<string, unknown> = {}) {
  return {
    id: 12,
    unload_request_id: 8,
    receiving_branch_id: 27,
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
      id: 8,
      request_number: 'SOL-2-0008',
      service_modality: 'SELF_TRANSPORT',
      estimated_arrival_at: null,
      generator_organization: { id: 2, legal_name: 'Inmetal S.A.S.' },
    },
    ...overrides,
  }
}

const rangeStart = new Date(2030, 10, 10, 0, 0, 0)
const rangeEnd = new Date(2030, 10, 17, 0, 0, 0)
// Un día futuro a las 08:00 locales.
const slotStart = new Date(2030, 10, 11, 8, 0, 0)
const slotEnd = new Date(2030, 10, 11, 9, 0, 0)

type Outcome = { ok: boolean; message?: string; conflict?: boolean }

function renderState(overrides: { receivingBranchId?: number | null; canManage?: boolean } = {}) {
  return renderHook(
    (props: { receivingBranchId: number | null; canManage: boolean }) => useReceptionCalendarState(props),
    {
      initialProps: {
        receivingBranchId: 'receivingBranchId' in overrides ? (overrides.receivingBranchId ?? null) : 27,
        canManage: overrides.canManage ?? true,
      },
    }
  )
}

async function renderLoaded(overrides: { canManage?: boolean } = {}) {
  const rendered = renderState(overrides)
  act(() => rendered.result.current.setVisibleRange(rangeStart, rangeEnd))
  await waitFor(() => expect(rendered.result.current.schedules).toHaveLength(1))
  return rendered
}

describe('validateSlot (FR-009, edge case de horarios no válidos)', () => {
  const now = new Date(2030, 10, 10, 12, 0, 0)

  test('acepta una franja futura de 1 hora', () => {
    expect(validateSlot(slotStart, slotEnd, now)).toBeNull()
  })

  test('rechaza una franja que empieza en el pasado', () => {
    expect(validateSlot(new Date(2030, 10, 10, 11, 0), new Date(2030, 10, 10, 12, 0), now)).toMatch(/pasó/)
  })

  test('rechaza menos de 15 minutos y más de 24 horas', () => {
    expect(validateSlot(slotStart, new Date(2030, 10, 11, 8, 0), now)).toMatch(/15 minutos/)
    expect(validateSlot(slotStart, new Date(2030, 10, 12, 8, 15), now)).toMatch(/24 horas/)
  })

  test('acepta exactamente 24 horas', () => {
    expect(validateSlot(slotStart, new Date(2030, 10, 12, 8, 0), now)).toBeNull()
  })

  test('rechaza duraciones que no son múltiplo de 15 minutos', () => {
    expect(validateSlot(slotStart, new Date(2030, 10, 11, 8, 20), now)).toMatch(/15 minutos/)
  })
})

describe('localDateOnly (FR-019)', () => {
  test('usa el día LOCAL de inicio, no el día UTC', () => {
    expect(localDateOnly(new Date(2030, 10, 11, 23, 30))).toBe('2030-11-11')
  })
})

describe('toCalendarEvents (FR-010)', () => {
  test('diferencia Borrador, Programada y Programada con cambios sin notificar', () => {
    const events = toCalendarEvents(
      [
        schedule({ id: 1, status: 'DRAFT' }),
        schedule({ id: 2, status: 'SCHEDULED' }),
        schedule({ id: 3, status: 'SCHEDULED', has_unnotified_changes: true }),
      ] as never,
      true
    )

    expect(events.map((event) => event.extendedProps.statusLabel)).toEqual([
      'Borrador',
      'Programada',
      'Programada · Cambios sin notificar',
    ])
    expect(new Set(events.map((event) => event.classNames.join(' '))).size).toBe(3)
    expect(events[0]).toMatchObject({
      id: 'reception-schedule-1',
      start: '2030-11-11T13:00:00Z',
      end: '2030-11-11T14:00:00Z',
      editable: true,
    })
    expect(events[0].title).toContain('SOL-2-0008')
    expect(events[0].title).toContain('Inmetal S.A.S.')
  })

  // Prueba en navegador (2026-11-07): Borrador y Programada se veían del mismo gris.
  test('Borrador, Programada y Cambios sin notificar tienen colores distintos, y el Borrador va punteado', () => {
    const colors = [
      RECEPTION_STATUS_STYLES.DRAFT.color,
      RECEPTION_STATUS_STYLES.SCHEDULED.color,
      RECEPTION_STATUS_STYLES.UNNOTIFIED.color,
    ]
    expect(new Set(colors).size).toBe(3)
    // `--chart-2` y `--muted-foreground` son el mismo gris en el tema por defecto.
    expect(colors).not.toContain('var(--chart-2)')
    expect(RECEPTION_STATUS_STYLES.SCHEDULED.color).not.toBe('var(--muted-foreground)')

    const [draft, scheduled] = toCalendarEvents(
      [schedule({ id: 1, status: 'DRAFT' }), schedule({ id: 2, status: 'SCHEDULED' })] as never,
      true
    )
    expect(draft.classNames).toContain('border-dashed')
    expect(scheduled.classNames).not.toContain('border-dashed')
    expect(draft.color).not.toBe(scheduled.color)
  })

  test('no muestra las canceladas ni las no vigentes', () => {
    const events = toCalendarEvents(
      [schedule({ id: 1, status: 'CANCELLED', is_active: false }), schedule({ id: 2, is_active: false })] as never,
      true
    )
    expect(events).toEqual([])
  })

  test('el lado que pide ve los eventos en solo lectura', () => {
    const [event] = toCalendarEvents([schedule({ status: 'SCHEDULED' })] as never, false)
    expect(event.editable).toBe(false)
  })
})

describe('useReceptionCalendarState', () => {
  beforeEach(() => {
    vi.useFakeTimers({ toFake: ['Date'] })
    vi.setSystemTime(new Date(2030, 10, 10, 12, 0, 0))
    fetchUnloadRequestsMock.mockResolvedValue(page([pendingRequest]))
    fetchPlantReceptionSchedulesMock.mockResolvedValue(page([schedule()]))
    createReceptionScheduleMock.mockResolvedValue({
      plant_reception_schedule: schedule({ id: 30, unload_request_id: 7 }),
    })
    updateReceptionScheduleMock.mockResolvedValue({
      plant_reception_schedule: schedule({
        scheduled_start_at: '2030-11-11T14:00:00Z',
        scheduled_end_at: '2030-11-11T15:00:00Z',
      }),
    })
  })

  afterEach(() => {
    vi.useRealTimers()
    for (const mock of [
      fetchUnloadRequestsMock,
      fetchPlantReceptionSchedulesMock,
      createReceptionScheduleMock,
      updateReceptionScheduleMock,
      notifyReceptionScheduleMock,
      removeReceptionScheduleMock,
      fetchReceptionBranchesMock,
    ]) {
      mock.mockReset()
    }
  })

  test('carga los pendientes de autotransporte Aprobados sin cita de la sede (FR-008)', async () => {
    const { result } = renderState()

    await waitFor(() => expect(result.current.pendingRequests).toHaveLength(1))
    expect(fetchUnloadRequestsMock).toHaveBeenCalledWith(
      expect.objectContaining({
        receivingBranchId: 27,
        status: 'APPROVED',
        serviceModality: 'SELF_TRANSPORT',
        withoutReceptionSchedule: true,
      })
    )
  })

  test('el lado que pide no carga el panel de pendientes (decisión 6)', async () => {
    const { result } = await renderLoaded({ canManage: false })

    expect(fetchUnloadRequestsMock).not.toHaveBeenCalled()
    expect(result.current.pendingRequests).toEqual([])
  })

  test('carga las citas de la sede en el rango visible (start_from/start_to)', async () => {
    await renderLoaded()

    expect(fetchPlantReceptionSchedulesMock).toHaveBeenCalledWith(
      expect.objectContaining({
        receivingBranchId: 27,
        startFrom: rangeStart.toISOString(),
        startTo: new Date(rangeEnd.getTime() - 1).toISOString(),
      })
    )
  })

  test('sin sede seleccionada no pide nada', async () => {
    const { result } = renderState({ receivingBranchId: null })
    act(() => result.current.setVisibleRange(rangeStart, rangeEnd))

    await Promise.resolve()
    expect(fetchUnloadRequestsMock).not.toHaveBeenCalled()
    expect(fetchPlantReceptionSchedulesMock).not.toHaveBeenCalled()
  })

  test('al cambiar de sede vuelve a pedir pendientes y citas de la sede nueva', async () => {
    const { rerender } = await renderLoaded()

    rerender({ receivingBranchId: 31, canManage: true })

    await waitFor(() =>
      expect(fetchPlantReceptionSchedulesMock).toHaveBeenLastCalledWith(expect.objectContaining({ receivingBranchId: 31 }))
    )
    expect(fetchUnloadRequestsMock).toHaveBeenLastCalledWith(expect.objectContaining({ receivingBranchId: 31 }))
  })

  test('createDraft crea la cita con el día local y las horas en ISO, y saca la solicitud del panel', async () => {
    const { result } = await renderLoaded()
    await waitFor(() => expect(result.current.pendingRequests).toHaveLength(1))

    let outcome: Outcome | undefined
    await act(async () => {
      outcome = await result.current.createDraft(7, slotStart, slotEnd)
    })

    expect(outcome?.ok).toBe(true)
    expect(createReceptionScheduleMock).toHaveBeenCalledWith(7, {
      scheduled_date: '2030-11-11',
      scheduled_start_at: toLocalIsoWithOffset(slotStart),
      scheduled_end_at: toLocalIsoWithOffset(slotEnd),
    })
    expect(result.current.pendingRequests).toEqual([])
    expect(result.current.schedules.map((item) => item.id)).toContain(30)
  })

  test('createDraft rechaza localmente un horario en el pasado sin llamar a la API', async () => {
    const { result } = renderState()
    await waitFor(() => expect(result.current.pendingRequests).toHaveLength(1))

    let outcome: Outcome | undefined
    await act(async () => {
      outcome = await result.current.createDraft(7, new Date(2030, 10, 10, 9, 0), new Date(2030, 10, 10, 10, 0))
    })

    expect(outcome?.ok).toBe(false)
    expect(outcome?.message).toMatch(/pasó/)
    expect(createReceptionScheduleMock).not.toHaveBeenCalled()
    expect(result.current.pendingRequests).toHaveLength(1)
  })

  test('createDraft con 409 (ya hay cita vigente) avisa y recarga', async () => {
    createReceptionScheduleMock.mockRejectedValue(new ConflictError('Esta solicitud ya tiene una cita vigente.'))
    const { result } = await renderLoaded()
    const callsBefore = fetchPlantReceptionSchedulesMock.mock.calls.length

    await act(async () => {
      await result.current.createDraft(7, slotStart, slotEnd)
    })

    expect(result.current.feedback).toEqual({ kind: 'error', message: 'Esta solicitud ya tiene una cita vigente.' })
    await waitFor(() => expect(fetchPlantReceptionSchedulesMock.mock.calls.length).toBeGreaterThan(callsBefore))
  })

  test('moveSlot actualiza la cita con el horario nuevo', async () => {
    const { result } = await renderLoaded()
    const newStart = new Date(2030, 10, 11, 9, 0)
    const newEnd = new Date(2030, 10, 11, 10, 0)

    let outcome: Outcome | undefined
    await act(async () => {
      outcome = await result.current.moveSlot(12, newStart, newEnd)
    })

    expect(outcome?.ok).toBe(true)
    // /code-review: concurrencia optimista con el `updated_at` de la cita vista.
    expect(updateReceptionScheduleMock).toHaveBeenCalledWith(12, {
      scheduled_date: '2030-11-11',
      scheduled_start_at: toLocalIsoWithOffset(newStart),
      scheduled_end_at: toLocalIsoWithOffset(newEnd),
      expected_updated_at: '2030-11-10T15:00:00Z',
    })
    expect(result.current.schedules[0].scheduled_start_at).toBe('2030-11-11T14:00:00Z')
  })

  // Bug en navegador (2026-11-07): tras un cambio exitoso, el siguiente usaba
  // el `updated_at` viejo y el backend respondía 409.
  test('dos moveSlot seguidos mandan cada uno el updated_at de la respuesta anterior', async () => {
    updateReceptionScheduleMock
      .mockResolvedValueOnce({ plant_reception_schedule: schedule({ updated_at: '2030-11-10T15:05:00Z' }) })
      .mockResolvedValueOnce({ plant_reception_schedule: schedule({ updated_at: '2030-11-10T15:06:00Z' }) })
    const { result } = await renderLoaded()

    await act(async () => {
      await result.current.moveSlot(12, new Date(2030, 10, 11, 9, 0), new Date(2030, 10, 11, 10, 0))
    })
    await act(async () => {
      await result.current.moveSlot(12, new Date(2030, 10, 11, 9, 0), new Date(2030, 10, 11, 11, 0))
    })

    expect(updateReceptionScheduleMock.mock.calls[0][1].expected_updated_at).toBe('2030-11-10T15:00:00Z')
    expect(updateReceptionScheduleMock.mock.calls[1][1].expected_updated_at).toBe('2030-11-10T15:05:00Z')
    expect(result.current.schedules[0].updated_at).toBe('2030-11-10T15:06:00Z')
  })

  test('un segundo cambio lanzado antes de que responda el primero espera y usa el updated_at nuevo', async () => {
    let resolveFirst: (value: unknown) => void = () => {}
    updateReceptionScheduleMock
      .mockImplementationOnce(() => new Promise((resolve) => (resolveFirst = resolve)))
      .mockResolvedValueOnce({ plant_reception_schedule: schedule({ updated_at: '2030-11-10T15:06:00Z' }) })
    const { result } = await renderLoaded()

    let first: Promise<unknown> = Promise.resolve()
    let second: Promise<unknown> = Promise.resolve()
    act(() => {
      first = result.current.moveSlot(12, new Date(2030, 10, 11, 9, 0), new Date(2030, 10, 11, 10, 0))
      second = result.current.moveSlot(12, new Date(2030, 10, 11, 9, 0), new Date(2030, 10, 11, 11, 0))
    })
    await waitFor(() => expect(updateReceptionScheduleMock).toHaveBeenCalledTimes(1))

    await act(async () => {
      resolveFirst({ plant_reception_schedule: schedule({ updated_at: '2030-11-10T15:05:00Z' }) })
      await first
      await second
    })

    expect(updateReceptionScheduleMock).toHaveBeenCalledTimes(2)
    expect(updateReceptionScheduleMock.mock.calls[1][1].expected_updated_at).toBe('2030-11-10T15:05:00Z')
  })

  test('tras notificar, quitar usa el updated_at que devolvió la notificación', async () => {
    notifyReceptionScheduleMock.mockResolvedValue({
      plant_reception_schedule: schedule({ status: 'SCHEDULED', updated_at: '2030-11-10T15:10:00Z' }),
      notification: { id: 3, kind: 'SCHEDULED', slot_start_at: '', previous_start_at: null, notified_at: '', recipients: [] },
    })
    removeReceptionScheduleMock.mockResolvedValue(null)
    const { result } = await renderLoaded()

    await act(async () => {
      await result.current.notify(12)
      await result.current.remove(12)
    })

    expect(removeReceptionScheduleMock).toHaveBeenCalledWith(12, { expectedUpdatedAt: '2030-11-10T15:10:00Z' })
  })

  test('moveSlot con 422 devuelve ok=false (el workspace revierte) y muestra el motivo, sin recargar', async () => {
    updateReceptionScheduleMock.mockRejectedValue(
      new ApiValidationError('Error', { scheduled_start_at: ['La cita no puede empezar en el pasado.'] })
    )
    const { result } = await renderLoaded()
    const callsBefore = fetchPlantReceptionSchedulesMock.mock.calls.length

    let outcome: Outcome | undefined
    await act(async () => {
      outcome = await result.current.moveSlot(12, new Date(2030, 10, 11, 9, 0), new Date(2030, 10, 11, 10, 0))
    })

    expect(outcome?.ok).toBe(false)
    expect(result.current.feedback).toEqual({ kind: 'error', message: 'La cita no puede empezar en el pasado.' })
    expect(result.current.schedules[0].scheduled_start_at).toBe('2030-11-11T13:00:00Z')
    expect(fetchPlantReceptionSchedulesMock.mock.calls.length).toBe(callsBefore)
  })

  test('moveSlot con 409 devuelve ok=false, avisa y recarga el calendario (FR-020)', async () => {
    updateReceptionScheduleMock.mockRejectedValue(new ConflictError('La cita cambió mientras tanto.'))
    const { result } = await renderLoaded()
    const callsBefore = fetchPlantReceptionSchedulesMock.mock.calls.length

    let outcome: Outcome | undefined
    await act(async () => {
      outcome = await result.current.moveSlot(12, new Date(2030, 10, 11, 9, 0), new Date(2030, 10, 11, 10, 0))
    })

    expect(outcome?.ok).toBe(false)
    expect(outcome?.conflict).toBe(true)
    expect(result.current.feedback?.message).toMatch(/cambió/)
    await waitFor(() => expect(fetchPlantReceptionSchedulesMock.mock.calls.length).toBeGreaterThan(callsBefore))
  })

  test('moveSlot valida la duración localmente (más de 24 horas)', async () => {
    const { result } = await renderLoaded()

    let outcome: Outcome | undefined
    await act(async () => {
      outcome = await result.current.moveSlot(12, slotStart, new Date(2030, 10, 12, 9, 0))
    })

    expect(outcome?.ok).toBe(false)
    expect(outcome?.message).toMatch(/24 horas/)
    expect(updateReceptionScheduleMock).not.toHaveBeenCalled()
  })

  test('notify reemplaza la cita por la Programada y guarda la notificación (T027)', async () => {
    const notification = {
      id: 3,
      kind: 'SCHEDULED',
      slot_start_at: '2030-11-11T13:00:00Z',
      previous_start_at: null,
      notified_at: '2030-11-10T17:00:00Z',
      recipients: [{ email: 'a***@immetal.com', source: 'LOGISTICS', status: 'QUEUED' }],
    }
    notifyReceptionScheduleMock.mockResolvedValue({
      plant_reception_schedule: schedule({ status: 'SCHEDULED', last_notified_at: '2030-11-10T17:00:00Z' }),
      notification,
    })
    const { result } = await renderLoaded()

    let outcome: Outcome | undefined
    await act(async () => {
      outcome = await result.current.notify(12)
    })

    expect(outcome?.ok).toBe(true)
    expect(notifyReceptionScheduleMock).toHaveBeenCalledWith(12, { expectedUpdatedAt: '2030-11-10T15:00:00Z' })
    expect(result.current.schedules[0].status).toBe('SCHEDULED')
    expect(result.current.lastNotifications[12]).toEqual(notification)
  })

  test('notify sin destinatarios (422) devuelve el mensaje y no cambia el estado (FR-016)', async () => {
    notifyReceptionScheduleMock.mockRejectedValue(
      new ApiValidationError('Error', {
        recipients: ['No hay destinatarios con correo para notificar este agendamiento.'],
      })
    )
    const { result } = await renderLoaded()

    let outcome: Outcome | undefined
    await act(async () => {
      outcome = await result.current.notify(12)
    })

    expect(outcome).toEqual({ ok: false, message: 'No hay destinatarios con correo para notificar este agendamiento.' })
    expect(result.current.schedules[0].status).toBe('DRAFT')
  })

  // Revisión de seguridad: notify, crear y quitar tienen límite de frecuencia.
  test('notify con 429 muestra el mensaje del límite, sin recargar ni reintentar', async () => {
    notifyReceptionScheduleMock.mockRejectedValue(new RateLimitError(30))
    const { result } = await renderLoaded()
    const callsBefore = fetchPlantReceptionSchedulesMock.mock.calls.length

    let outcome: Outcome | undefined
    await act(async () => {
      outcome = await result.current.notify(12)
    })

    expect(outcome?.ok).toBe(false)
    expect(outcome?.conflict).toBeUndefined()
    expect(outcome?.message).toMatch(/30 segundos/)
    expect(result.current.feedback).toEqual({ kind: 'error', message: outcome?.message })
    expect(notifyReceptionScheduleMock).toHaveBeenCalledTimes(1)
    expect(fetchPlantReceptionSchedulesMock.mock.calls.length).toBe(callsBefore)
  })

  test('crear y quitar con 429 también muestran el mensaje del límite', async () => {
    createReceptionScheduleMock.mockRejectedValue(new RateLimitError(15))
    removeReceptionScheduleMock.mockRejectedValue(new RateLimitError(15))
    const { result } = await renderLoaded()

    let created: Outcome | undefined
    let removed: Outcome | undefined
    await act(async () => {
      created = await result.current.createDraft(7, slotStart, slotEnd)
      removed = await result.current.remove(12)
    })

    expect(created?.message).toMatch(/15 segundos/)
    expect(removed?.message).toMatch(/15 segundos/)
    expect(result.current.schedules).toHaveLength(1)
  })

  test('notify con 409 recarga', async () => {
    notifyReceptionScheduleMock.mockRejectedValue(new ConflictError('La cita cambió mientras tanto.'))
    const { result } = await renderLoaded()
    const callsBefore = fetchPlantReceptionSchedulesMock.mock.calls.length

    let outcome: Outcome | undefined
    await act(async () => {
      outcome = await result.current.notify(12)
    })

    expect(outcome?.ok).toBe(false)
    expect(outcome?.conflict).toBe(true)
    await waitFor(() => expect(fetchPlantReceptionSchedulesMock.mock.calls.length).toBeGreaterThan(callsBefore))
  })

  test('remove de un Borrador (204) lo saca del calendario y recarga los pendientes', async () => {
    removeReceptionScheduleMock.mockResolvedValue(null)
    const { result } = await renderLoaded()
    const pendingCallsBefore = fetchUnloadRequestsMock.mock.calls.length

    let outcome: Outcome | undefined
    await act(async () => {
      outcome = await result.current.remove(12)
    })

    expect(outcome?.ok).toBe(true)
    expect(removeReceptionScheduleMock).toHaveBeenCalledWith(12, { expectedUpdatedAt: '2030-11-10T15:00:00Z' })
    expect(result.current.schedules).toEqual([])
    await waitFor(() => expect(fetchUnloadRequestsMock.mock.calls.length).toBeGreaterThan(pendingCallsBefore))
  })

  test('remove de una Programada la cancela y notifica (decisión 13): sale del calendario', async () => {
    fetchPlantReceptionSchedulesMock.mockResolvedValue(page([schedule({ status: 'SCHEDULED' })]))
    removeReceptionScheduleMock.mockResolvedValue({
      plant_reception_schedule: schedule({ status: 'CANCELLED', is_active: false }),
      notification: { id: 4, kind: 'CANCELLED', slot_start_at: '', previous_start_at: null, notified_at: '', recipients: [] },
    })
    const { result } = await renderLoaded()

    await act(async () => {
      await result.current.remove(12)
    })

    expect(result.current.schedules).toEqual([])
    expect(result.current.feedback?.kind).toBe('success')
  })

  test('remove de una Programada sin destinatarios (422) no la quita (FR-018)', async () => {
    fetchPlantReceptionSchedulesMock.mockResolvedValue(page([schedule({ status: 'SCHEDULED' })]))
    removeReceptionScheduleMock.mockRejectedValue(
      new ApiValidationError('Error', {
        recipients: ['No hay destinatarios con correo para notificar este agendamiento.'],
      })
    )
    const { result } = await renderLoaded()

    let outcome: Outcome | undefined
    await act(async () => {
      outcome = await result.current.remove(12)
    })

    expect(outcome?.ok).toBe(false)
    expect(outcome?.message).toMatch(/destinatarios/)
    expect(result.current.schedules).toHaveLength(1)
  })

  test('el evento de fondo marca la fecha deseada de la solicitud resaltada (US1, escenario 2)', async () => {
    const { result } = renderState()
    await waitFor(() => expect(result.current.pendingRequests).toHaveLength(1))

    expect(result.current.desiredArrivalEvent).toBeNull()
    act(() => result.current.setHighlightedRequestId(7))

    expect(result.current.desiredArrivalEvent).toMatchObject({
      start: '2030-11-10T13:00:00Z',
      display: 'background',
    })
    act(() => result.current.setHighlightedRequestId(null))
    expect(result.current.desiredArrivalEvent).toBeNull()
  })
})

describe('useReceptionBranchOptions (/code-review: GET plant-reception-schedules/branches)', () => {
  afterEach(() => {
    fetchReceptionBranchesMock.mockReset()
    fetchUnloadRequestsMock.mockReset()
  })

  const branchesResponse = {
    branches: [
      { id: 27, name: 'Planta Norte', organization: { id: 5, legal_name: 'EcoGestor SAS' }, own: true },
      // Lado que pide (decisiones 6 y 16): sede receptora de otra organización.
      { id: 40, name: 'Planta Gestor Sur', organization: { id: 9, legal_name: 'Gestor Sur SAS' }, own: false },
    ],
  }

  test('un tenant pide sus sedes visibles sin organization_id y sin recorrer las solicitudes', async () => {
    fetchReceptionBranchesMock.mockResolvedValue(branchesResponse)

    const { result } = renderHook(() => useReceptionBranchOptions({ organizationId: 5, isPlatformStaff: false }))

    await waitFor(() => expect(result.current.branches).toHaveLength(2))
    expect(fetchReceptionBranchesMock).toHaveBeenCalledWith({})
    expect(fetchUnloadRequestsMock).not.toHaveBeenCalled()
    expect(result.current.branches).toEqual([
      { id: 27, name: 'Planta Norte', organizationId: 5, isOwn: true },
      { id: 40, name: 'Planta Gestor Sur', organizationId: 9, isOwn: false },
    ])
  })

  test('isLoading es true mientras llega la respuesta y false cuando llega, aunque venga vacía', async () => {
    let resolve: (value: unknown) => void = () => {}
    fetchReceptionBranchesMock.mockImplementation(() => new Promise((r) => (resolve = r)))

    const { result } = renderHook(() => useReceptionBranchOptions({ organizationId: 5, isPlatformStaff: false }))

    await waitFor(() => expect(result.current.isLoading).toBe(true))
    await act(async () => resolve({ branches: [] }))
    expect(result.current.isLoading).toBe(false)
    expect(result.current.branches).toEqual([])
  })

  test('sin organización no está cargando', () => {
    const { result } = renderHook(() => useReceptionBranchOptions({ organizationId: null, isPlatformStaff: true }))
    expect(result.current.isLoading).toBe(false)
  })

  test('el personal de EcoLink pide las sedes de la organización escogida', async () => {
    fetchReceptionBranchesMock.mockResolvedValue({ branches: [branchesResponse.branches[0]] })

    const { result } = renderHook(() => useReceptionBranchOptions({ organizationId: 5, isPlatformStaff: true }))

    await waitFor(() => expect(result.current.branches).toHaveLength(1))
    expect(fetchReceptionBranchesMock).toHaveBeenCalledWith({ organizationId: 5 })
  })

  test('si falla, expone el error y no deja opciones', async () => {
    fetchReceptionBranchesMock.mockRejectedValue(new Error('boom'))

    const { result } = renderHook(() => useReceptionBranchOptions({ organizationId: 5, isPlatformStaff: false }))

    await waitFor(() => expect(result.current.error).toBe('boom'))
    expect(result.current.branches).toEqual([])
  })

  test('sin organización no pide nada', async () => {
    const { result } = renderHook(() => useReceptionBranchOptions({ organizationId: null, isPlatformStaff: true }))
    await Promise.resolve()
    expect(fetchReceptionBranchesMock).not.toHaveBeenCalled()
    expect(result.current.branches).toEqual([])
  })
})
