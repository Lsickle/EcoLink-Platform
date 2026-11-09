'use client'

import { useEffect, useState } from 'react'
import Link from 'next/link'
import { CalendarDaysIcon } from 'lucide-react'
import { Button, buttonVariants } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import {
  createReceptionSchedule,
  notifyReceptionSchedule,
  removeReceptionSchedule,
  updateReceptionSchedule,
  type AdminReceptionSchedule,
  type ReceptionScheduleNotification,
} from 'app/features/admin/api'
import { dateTimeLocalToIso, isoToDateTimeLocal } from 'app/features/admin/dateTimeLocal'
import { ReceptionScheduleActions } from './reception-calendar/ReceptionScheduleActions'
import { ReceptionScheduleSummary } from './reception-calendar/ReceptionScheduleSummary'
import {
  outcomeFromError,
  toSlotPayload,
  validateSlot,
  type ActionOutcome,
} from './reception-calendar/useReceptionCalendarState'

const CONFLICT_NOTICE = 'La cita cambió mientras la revisaba. Se recargó la versión actual; revísela antes de continuar.'
const ONE_HOUR_MS = 60 * 60 * 1000

// Franja capturada en `datetime-local` (hora local) -> instantes, con las
// mismas reglas que el calendario (pasado, 15 min a 24 h, saltos de 15 min).
function parseSlot(startLocal: string, endLocal: string): { start: Date; end: Date } | string {
  const startIso = dateTimeLocalToIso(startLocal)
  const endIso = dateTimeLocalToIso(endLocal)
  if (!startIso || !endIso) return 'Complete el inicio y el fin estimado.'
  const start = new Date(startIso)
  const end = new Date(endIso)
  return validateSlot(start, end) ?? { start, end }
}

function initialSlot(schedule: AdminReceptionSchedule | null, desiredArrivalAt: string | null): { start: string; end: string } {
  if (schedule) {
    return { start: isoToDateTimeLocal(schedule.scheduled_start_at), end: isoToDateTimeLocal(schedule.scheduled_end_at) }
  }
  // La fecha deseada del Generador como punto de partida (decisión 2), de 1 hora.
  const desired = desiredArrivalAt ? new Date(desiredArrivalAt) : null
  if (desired && !Number.isNaN(desired.getTime())) {
    return {
      start: isoToDateTimeLocal(desired.toISOString()),
      end: isoToDateTimeLocal(new Date(desired.getTime() + ONE_HOUR_MS).toISOString()),
    }
  }
  return { start: '', end: '' }
}

export interface ReceptionSchedulePanelProps {
  unloadRequestId: number | string
  unloadRequestStatusCode: string | undefined
  /** Cita vigente (`active_reception_schedule`). */
  schedule: AdminReceptionSchedule | null
  /** Dueño de la sede receptora o personal de EcoLink: ve los Borradores y el historial de envíos. */
  isReceivingSide: boolean
  /** Lado que recibe + `plant_reception_schedules.manage` (FR-002). */
  canManage: boolean
  /** Fecha y hora deseadas por el Generador (`estimated_arrival_at`). */
  desiredArrivalAt: string | null
  /** Recarga el detalle tras un cambio o un 409. */
  onChanged: () => void
  /** Spec 012: UR agrupada de un recorrido (varios Generadores, sin uno en la cita). */
  isRouteRequest?: boolean
}

/**
 * Cita de recepción en el detalle de la solicitud (spec 010, T029, FR-012 y
 * FR-013). Reemplaza el panel bilateral de la spec 009.
 *
 * - **Lado que recibe**: crea y edita la cita con inicio y fin; notifica,
 *   quita o cancela y notifica (decisión 13); ve el historial de envíos. Es la
 *   vía para las solicitudes de recolección, que no están en el panel del
 *   calendario (decisión 5).
 * - **Lado que pide**: solo lectura de la cita Programada, con el aviso de que
 *   los desacuerdos se tratan con la planta (decisión 2). Nunca ve un Borrador
 *   (FR-003; el backend ya lo oculta).
 */
