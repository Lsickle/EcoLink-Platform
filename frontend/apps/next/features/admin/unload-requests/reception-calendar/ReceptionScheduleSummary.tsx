'use client'

import { useEffect, useState } from 'react'
import { Badge } from '@/components/ui/badge'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import {
  fetchReceptionScheduleNotifications,
  type AdminReceptionSchedule,
  type ReceptionScheduleNotification,
  type ReceptionScheduleRecipientSource,
  type ReceptionScheduleRecipientStatus,
} from 'app/features/admin/api'
import { ROUTE_GENERATORS_LABEL } from '../unloadRequestOrigin'

const DAY_FORMATTER = new Intl.DateTimeFormat('es-CO', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' })
const TIME_FORMATTER = new Intl.DateTimeFormat('es-CO', { hour: '2-digit', minute: '2-digit' })
const DATE_TIME_FORMATTER = new Intl.DateTimeFormat('es-CO', {
  day: '2-digit',
  month: 'short',
  year: 'numeric',
  hour: '2-digit',
  minute: '2-digit',
})

function parse(value: string | null | undefined): Date | null {
  if (!value) return null
  const date = new Date(value)
  return Number.isNaN(date.getTime()) ? null : date
}

// Hora y día LOCALES del navegador (FR-019). Si la franja cruza la
// medianoche, el día que se muestra es el de inicio.
export function formatReceptionSlot(startValue: string, endValue: string): string {
  const start = parse(startValue)
  const end = parse(endValue)
  if (!start || !end) return '—'
  return `${DAY_FORMATTER.format(start)}, ${TIME_FORMATTER.format(start)} – ${TIME_FORMATTER.format(end)}`
}

export function formatReceptionDateTime(value: string | null | undefined): string | null {
  const date = parse(value)
  return date ? DATE_TIME_FORMATTER.format(date) : null
}

const SOURCE_LABELS: Record<ReceptionScheduleRecipientSource, string> = {
  CREATOR: 'Creador de la solicitud',
  LOGISTICS: 'Logística',
  ADMIN: 'Administrador',
  DRIVER: 'Conductor',
  INTERMEDIARY: 'Subgestor',
}

const RECIPIENT_STATUS_LABELS: Record<ReceptionScheduleRecipientStatus, string> = {
  QUEUED: 'En cola',
  SENT: 'Enviado',
  FAILED: 'Falló',
}

const KIND_LABELS: Record<ReceptionScheduleNotification['kind'], string> = {
  SCHEDULED: 'Agendamiento',
  CHANGED: 'Cambio de horario',
  CANCELLED: 'Cancelación',
  MIGRATED: 'Migrada desde el flujo anterior',
}

/** Decisión 17: entrada migrada desde el flujo bilateral (sin destinatarios ni autor). */
export function isMigratedNotification(notification: ReceptionScheduleNotification): boolean {
  return notification.is_migrated === true || notification.kind === 'MIGRATED'
}

// Decisión 2: el Generador no responde en la plataforma.
export const DISAGREEMENT_NOTICE =
  'Esta cita la programa la planta receptora. Si no está de acuerdo, comuníquese directamente con la planta receptora.'

export interface ReceptionScheduleSummaryProps {
  schedule: AdminReceptionSchedule
  /** Lado que recibe o personal de EcoLink: ve el historial de envíos. El lado que pide ve el aviso de desacuerdo. */
  isReceivingSide: boolean
  /** Último envío conocido en esta sesión. Si no hay, el lado que recibe lo pide al historial. */
  lastNotification: ReceptionScheduleNotification | null
  /** `false` mientras el contenedor no está visible (p. ej. un diálogo cerrado): no se pide el historial. */
  active?: boolean
  /**
   * Spec 012: UR agrupada de un recorrido. El presentador no envía un solo
   * Generador (`generator_organization` NULL); se explica en vez de "—".
   */
  isRouteRequest?: boolean
}

/**
 * Datos de una cita de recepción (spec 010): estado, marca "Cambios sin
 * notificar", horario y fecha deseada en hora local, última notificación y,
 * para el lado que recibe, los destinatarios del último envío con su
 * resultado. Lo comparten el diálogo del calendario y el panel del detalle.
 */
export function ReceptionScheduleSummary({
  schedule,
  isReceivingSide,
  lastNotification,
  active = true,
  isRouteRequest,
}: ReceptionScheduleSummaryProps) {
  const [history, setHistory] = useState<ReceptionScheduleNotification | null>(null)
  const [historyError, setHistoryError] = useState<string | null>(null)

  // El historial es solo de la receptora y el personal de EcoLink (contrato).
  useEffect(() => {
    setHistory(null)
    setHistoryError(null)
    if (!active || !isReceivingSide || lastNotification) return
    let cancelled = false
    fetchReceptionScheduleNotifications(schedule.id)
      .then((result) => {
        if (!cancelled) setHistory(result.notifications[0] ?? null)
      })
      .catch((caught) => {
        if (!cancelled) setHistoryError(caught instanceof Error ? caught.message : 'Error inesperado.')
      })
    return () => {
      cancelled = true
    }
  }, [active, schedule.id, isReceivingSide, lastNotification])

  const latest = lastNotification ?? history
  const lastNotified = formatReceptionDateTime(schedule.last_notified_at)
  const desiredArrival = formatReceptionDateTime(schedule.unload_request?.estimated_arrival_at)
  const fromRoute = isRouteRequest ?? schedule.unload_request?.transport_route_id != null
  const generatorName =
    schedule.unload_request?.generator_organization?.legal_name ?? (fromRoute ? ROUTE_GENERATORS_LABEL : '—')

  return (
    <div className="flex flex-col gap-3">
      <dl className="grid grid-cols-[auto_1fr] gap-x-4 gap-y-2 text-sm">
        <dt className="text-muted-foreground">Generador</dt>
        <dd>{generatorName}</dd>

        <dt className="text-muted-foreground">Estado</dt>
        <dd className="flex flex-wrap gap-1.5">
          <Badge variant={schedule.status === 'DRAFT' ? 'outline' : 'default'}>
            {schedule.status === 'DRAFT' ? 'Borrador' : schedule.status === 'CANCELLED' ? 'Cancelada' : 'Programada'}
          </Badge>
          {isReceivingSide && schedule.has_unnotified_changes && <Badge variant="destructive">Cambios sin notificar</Badge>}
        </dd>

        <dt className="text-muted-foreground">Horario</dt>
        <dd data-testid="reception-slot" className="first-letter:uppercase">
          {formatReceptionSlot(schedule.scheduled_start_at, schedule.scheduled_end_at)}
        </dd>

        <dt className="text-muted-foreground">Llegada deseada</dt>
        <dd data-testid="reception-desired-arrival">{desiredArrival ?? 'Sin fecha deseada'}</dd>

        <dt className="text-muted-foreground">Última notificación</dt>
        <dd data-testid="reception-last-notified">{lastNotified ?? 'Sin notificar'}</dd>
      </dl>

      {!isReceivingSide && (
        <p className="rounded-md border bg-muted/40 p-3 text-sm text-muted-foreground">{DISAGREEMENT_NOTICE}</p>
      )}

      {isReceivingSide && latest && isMigratedNotification(latest) && (
        <p className="text-sm font-medium">
          Migrada desde el flujo anterior (confirmada el {formatReceptionDateTime(latest.notified_at) ?? '—'})
        </p>
      )}
      {isReceivingSide && latest && !isMigratedNotification(latest) && (
        <div className="flex flex-col gap-2">
          <p className="text-sm font-medium">
            Último envío: {KIND_LABELS[latest.kind]} · {formatReceptionDateTime(latest.notified_at) ?? '—'}
          </p>
          {latest.recipients.length === 0 ? (
            <p className="text-sm text-muted-foreground">Sin destinatarios registrados.</p>
          ) : (
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead>Correo</TableHead>
                  <TableHead>Destinatario</TableHead>
                  <TableHead>Resultado</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                {/* El correo llega enmascarado (inicial + dominio) y el destinatario no
                    trae id: dos Generadores pueden coincidir en fuente y correo, así que
                    la clave lleva el índice (la lista no se reordena). */}
                {latest.recipients.map((recipient, index) => (
                  <TableRow key={`${index}-${recipient.source}-${recipient.email}`}>
                    <TableCell>{recipient.email}</TableCell>
                    <TableCell>{SOURCE_LABELS[recipient.source] ?? recipient.source}</TableCell>
                    <TableCell className={recipient.status === 'FAILED' ? 'text-destructive' : undefined}>
                      {RECIPIENT_STATUS_LABELS[recipient.status] ?? recipient.status}
                      {recipient.status === 'FAILED' && recipient.error ? ` (${recipient.error})` : ''}
                    </TableCell>
                  </TableRow>
                ))}
              </TableBody>
            </Table>
          )}
        </div>
      )}
      {isReceivingSide && historyError && (
        <p className="text-sm text-muted-foreground">No se pudo cargar el historial de envíos: {historyError}</p>
      )}
    </div>
  )
}
