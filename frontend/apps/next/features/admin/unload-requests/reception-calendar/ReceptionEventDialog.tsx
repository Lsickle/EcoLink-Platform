'use client'

import type { RefObject } from 'react'
import Link from 'next/link'
import { buttonVariants } from '@/components/ui/button'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog'
import type { AdminReceptionSchedule, ReceptionScheduleNotification } from 'app/features/admin/api'
import { ReceptionScheduleActions } from './ReceptionScheduleActions'
import { ReceptionScheduleSummary } from './ReceptionScheduleSummary'
import type { ActionOutcome } from './useReceptionCalendarState'

export interface ReceptionEventDialogProps {
  open: boolean
  onOpenChange: (open: boolean) => void
  schedule: AdminReceptionSchedule | null
  /** Permiso `.manage` + lado que recibe o personal de EcoLink (FR-002). */
  canManage: boolean
  /** Último envío conocido en esta sesión (respuesta de notificar). Si no hay, la planta lo pide al historial. */
  lastNotification: ReceptionScheduleNotification | null
  onNotify: () => Promise<ActionOutcome>
  onRemove: () => Promise<ActionOutcome>
  /** Ancla del portal, para heredar los tokens de color del workspace. */
  portalContainer?: RefObject<HTMLElement | null>
}

/**
 * Diálogo de un evento del Calendario de Recepciones (spec 010, T026, FR-011).
 * Compone `ReceptionScheduleSummary` (datos, último envío) y, para la planta,
 * `ReceptionScheduleActions`. Se cierra al quitar la cita y ante un 409, porque
 * el calendario se recarga (FR-020). El lado que pide la ve en solo lectura.
 */
export function ReceptionEventDialog({
  open,
  onOpenChange,
  schedule,
  canManage,
  lastNotification,
  onNotify,
  onRemove,
  portalContainer,
}: ReceptionEventDialogProps) {
  if (!schedule) return null

  return (
    <Dialog open={open} onOpenChange={(next) => onOpenChange(next)}>
      <DialogContent className="sm:max-w-lg" container={portalContainer}>
        <DialogHeader>
          <DialogTitle>{schedule.unload_request?.request_number ?? `Solicitud #${schedule.unload_request_id}`}</DialogTitle>
          <DialogDescription>Cita de recepción en planta</DialogDescription>
        </DialogHeader>

        <ReceptionScheduleSummary
          schedule={schedule}
          isReceivingSide={canManage}
          lastNotification={lastNotification}
          active={open}
        />

        {canManage && (
          <ReceptionScheduleActions
            schedule={schedule}
            onNotify={onNotify}
            onRemove={onRemove}
            onResolved={(result) => {
              if (result !== 'notified') onOpenChange(false)
            }}
          />
        )}

        <DialogFooter>
          <Link href={`/admin/unload-requests/${schedule.unload_request_id}`} className={buttonVariants({ variant: 'link' })}>
            Ver solicitud
          </Link>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}
