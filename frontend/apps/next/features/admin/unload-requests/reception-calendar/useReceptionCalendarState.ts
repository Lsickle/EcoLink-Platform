import { useCallback, useEffect, useMemo, useRef, useState } from 'react'
import {
  ApiValidationError,
  ConflictError,
  createReceptionSchedule,
  fetchPlantReceptionSchedules,
  fetchReceptionBranches,
  fetchUnloadRequests,
  notifyReceptionSchedule,
  removeReceptionSchedule,
  updateReceptionSchedule,
  type AdminReceptionSchedule,
  type AdminUnloadRequest,
  type ReceptionScheduleNotification,
  type ReceptionScheduleSlotPayload,
} from 'app/features/admin/api'
import { toLocalIsoWithOffset } from 'app/features/admin/dateTimeLocal'
import { fetchAllPages } from 'app/features/admin/fetchAllPages'

// Spec 010 (FR-009, decisión 3): franjas de 15 minutos a 24 horas, en saltos
// de 15 minutos. El backend revalida lo mismo (422); esto solo evita la ida y
// vuelta y permite que `eventAllow` impida soltar donde no se puede.
const SLOT_STEP_MS = 15 * 60 * 1000
const MAX_DURATION_MS = 24 * 60 * 60 * 1000
const PAGE_SIZE = 100

const pad = (n: number) => String(n).padStart(2, '0')

