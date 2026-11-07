'use client'

import { useEffect, useState, type ReactNode } from 'react'
import { Button } from '@/components/ui/button'
import type { AdminReceptionSchedule } from 'app/features/admin/api'
import type { ActionOutcome } from './useReceptionCalendarState'

export type ReceptionActionResult = 'notified' | 'removed' | 'conflict'

export interface ReceptionScheduleActionsProps {
  schedule: Pick<AdminReceptionSchedule, 'id' | 'status'>
  onNotify: () => Promise<ActionOutcome>
  onRemove: () => Promise<ActionOutcome>
  /** Se llama tras quitar, notificar o un 409 (FR-020): el contenedor cierra o recarga. */
  onResolved?: (result: ReceptionActionResult) => void
  /** Botones extra antes de "Quitar" (p. ej. "Editar horario" en el detalle). */
  extraActions?: ReactNode
  disabled?: boolean
}

/**
 * Acciones de la planta sobre una cita (spec 010): "Notificar agendamiento"
 * (FR-014), "Quitar" un Borrador y "Cancelar y notificar" una Programada, con
 * confirmación (decisión 13, FR-018). Un 422 (p. ej. sin destinatarios,
 * FR-016) se muestra aquí; un 409 se delega a `onResolved('conflict')`.
 * Lo comparten el diálogo del calendario y el panel del detalle.
 */
export function ReceptionScheduleActions({
  schedule,
  onNotify,
  onRemove,
  onResolved,
  extraActions,
  disabled = false,
}: ReceptionScheduleActionsProps) {
  const [isBusy, setIsBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [success, setSuccess] = useState<string | null>(null)
  const [confirmingCancel, setConfirmingCancel] = useState(false)

  useEffect(() => {
    setError(null)
    setSuccess(null)
    setConfirmingCancel(false)
  }, [schedule.id])

  async function run(action: () => Promise<ActionOutcome>, onSuccess: ReceptionActionResult) {
    setIsBusy(true)
    setError(null)
    setSuccess(null)
    const outcome = await action()
    setIsBusy(false)
    setConfirmingCancel(false)
    if (outcome.ok) {
      setSuccess(outcome.message ?? null)
      onResolved?.(onSuccess)
      return
    }
    if (outcome.conflict) {
      setError(outcome.message)
      onResolved?.('conflict')
      return
    }
    setError(outcome.message)
  }

  const isBlocked = disabled || isBusy

  return (
    <div className="flex flex-col gap-3">
      {confirmingCancel && (
        <div className="rounded-md border border-destructive/40 bg-destructive/5 p-3 text-sm">
          La cita se cancelará y se enviará un correo de cancelación a los destinatarios. La solicitud volverá a quedar
          pendiente de programar.
        </div>
      )}
      {error && (
        <p className="text-sm text-destructive" role="alert">
          {error}
        </p>
      )}
      {success && (
        <p className="text-sm text-primary" role="status">
          {success}
        </p>
      )}
      <div className="flex flex-wrap justify-end gap-2">
        {confirmingCancel ? (
          <>
            <Button variant="outline" disabled={isBlocked} onClick={() => setConfirmingCancel(false)}>
              Volver
            </Button>
            <Button variant="destructive" disabled={isBlocked} onClick={() => run(onRemove, 'removed')}>
              Sí, cancelar y notificar
            </Button>
          </>
        ) : (
          <>
            {extraActions}
            {schedule.status === 'SCHEDULED' ? (
              <Button variant="outline" disabled={isBlocked} onClick={() => setConfirmingCancel(true)}>
                Cancelar y notificar
              </Button>
            ) : (
              <Button variant="outline" disabled={isBlocked} onClick={() => run(onRemove, 'removed')}>
                Quitar
              </Button>
            )}
            <Button disabled={isBlocked} onClick={() => run(onNotify, 'notified')}>
              Notificar agendamiento
            </Button>
          </>
        )}
      </div>
    </div>
  )
}
