'use client'

import { useEffect, useState } from 'react'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Label } from '@/components/ui/label'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import {
  collectionRouteView,
  ApiValidationError,
  ConflictError,
  fetchCollectionRoutes,
  rejectionOf,
  transferCollectionRouteStops,
  type CollectionRouteDetail,
  type CollectionRouteListRow,
  type CollectionRoutePickupStop,
  type CollectionRouteStop,
  type TransferCollectionRouteStopsResult,
} from 'app/features/admin/api'
import { formatDate } from 'app/features/admin/formatDate'
import { SENSITIVE_DATA_NOTICE } from './ReassignResourcesDialog'
import { REASON_MAX, REASON_MIN, TEXTAREA_CLASS } from './StopExecutionDialog'
import { formatDateTime, formatWindow, routeStatusLabel } from './collectionRouteFormat'

export type TransferRoute = Pick<CollectionRouteDetail, 'id' | 'version' | 'route_code' | 'stops'>

type OwnRow = Extract<CollectionRouteListRow, { version: number }>

/** Contracts "transfer-stops": destinos en Borrador, Confirmado o En ruta. */
export const TARGET_STATUSES = ['BOR', 'CONF', 'EJEC'] as const

/**
 * FR-003 (guía de interfaz; el servidor revalida con `STOP_NOT_TRANSFERABLE`).
 * Spec 016 (contracts/api.md, "Cambios en respuestas existentes"): cada parada
 * del detalle trae `transferable`, con la misma regla del servicio
 * (`CollectionRouteStopTransfer::eligibleStopIds()`, incluidos `executed_by`,
 * manifiestos anulados y recepciones). Cuando viene, manda. Solo los
 * descargues quedan fuera siempre (el tipo exige recolecciones).
 */
export function transferableStops(stops: CollectionRouteStop[]): CollectionRoutePickupStop[] {
  return stops.filter(
    (stop): stop is CollectionRoutePickupStop =>
      stop.stop_type === 'PICKUP' && (typeof stop.transferable === 'boolean' ? stop.transferable : legacyTransferable(stop))
  )
}

/**
 * Respaldo para respuestas sin `transferable` (anteriores a la 016): recolección
 * pendiente, sin ninguna marca de llegada o salida (ni vigente ni anulada), sin
 * `executed_at`, sin resultado ni manifiesto. `executed_by` no viaja en el
 * detalle y el manifiesto anulado tampoco: esos casos solo los cubre el 422.
 */
function legacyTransferable(stop: CollectionRoutePickupStop): boolean {
  return (
    stop.execution_status === 'PENDING' &&
    stop.not_collected_reason === null &&
    !stop.manifest_load &&
    !stop.executed_at &&
    !stop.checkpoints?.arrival &&
    !stop.checkpoints?.departure &&
    !stop.checkpoints?.voided?.length
  )
}

function stopLabel(stop: CollectionRouteStop, position: number): string {
  if (stop.stop_type !== 'PICKUP') return `Parada ${position} · Descargue`
  return [`Parada ${position}`, stop.service_request?.request_code, stop.generator?.legal_name].filter(Boolean).join(' · ')
}

function targetLabel(row: OwnRow): string {
  return [row.route_code, row.route_date ? formatDate(row.route_date) : null, row.vehicle?.plate_number ?? 'Sin vehículo', routeStatusLabel(row.status)]
    .filter(Boolean)
    .join(' · ')
}

export interface TransferStopsDialogProps {
  route: TransferRoute
  /** Solo para el personal de EcoLink: la organización del recorrido. */
  organizationId?: number
  onClose: () => void
  /** `stopIds`: las paradas traspasadas, en el orden del origen. */
  onDone: (result: TransferCollectionRouteStopsResult, stopIds: number[]) => void
  /** 409 (cualquiera de las dos versiones): el padre muestra el aviso de recarga. */
  onConflict?: () => void
}

/**
 * Spec 016 (T023, US2, FR-003 a FR-005, FR-012b; aclaraciones 6, 11 a 16;
 * contracts "POST /collection-routes/{route}/transfer-stops"): pasa una o
 * varias recolecciones pendientes a otro recorrido de la organización en
 * Borrador, Confirmado o En ruta, con motivo obligatorio. Los 422 con
 * `stop_ids` señalan qué paradas lo impiden.
 */