export function ReceptionSchedulePanel({
  unloadRequestId,
  unloadRequestStatusCode,
  schedule,
  isReceivingSide,
  canManage,
  desiredArrivalAt,
  onChanged,
  isRouteRequest = false,
}: ReceptionSchedulePanelProps) {
  const [isEditing, setIsEditing] = useState(false)
  const [startLocal, setStartLocal] = useState('')
  const [endLocal, setEndLocal] = useState('')
  const [formError, setFormError] = useState<string | null>(null)
  const [isSaving, setIsSaving] = useState(false)
  const [notice, setNotice] = useState<string | null>(null)
  const [lastNotification, setLastNotification] = useState<ReceptionScheduleNotification | null>(null)

  // Bug en navegador (2026-11-07): tras notificar o editar, el siguiente
  // cambio usaba el `updated_at` de la prop, que aún no se había recargado, y
  // el backend respondía 409. La cita de la última respuesta manda hasta que
  // el detalle recargado traiga una versión nueva de la prop.
  const [freshSchedule, setFreshSchedule] = useState<AdminReceptionSchedule | null>(null)
  // Cita ya quitada o cancelada: deja de mostrarse sin esperar la recarga.
  const [removedScheduleId, setRemovedScheduleId] = useState<number | null>(null)
  useEffect(() => {
    setFreshSchedule(null)
    setRemovedScheduleId(null)
  }, [schedule?.id, schedule?.updated_at])
  const currentSchedule =
    schedule && schedule.id === removedScheduleId
      ? null
      : freshSchedule && freshSchedule.id === schedule?.id
        ? freshSchedule
        : schedule
  const visibleSchedule =
    currentSchedule && (isReceivingSide || currentSchedule.status !== 'DRAFT') ? currentSchedule : null

  if (unloadRequestStatusCode !== 'APPROVED') {
    return (
      <PanelCard>
        <p className="text-sm text-muted-foreground">La cita de recepción se programa cuando la solicitud esté Aprobada.</p>
      </PanelCard>
    )
  }

  function openForm() {
    const slot = initialSlot(visibleSchedule, desiredArrivalAt)
    setStartLocal(slot.start)
    setEndLocal(slot.end)
    setFormError(null)
    setNotice(null)
    setIsEditing(true)
  }

  async function handleSave(event: React.FormEvent) {
    event.preventDefault()
    setFormError(null)
    const slot = parseSlot(startLocal, endLocal)
    if (typeof slot === 'string') {
      setFormError(slot)
      return
    }
    setIsSaving(true)
    try {
      const payload = toSlotPayload(slot.start, slot.end)
      if (visibleSchedule) {
        // Concurrencia optimista (/code-review): la versión que se está viendo.
        const { plant_reception_schedule: updated } = await updateReceptionSchedule(visibleSchedule.id, {
          ...payload,
          expected_updated_at: visibleSchedule.updated_at,
        })
        setFreshSchedule(updated)
      } else {
        await createReceptionSchedule(unloadRequestId, payload)
      }
      setIsEditing(false)
      onChanged()
    } catch (error) {
      const outcome = outcomeFromError(error, CONFLICT_NOTICE)
      if (!outcome.ok) setFormError(outcome.message)
      if (!outcome.ok && outcome.conflict) onChanged()
    } finally {
      setIsSaving(false)
    }
  }

  async function handleNotify(): Promise<ActionOutcome> {
    if (!visibleSchedule) return { ok: false, message: 'No hay una cita que notificar.' }
    try {
      const { plant_reception_schedule: updated, notification } = await notifyReceptionSchedule(visibleSchedule.id, {
        expectedUpdatedAt: visibleSchedule.updated_at,
      })
      setFreshSchedule(updated)
      setLastNotification(notification)
      return { ok: true, message: 'Se notificó el agendamiento por correo.' }
    } catch (error) {
      return outcomeFromError(error, CONFLICT_NOTICE)
    }
  }

  async function handleRemove(): Promise<ActionOutcome> {
    if (!visibleSchedule) return { ok: false, message: 'No hay una cita que quitar.' }
    try {
      const response = await removeReceptionSchedule(visibleSchedule.id, {
        expectedUpdatedAt: visibleSchedule.updated_at,
      })
      setLastNotification(null)
      setRemovedScheduleId(visibleSchedule.id)
      setNotice(response ? 'Se canceló la cita y se notificó por correo.' : 'Se quitó la cita.')
      return { ok: true }
    } catch (error) {
      return outcomeFromError(error, CONFLICT_NOTICE)
    }
  }

  const form = (
    <form onSubmit={handleSave} className="flex flex-col gap-3 rounded-md border p-3" noValidate>
      {/* El día de la cita es el día local de inicio (FR-019). */}
      <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
        <div className="flex flex-col gap-1.5">
          <Label htmlFor="receptionScheduleStart" required>
            Inicio
          </Label>
          <Input
            id="receptionScheduleStart"
            type="datetime-local"
            step={900}
            aria-required="true"
            value={startLocal}
            onChange={(event) => setStartLocal(event.target.value)}
          />
        </div>
        <div className="flex flex-col gap-1.5">
          <Label htmlFor="receptionScheduleEnd" required>
            Fin estimado
          </Label>
          <Input
            id="receptionScheduleEnd"
            type="datetime-local"
            step={900}
            aria-required="true"
            value={endLocal}
            onChange={(event) => setEndLocal(event.target.value)}
          />
        </div>
      </div>
      <p className="text-xs text-muted-foreground">De 15 minutos a 24 horas, en saltos de 15 minutos.</p>
      {formError && (
        <p className="text-sm text-destructive" role="alert">
          {formError}
        </p>
      )}
      <div className="flex justify-end gap-2">
        <Button type="button" variant="outline" disabled={isSaving} onClick={() => setIsEditing(false)}>
          Cancelar
        </Button>
        <Button type="submit" disabled={isSaving}>
          {visibleSchedule ? 'Guardar horario' : 'Guardar en Borrador'}
        </Button>
      </div>
    </form>
  )

  // Acceso al calendario (pedido del usuario, 2026-11-07): botón junto a las
  // acciones de la cita para quien la gestiona; para la planta sin permiso de
  // gestionar se queda en el encabezado de la tarjeta.
  const calendarButton = (size: 'sm' | 'default') => (
    <Link href="/admin/unload-requests/agenda" className={buttonVariants({ variant: 'outline', size })}>
      <CalendarDaysIcon />
      Abrir en el calendario
    </Link>
  )
  const calendarLink = isReceivingSide && !canManage ? calendarButton('sm') : null

  if (!visibleSchedule) {
    return (
      <PanelCard action={calendarLink}>
        {notice && (
          <p className="text-sm text-primary" role="status">
            {notice}
          </p>
        )}
        {isReceivingSide ? (
          <p className="text-sm text-muted-foreground">Esta solicitud todavía no tiene cita de recepción.</p>
        ) : (
          <p className="text-sm text-muted-foreground">La planta receptora todavía no ha notificado la cita de recepción.</p>
        )}
        {canManage && (isEditing ? form : (
          <div className="flex flex-wrap gap-2">
            <Button size="sm" onClick={openForm}>
              Programar cita
            </Button>
            {calendarButton('sm')}
          </div>
        ))}
      </PanelCard>
    )
  }

  return (
    <PanelCard action={calendarLink}>
      <ReceptionScheduleSummary
        schedule={visibleSchedule}
        isReceivingSide={isReceivingSide}
        lastNotification={lastNotification}
        isRouteRequest={isRouteRequest}
      />
      {canManage && isEditing && form}
      {canManage && !isEditing && (
        <ReceptionScheduleActions
          schedule={visibleSchedule}
          onNotify={handleNotify}
          onRemove={handleRemove}
          onResolved={() => onChanged()}
          extraActions={
            <>
              <Button variant="outline" onClick={openForm}>
                Editar horario
              </Button>
              {calendarButton('default')}
            </>
          }
        />
      )}
    </PanelCard>
  )
}

function PanelCard({ children, action }: { children: React.ReactNode; action?: React.ReactNode }) {
  return (
    <Card data-testid="reception-schedule-panel">
      <CardHeader className="flex flex-row items-center justify-between">
        <CardTitle className="text-base">Cita de Recepción en Planta</CardTitle>
        {action}
      </CardHeader>
      <CardContent className="flex flex-col gap-4">{children}</CardContent>
    </Card>
  )
}