/** Día LOCAL (del navegador) de un instante, "YYYY-MM-DD" (FR-019). */
export function localDateOnly(date: Date): string {
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`
}

/** Mensaje de error si la franja no es válida, o `null` si lo es. */
export function validateSlot(start: Date, end: Date, now: Date = new Date()): string | null {
  if (start.getTime() < now.getTime()) {
    return 'No se puede programar una cita en una hora que ya pasó.'
  }
  const duration = end.getTime() - start.getTime()
  if (duration > MAX_DURATION_MS) {
    return 'La cita no puede durar más de 24 horas.'
  }
  if (duration < SLOT_STEP_MS || duration % SLOT_STEP_MS !== 0) {
    return 'La cita debe durar al menos 15 minutos, en saltos de 15 minutos.'
  }
  return null
}

/**
 * Cuerpo de crear/mover: día local de inicio + instantes con el offset local
 * (FR-019). En Z, una franja desde las 19:00 en Bogotá caía en "otro día"
 * para el servidor (/code-review).
 */
export function toSlotPayload(start: Date, end: Date): ReceptionScheduleSlotPayload {
  return {
    scheduled_date: localDateOnly(start),
    scheduled_start_at: toLocalIsoWithOffset(start),
    scheduled_end_at: toLocalIsoWithOffset(end),
  }
}

export function receptionStatusLabel(schedule: Pick<AdminReceptionSchedule, 'status' | 'has_unnotified_changes'>): string {
  if (schedule.status === 'DRAFT') return 'Borrador'
  if (schedule.status === 'CANCELLED') return 'Cancelada'
  return schedule.has_unnotified_changes ? 'Programada · Cambios sin notificar' : 'Programada'
}

// Estado visible por evento (FR-010). El tema de `EventCalendar` pinta cada
// evento con `--fc-event-color`, que FullCalendar toma de `color`; las clases
// quedan como gancho estable (pruebas, estilos puntuales). La leyenda del
// workspace usa los mismos colores.
//
// Prueba en navegador (2026-11-07): `--chart-2` es el mismo gris que
// `--muted-foreground` en el tema por defecto y Borrador y Programada no se
// distinguían. Colores fijos de la escala de Tailwind v4, legibles en claro y
// oscuro (el tema mezcla el color al 25 % con el fondo y usa el color pleno en
// el borde): Borrador en gris pizarra con borde punteado, Programada en
// esmeralda, Cambios sin notificar en ámbar.
export const RECEPTION_STATUS_STYLES = {
  DRAFT: {
    classNames: ['reception-event', 'reception-event--draft', 'border-dashed'],
    color: 'oklch(0.554 0.046 257.417)',
  },
  SCHEDULED: { classNames: ['reception-event', 'reception-event--scheduled'], color: 'oklch(0.596 0.145 163.225)' },
  UNNOTIFIED: { classNames: ['reception-event', 'reception-event--unnotified'], color: 'oklch(0.769 0.188 70.08)' },
} as const

export interface ReceptionCalendarEvent {
  id: string
  title: string
  start: string
  end: string
  editable: boolean
  color: string
  classNames: string[]
  extendedProps: {
    scheduleId: number
    status: AdminReceptionSchedule['status']
    hasUnnotifiedChanges: boolean
    statusLabel: string
  }
}

/** Citas vigentes -> eventos de FullCalendar. Las canceladas no se muestran (FR-010). */
export function toCalendarEvents(schedules: AdminReceptionSchedule[], canManage: boolean): ReceptionCalendarEvent[] {
  return schedules
    .filter((schedule) => schedule.is_active && schedule.status !== 'CANCELLED')
    .map((schedule) => {
      const style =
        schedule.status === 'DRAFT'
          ? RECEPTION_STATUS_STYLES.DRAFT
          : schedule.has_unnotified_changes
            ? RECEPTION_STATUS_STYLES.UNNOTIFIED
            : RECEPTION_STATUS_STYLES.SCHEDULED
      const generator = schedule.unload_request?.generator_organization?.legal_name ?? '—'
      const statusLabel = receptionStatusLabel(schedule)
      return {
        id: `reception-schedule-${schedule.id}`,
        // El estado va también en el texto: el color solo no basta (accesibilidad).
        title: `${schedule.unload_request?.request_number ?? `#${schedule.unload_request_id}`} · ${generator} · ${statusLabel}`,
        start: schedule.scheduled_start_at,
        end: schedule.scheduled_end_at,
        editable: canManage,
        color: style.color,
        classNames: [...style.classNames],
        extendedProps: {
          scheduleId: schedule.id,
          status: schedule.status,
          hasUnnotifiedChanges: schedule.has_unnotified_changes,
          statusLabel,
        },
      }
    })
}

export type ActionOutcome = { ok: true; message?: string } | { ok: false; message: string; conflict?: boolean }

export type CalendarFeedback = { kind: 'error' | 'success'; message: string } | null

function errorMessage(error: unknown): string {
  if (error instanceof ApiValidationError) {
    const first = Object.values(error.errors).find((messages) => messages.length > 0)?.[0]
    return first ?? error.message
  }
  return error instanceof Error ? error.message : 'Error inesperado.'
}

/** Error de la API -> `ActionOutcome`: el 422 trae su primer mensaje; el 409 (FR-020) se marca `conflict`. */
export function outcomeFromError(error: unknown, conflictMessage?: string): ActionOutcome {
  if (error instanceof ConflictError) {
    return { ok: false, message: conflictMessage ?? errorMessage(error), conflict: true }
  }
  return { ok: false, message: errorMessage(error) }
}

/**
 * Estado del Calendario de Recepciones (spec 010, US1–US2), separado de
 * FullCalendar para poder probarlo en Vitest (FullCalendar no se renderiza en
 * jsdom). Cada operación devuelve `{ ok }`: el workspace hace `revert()` del
 * evento cuando `ok` es `false`. Un 409 (FR-020) además recarga el
 * calendario y los pendientes.
 *
 * `canManage` = permiso `plant_reception_schedules.manage` y ser del lado que
 * recibe (dueño de la sede) o personal de EcoLink (FR-002). Sin él, no se
 * carga el panel de pendientes y los eventos son de solo lectura (decisión 6).
 */
export function useReceptionCalendarState({
  receivingBranchId,
  canManage,
}: {
  receivingBranchId: number | null
  canManage: boolean
}) {
  const [range, setRange] = useState<{ start: Date; end: Date } | null>(null)
  const [pendingRequests, setPendingRequests] = useState<AdminUnloadRequest[]>([])
  const [schedules, setSchedules] = useState<AdminReceptionSchedule[]>([])
  const [isLoading, setIsLoading] = useState(false)
  const [feedback, setFeedback] = useState<CalendarFeedback>(null)
  const [lastNotifications, setLastNotifications] = useState<Record<number, ReceptionScheduleNotification>>({})
  const [highlightedRequestId, setHighlightedRequestId] = useState<number | null>(null)
  const [pendingReloadKey, setPendingReloadKey] = useState(0)
  const [schedulesReloadKey, setSchedulesReloadKey] = useState(0)

  // Lectura síncrona de las citas que se están viendo, para el
  // `expected_updated_at` sin rehacer los callbacks en cada carga.
  const schedulesRef = useRef(schedules)
  schedulesRef.current = schedules

  // Bug en navegador (2026-11-07): un cambio lanzado antes de que llegara la
  // respuesta del anterior (mover y enseguida redimensionar) mandaba el
  // `updated_at` viejo y el backend respondía 409. Los cambios se encolan y
  // cada respuesta actualiza la referencia en el acto, sin esperar el render.
  const mutationQueueRef = useRef<Promise<unknown>>(Promise.resolve())
  const enqueue = useCallback(<T,>(task: () => Promise<T>): Promise<T> => {
    const run = mutationQueueRef.current.then(task, task)
    mutationQueueRef.current = run.catch(() => undefined)
    return run
  }, [])

  const commitSchedules = useCallback((update: (current: AdminReceptionSchedule[]) => AdminReceptionSchedule[]) => {
    const next = update(schedulesRef.current)
    schedulesRef.current = next
    setSchedules(next)
  }, [])

  const rangeStartMs = range?.start.getTime() ?? null
  const rangeEndMs = range?.end.getTime() ?? null

  const setVisibleRange = useCallback((start: Date, end: Date) => {
    setRange((current) =>
      current && current.start.getTime() === start.getTime() && current.end.getTime() === end.getTime()
        ? current
        : { start, end }
    )
  }, [])

  // Panel de pendientes (FR-008): solo para la planta.
  useEffect(() => {
    if (receivingBranchId == null || !canManage) {
      setPendingRequests([])
      return
    }
    let cancelled = false
    fetchAllPages((pageNumber) =>
      fetchUnloadRequests({
        page: pageNumber,
        perPage: PAGE_SIZE,
        receivingBranchId,
        status: 'APPROVED',
        serviceModality: 'SELF_TRANSPORT',
        withoutReceptionSchedule: true,
      })
    )
      .then((rows) => {
        if (!cancelled) setPendingRequests(rows)
      })
      .catch((error) => {
        if (cancelled) return
        setPendingRequests([])
        setFeedback({ kind: 'error', message: errorMessage(error) })
      })
    return () => {
      cancelled = true
    }
  }, [receivingBranchId, canManage, pendingReloadKey])

  // Citas del rango visible (FR-010). `start_to` es inclusivo en el backend y
  // el `end` de FullCalendar es exclusivo: se resta 1 ms.
  useEffect(() => {
    if (receivingBranchId == null || rangeStartMs == null || rangeEndMs == null) {
      setSchedules([])
      return
    }
    let cancelled = false
    setIsLoading(true)
    fetchAllPages((pageNumber) =>
      fetchPlantReceptionSchedules({
        receivingBranchId,
        startFrom: new Date(rangeStartMs).toISOString(),
        startTo: new Date(rangeEndMs - 1).toISOString(),
        page: pageNumber,
        perPage: PAGE_SIZE,
      })
    )
      .then((rows) => {
        if (!cancelled) setSchedules(rows.filter((row) => row.is_active && row.status !== 'CANCELLED'))
      })
      .catch((error) => {
        if (!cancelled) setFeedback({ kind: 'error', message: errorMessage(error) })
      })
      .finally(() => {
        if (!cancelled) setIsLoading(false)
      })
    return () => {
      cancelled = true
    }
  }, [receivingBranchId, rangeStartMs, rangeEndMs, schedulesReloadKey])

  const reload = useCallback(() => {
    setSchedulesReloadKey((key) => key + 1)
    setPendingReloadKey((key) => key + 1)
  }, [])

  const fail = useCallback(
    (error: unknown): ActionOutcome => {
      const outcome = outcomeFromError(error)
      if (!outcome.ok) setFeedback({ kind: 'error', message: outcome.message })
      if (!outcome.ok && outcome.conflict) reload()
      return outcome
    },
    [reload]
  )

  const replaceSchedule = useCallback(
    (updated: AdminReceptionSchedule) => {
      commitSchedules((current) => current.map((item) => (item.id === updated.id ? updated : item)))
    },
    [commitSchedules]
  )

  const createDraft = useCallback(
    async (unloadRequestId: number, start: Date, end: Date): Promise<ActionOutcome> => {
      const invalid = validateSlot(start, end)
      if (invalid) {
        setFeedback({ kind: 'error', message: invalid })
        return { ok: false, message: invalid }
      }
      return enqueue(async (): Promise<ActionOutcome> => {
        try {
          const { plant_reception_schedule: created } = await createReceptionSchedule(unloadRequestId, toSlotPayload(start, end))
          commitSchedules((current) => [...current.filter((item) => item.id !== created.id), created])
          setPendingRequests((current) => current.filter((item) => item.id !== unloadRequestId))
          setHighlightedRequestId(null)
          setFeedback(null)
          return { ok: true }
        } catch (error) {
          return fail(error)
        }
      })
    },
    [fail, enqueue, commitSchedules]
  )

  const moveSlot = useCallback(
    async (scheduleId: number, start: Date, end: Date): Promise<ActionOutcome> => {
      const invalid = validateSlot(start, end)
      if (invalid) {
        setFeedback({ kind: 'error', message: invalid })
        return { ok: false, message: invalid }
      }
      return enqueue(async (): Promise<ActionOutcome> => {
        // Concurrencia optimista (/code-review): el `updated_at` más reciente de la cita.
        const current = schedulesRef.current.find((item) => item.id === scheduleId)
        if (!current) return { ok: false, message: 'La cita ya no está en el calendario.' }
        try {
          const { plant_reception_schedule: updated } = await updateReceptionSchedule(scheduleId, {
            ...toSlotPayload(start, end),
            expected_updated_at: current.updated_at,
          })
          replaceSchedule(updated)
          setFeedback(null)
          return { ok: true }
        } catch (error) {
          return fail(error)
        }
      })
    },
    [fail, replaceSchedule, enqueue]
  )

  const notify = useCallback(
    (scheduleId: number): Promise<ActionOutcome> =>
      enqueue(async (): Promise<ActionOutcome> => {
        const current = schedulesRef.current.find((item) => item.id === scheduleId)
        if (!current) return { ok: false, message: 'La cita ya no está en el calendario.' }
        try {
          const { plant_reception_schedule: updated, notification } = await notifyReceptionSchedule(scheduleId, {
            expectedUpdatedAt: current.updated_at,
          })
          replaceSchedule(updated)
          setLastNotifications((previous) => ({ ...previous, [scheduleId]: notification }))
          const message = 'Se notificó el agendamiento por correo.'
          setFeedback({ kind: 'success', message })
          return { ok: true, message }
        } catch (error) {
          return fail(error)
        }
      }),
    [fail, replaceSchedule, enqueue]
  )

  // Decisión 13 (FR-018): en DRAFT se borra (204); en SCHEDULED se cancela y
  // se notifica en el mismo paso. Si no hay destinatarios (422), no se quita.
  const remove = useCallback(
    (scheduleId: number): Promise<ActionOutcome> =>
      enqueue(async (): Promise<ActionOutcome> => {
        const current = schedulesRef.current.find((item) => item.id === scheduleId)
        if (!current) return { ok: false, message: 'La cita ya no está en el calendario.' }
        try {
          const response = await removeReceptionSchedule(scheduleId, { expectedUpdatedAt: current.updated_at })
          commitSchedules((previous) => previous.filter((item) => item.id !== scheduleId))
          if (response?.notification) {
            setLastNotifications((previous) => ({ ...previous, [scheduleId]: response.notification }))
          }
          setPendingReloadKey((key) => key + 1)
          const message = response ? 'Se canceló la cita y se notificó por correo.' : 'Se quitó la cita.'
          setFeedback({ kind: 'success', message })
          return { ok: true, message }
        } catch (error) {
          return fail(error)
        }
      }),
    [fail, enqueue, commitSchedules]
  )

  // US1, escenario 2: la fecha deseada del Generador como evento de fondo.
  const desiredArrivalEvent = useMemo(() => {
    if (highlightedRequestId == null) return null
    const request = pendingRequests.find((item) => item.id === highlightedRequestId)
    if (!request?.estimated_arrival_at) return null
    const start = new Date(request.estimated_arrival_at)
    if (Number.isNaN(start.getTime())) return null
    return {
      id: `desired-arrival-${request.id}`,
      start: request.estimated_arrival_at,
      end: new Date(start.getTime() + 60 * 60 * 1000).toISOString(),
      display: 'background' as const,
      classNames: ['reception-event--desired'],
    }
  }, [highlightedRequestId, pendingRequests])

  const events = useMemo(() => toCalendarEvents(schedules, canManage), [schedules, canManage])

  return {
    pendingRequests,
    schedules,
    events,
    isLoading,
    feedback,
    clearFeedback: () => setFeedback(null),
    lastNotifications,
    highlightedRequestId,
    setHighlightedRequestId,
    desiredArrivalEvent,
    setVisibleRange,
    reload,
    createDraft,
    moveSlot,
    notify,
    remove,
  }
}

export interface ReceptionBranchOption {
  id: number
  name: string
  organizationId: number
  /** `true`: sede de la organización actora (la planta). `false`: sede receptora de otra organización (lado que pide). */
  isOwn: boolean
}

/**
 * Opciones del selector de sede (FR-007), desde
 * `GET plant-reception-schedules/branches` (/code-review): el backend resuelve
 * qué sedes receptoras ve el actor. `own` (sede de su organización) es donde
 * programa; las demás son del lado que pide, en solo lectura (decisiones 6 y
 * 16). El personal de EcoLink manda la organización escogida.
 */
export function useReceptionBranchOptions({
  organizationId,
  isPlatformStaff,
}: {
  organizationId: number | null
  isPlatformStaff: boolean
}) {
  const [branches, setBranches] = useState<ReceptionBranchOption[]>([])
  const [error, setError] = useState<string | null>(null)
  const [isLoading, setIsLoading] = useState(false)

  useEffect(() => {
    if (organizationId == null) {
      setBranches([])
      setIsLoading(false)
      return
    }
    let cancelled = false
    setIsLoading(true)
    fetchReceptionBranches(isPlatformStaff ? { organizationId } : {})
      .then((result) => {
        if (cancelled) return
        setBranches(
          result.branches.map((branch) => ({
            id: branch.id,
            name: branch.name,
            organizationId: branch.organization.id,
            isOwn: branch.own,
          }))
        )
        setError(null)
      })
      .catch((caught) => {
        if (cancelled) return
        setBranches([])
        setError(errorMessage(caught))
      })
      .finally(() => {
        if (!cancelled) setIsLoading(false)
      })
    return () => {
      cancelled = true
    }
  }, [organizationId, isPlatformStaff])

  return { branches, error, isLoading }
}