export function TransferStopsDialog({ route, organizationId, onClose, onDone, onConflict }: TransferStopsDialogProps) {
  const eligible = transferableStops(route.stops)
  const positionOf = (id: number) => route.stops.findIndex((stop) => stop.id === id) + 1

  const [selected, setSelected] = useState<Set<number>>(new Set())
  const [targets, setTargets] = useState<OwnRow[] | null>(null)
  const [targetsError, setTargetsError] = useState<string | null>(null)
  const [targetId, setTargetId] = useState<string | null>(null)
  const [reason, setReason] = useState('')
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({})
  const [error, setError] = useState<{ message: string; stopIds: number[] } | null>(null)
  const [isSaving, setIsSaving] = useState(false)

  useEffect(() => {
    let cancelled = false
    // Un listado por estado (el filtro `status` acepta uno solo), 50 por estado.
    Promise.all(TARGET_STATUSES.map((status) => fetchCollectionRoutes({ status, perPage: 50, ...(organizationId === undefined ? {} : { organizationId }) })))
      .then((pages) => {
        if (cancelled) return
        const rows = pages
          .flatMap((page) => page.data)
          // Spec 016 (contracts/api.md): solo los propios (`view: "full"`) son destino.
          .filter((row): row is OwnRow => collectionRouteView(row) === 'full' && 'version' in row && row.id !== route.id)
        setTargets(rows)
      })
      .catch((caught) => {
        if (!cancelled) setTargetsError(`No se pudieron cargar los recorridos destino.${caught instanceof Error && caught.message ? ` ${caught.message}` : ''}`)
      })
    return () => {
      cancelled = true
    }
  }, [organizationId, route.id])

  const targetItems = (targets ?? []).map((row) => ({ value: String(row.id), label: targetLabel(row) }))
  const target = targets?.find((row) => String(row.id) === targetId) ?? null

  function toggle(id: number, checked: boolean) {
    setSelected((current) => {
      const next = new Set(current)
      if (checked) next.add(id)
      else next.delete(id)
      return next
    })
  }

  async function handleSubmit(event: React.FormEvent) {
    event.preventDefault()
    setError(null)
    const errors: Record<string, string> = {}
    if (selected.size === 0) errors.stop_ids = 'Elija al menos una recolección.'
    if (!target) errors.target_route_id = 'Elija el recorrido destino.'
    const trimmed = reason.trim()
    if (trimmed.length < REASON_MIN) errors.reason = 'Indique el motivo (mínimo 3 caracteres).'
    setFieldErrors(errors)
    if (Object.keys(errors).length > 0 || !target) return

    setIsSaving(true)
    try {
      const stopIds = eligible.map((stop) => stop.id).filter((id) => selected.has(id))
      const result = await transferCollectionRouteStops(route.id, {
        expectedVersion: route.version,
        targetRouteId: target.id,
        targetExpectedVersion: target.version,
        stopIds,
        reason: trimmed,
      })
      onDone(result, stopIds)
    } catch (caught) {
      if (caught instanceof ConflictError) {
        onConflict?.()
        return
      }
      const rejected = rejectionOf(caught)
      if (rejected) {
        setError({ message: rejected.message, stopIds: Array.isArray(rejected.stop_ids) ? rejected.stop_ids : [] })
        return
      }
      if (caught instanceof ApiValidationError) {
        // `stop_ids` sin `code` (servicio exclusivo, FR-031 de la 012) y demás validaciones.
        const messages = Object.values(caught.errors).flat()
        setError({ message: messages.join(' ') || caught.message, stopIds: [] })
        return
      }
      setError({ message: caught instanceof Error ? caught.message : 'Error inesperado.', stopIds: [] })
    } finally {
      setIsSaving(false)
    }
  }

  const affected = new Set(error?.stopIds ?? [])

  return (
    <Dialog open onOpenChange={(open) => !open && onClose()}>
      <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-xl">
        <DialogHeader>
          <DialogTitle>Traspasar recolecciones</DialogTitle>
          <DialogDescription>
            {`Pase recolecciones pendientes de ${route.route_code} a otro recorrido de su organización (Borrador, Confirmado o En ruta). Entran después de la última recolección del destino, con su descargue reasignado, y la programación toma el estado del destino.`}
          </DialogDescription>
        </DialogHeader>
        <form onSubmit={handleSubmit} noValidate className="flex flex-col gap-3">
          <fieldset className="flex flex-col gap-1.5">
            <legend className="mb-1.5">
              <Label required>
                Recolecciones a traspasar
              </Label>
            </legend>
            {eligible.length === 0 ? (
              <p className="text-sm text-muted-foreground">
                No hay recolecciones pendientes para traspasar: las que tienen llegada, resultado o manifiesto ya se están ejecutando.
              </p>
            ) : (
              <ul className="flex flex-col gap-1.5">
                {eligible.map((stop) => {
                  const label = stopLabel(stop, positionOf(stop.id))
                  const isAffected = affected.has(stop.id)
                  return (
                    <li
                      key={stop.id}
                      className={`flex items-start gap-2 rounded-md border p-2 text-sm ${isAffected ? 'border-destructive bg-destructive/5' : 'border-border'}`}
                    >
                      <Checkbox
                        aria-label={label}
                        aria-invalid={isAffected || undefined}
                        checked={selected.has(stop.id)}
                        disabled={isSaving}
                        onCheckedChange={(checked) => toggle(stop.id, checked === true)}
                      />
                      <div className="flex min-w-0 flex-col">
                        <span>{label}</span>
                        <span className="text-xs text-muted-foreground">
                          {stop.branch?.name ?? '—'}
                          {stop.pickup_window_start
                            ? ` · Franja propia ${formatDateTime(stop.pickup_window_start)} (${formatWindow(stop.pickup_window_start, stop.pickup_window_end)}): solo a un recorrido del mismo día`
                            : ''}
                        </span>
                      </div>
                    </li>
                  )
                })}
              </ul>
            )}
            {fieldErrors.stop_ids && (
              <p className="text-xs text-destructive" role="alert">
                {fieldErrors.stop_ids}
              </p>
            )}
          </fieldset>

          <div className="flex flex-col gap-1.5">
            <Label required>Recorrido destino</Label>
            <Select items={targetItems} value={targetId} disabled={isSaving || targets === null} onValueChange={(value) => setTargetId((value as string) ?? null)}>
              <SelectTrigger aria-label="Recorrido destino" aria-required="true" aria-invalid={Boolean(fieldErrors.target_route_id)} className="w-full">
                <SelectValue
                  placeholder={targets === null ? (targetsError ? 'No disponible' : 'Cargando…') : targetItems.length === 0 ? 'No hay recorridos disponibles' : 'Elija un recorrido'}
                />
              </SelectTrigger>
              <SelectContent>
                {targetItems.map((item) => (
                  <SelectItem key={item.value} value={item.value}>
                    {item.label}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
            {targetsError && (
              <p className="text-xs text-destructive" role="alert">
                {targetsError}
              </p>
            )}
            {fieldErrors.target_route_id && (
              <p className="text-xs text-destructive" role="alert">
                {fieldErrors.target_route_id}
              </p>
            )}
          </div>

          <div className="flex flex-col gap-1.5">
            <Label htmlFor="transferReason" required>
              Motivo
            </Label>
            <textarea
              id="transferReason"
              aria-required="true"
              aria-describedby="transferReasonHint"
              aria-invalid={Boolean(fieldErrors.reason)}
              maxLength={REASON_MAX}
              className={TEXTAREA_CLASS}
              value={reason}
              onChange={(event) => setReason(event.target.value)}
            />
            <p id="transferReasonHint" className="text-xs text-muted-foreground">
              {SENSITIVE_DATA_NOTICE}
            </p>
            {fieldErrors.reason && (
              <p className="text-xs text-destructive" role="alert">
                {fieldErrors.reason}
              </p>
            )}
          </div>

          {error && (
            <div role="alert" aria-label="Error del traspaso" className="flex flex-col gap-1 rounded-lg border border-destructive bg-destructive/5 p-3 text-sm">
              <span>{error.message}</span>
              {error.stopIds.length > 0 && (
                <ul className="ml-4 list-disc">
                  {error.stopIds.map((id) => {
                    const stop = route.stops.find((candidate) => candidate.id === id)
                    return <li key={id}>{stop ? stopLabel(stop, positionOf(id)) : `Parada #${id}`}</li>
                  })}
                </ul>
              )}
            </div>
          )}

          <DialogFooter>
            <Button type="button" variant="outline" onClick={onClose} disabled={isSaving}>
              Volver
            </Button>
            <Button type="submit" disabled={isSaving || eligible.length === 0}>
              {isSaving ? 'Traspasando…' : 'Traspasar'}
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  )
}
