'use client'

import { useEffect, useState } from 'react'
import {
  DndContext,
  KeyboardSensor,
  PointerSensor,
  closestCenter,
  useSensor,
  useSensors,
  type Announcements,
  type DragEndEvent,
  type ScreenReaderInstructions,
  type UniqueIdentifier,
} from '@dnd-kit/core'
import { SortableContext, sortableKeyboardCoordinates, useSortable, verticalListSortingStrategy } from '@dnd-kit/sortable'
import { CSS } from '@dnd-kit/utilities'
import { ArrowDownIcon, ArrowUpIcon, GripVerticalIcon, Trash2Icon } from 'lucide-react'
import Link from 'next/link'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { cn } from '@/lib/utils'
import { LoadBar } from './LoadBar'
import { executionStatusLabel, formatKm, formatQuantity } from './collectionRouteFormat'
import type { Capacity, EditorPickupStop, EditorStop, EditorUnloadStop, StopLoad } from './useCollectionRouteEditor'

// D7 / research R10: los textos de @dnd-kit vienen en inglés; se traducen.
export const SCREEN_READER_INSTRUCTIONS: ScreenReaderInstructions = {
  draggable:
    'Para tomar una parada, presione espacio o Enter. Mientras la arrastra, use las flechas arriba y abajo para moverla. ' +
    'Presione espacio o Enter otra vez para soltarla en la nueva posición, o Escape para cancelar.',
}

export function buildAnnouncements(describe: (id: UniqueIdentifier) => { label: string; position: number; total: number }): Announcements {
  return {
    onDragStart({ active }) {
      const { label, position, total } = describe(active.id)
      return `Se tomó la parada ${label}, en la posición ${position} de ${total}.`
    },
    onDragOver({ active, over }) {
      const { label, total } = describe(active.id)
      if (!over) return `La parada ${label} ya no está sobre una posición válida.`
      // Al tomarla, @dnd-kit dispara onDragOver sobre la misma parada: sin
      // esto, "Se tomó…" se pisa enseguida con "se movió a la posición N".
      if (over.id === active.id) return undefined
      const target = describe(over.id).position
      if (target === describe(active.id).position) return undefined
      return `La parada ${label} se movió a la posición ${target} de ${total}.`
    },
    onDragEnd({ active, over }) {
      const { label, total } = describe(active.id)
      if (!over) return `Se soltó la parada ${label} sin cambiar su posición.`
      return `Se soltó la parada ${label} en la posición ${describe(over.id).position} de ${total}.`
    },
    onDragCancel({ active }) {
      const { label, position, total } = describe(active.id)
      return `Se canceló el movimiento. La parada ${label} volvió a la posición ${position} de ${total}.`
    },
  }
}

export function stopLabel(stop: EditorStop): string {
  return stop.stop_type === 'PICKUP'
    ? `recolección ${stop.service_request.request_code}`
    : `descargue en ${stop.unload_branch?.name ?? 'planta sin elegir'}`
}

// `datetime-local` <-> ISO del backend, con la fecha del recorrido.
function isoToTime(value: string | null): string {
  if (!value) return ''
  const date = new Date(value)
  if (Number.isNaN(date.getTime())) return ''
  return `${String(date.getHours()).padStart(2, '0')}:${String(date.getMinutes()).padStart(2, '0')}`
}

function timeToIso(datePart: string, time: string): string | null {
  if (!time || !datePart) return null
  const date = new Date(`${datePart}T${time}`)
  return Number.isNaN(date.getTime()) ? null : date.toISOString()
}

function parseKm(value: string): number | null {
  if (value.trim() === '') return null
  const parsed = Number(value)
  return Number.isFinite(parsed) && parsed >= 0 ? parsed : null
}

export interface CollectionRouteStopListProps {
  stops: EditorStop[]
  loads: Record<string, StopLoad>
  assignment: Record<string, string | null>
  cumulativeKm: Record<string, number | null>
  capacity: Capacity
  /** BOR/CONF: reordenar, quitar y editar franjas/km. */
  editable: boolean
  /** Fecha local del recorrido ("YYYY-MM-DD") para las horas de franja y llegada. */
  routeDate: string
  stopErrors: Record<number, string[]>
  onMove: (from: number, to: number) => void
  onRemove: (key: string) => void
  onUpdate: (key: string, patch: Partial<EditorPickupStop> | Partial<EditorUnloadStop>) => void
  /** EJEC: acciones de ejecución (US6). */
  executing?: boolean
  onCollect?: (stop: EditorPickupStop) => void
  onNotCollected?: (stop: EditorPickupStop) => void
  onUnload?: (stop: EditorUnloadStop) => void
  isBusy?: boolean
}

/**
 * Spec 012 (US1, US3, US8, D7): paradas del recorrido en orden. Se reordena
 * arrastrando (`@dnd-kit/sortable`, también con teclado), con los botones
 * subir/bajar o escribiendo el número de posición; los tres usan la misma
 * `moveStop(from, to)`. Cada parada muestra la carga a bordo después de ella
 * frente a la capacidad, el km del tramo y el acumulado, el descargue
 * asignado y los errores 422 de esa parada.
 */
export function CollectionRouteStopList(props: CollectionRouteStopListProps) {
  const { stops, onMove, editable } = props
  const sensors = useSensors(
    useSensor(PointerSensor, { activationConstraint: { distance: 5 } }),
    useSensor(KeyboardSensor, { coordinateGetter: sortableKeyboardCoordinates })
  )

  const describe = (id: UniqueIdentifier) => {
    const index = stops.findIndex((stop) => stop.key === id)
    const stop = stops[index]
    return { label: stop ? stopLabel(stop) : '', position: index + 1, total: stops.length }
  }

  function handleDragEnd(event: DragEndEvent) {
    const { active, over } = event
    if (!over || active.id === over.id) return
    const from = stops.findIndex((stop) => stop.key === active.id)
    const to = stops.findIndex((stop) => stop.key === over.id)
    onMove(from, to)
  }

  if (stops.length === 0) {
    return <p className="text-sm text-muted-foreground">El recorrido aún no tiene paradas. Agregue recolecciones y descargues.</p>
  }

  return (
    <DndContext
      sensors={sensors}
      collisionDetection={closestCenter}
      onDragEnd={handleDragEnd}
      accessibility={{ announcements: buildAnnouncements(describe), screenReaderInstructions: SCREEN_READER_INSTRUCTIONS }}
    >
      <SortableContext items={stops.map((stop) => stop.key)} strategy={verticalListSortingStrategy} disabled={!editable}>
        <ol className="flex flex-col gap-2" aria-label="Paradas del recorrido">
          {stops.map((stop, index) => (
            <SortableStopRow key={stop.key} stop={stop} index={index} {...props} />
          ))}
        </ol>
      </SortableContext>
    </DndContext>
  )
}

function SortableStopRow({
  stop,
  index,
  stops,
  loads,
  assignment,
  cumulativeKm,
  capacity,
  editable,
  routeDate,
  stopErrors,
  onMove,
  onRemove,
  onUpdate,
  executing = false,
  onCollect,
  onNotCollected,
  onUnload,
  isBusy = false,
}: CollectionRouteStopListProps & { stop: EditorStop; index: number }) {
  const position = index + 1
  const { attributes, listeners, setNodeRef, setActivatorNodeRef, transform, transition, isDragging } = useSortable({
    id: stop.key,
    disabled: !editable,
  })
  const [positionInput, setPositionInput] = useState(String(position))
  useEffect(() => setPositionInput(String(position)), [position])

  function commitPosition() {
    const target = Number(positionInput)
    if (Number.isInteger(target) && target >= 1 && target <= stops.length && target !== position) {
      onMove(index, target - 1)
    } else {
      setPositionInput(String(position))
    }
  }

  const load = loads[stop.key]
  const errors = stopErrors[index] ?? []
  const execution = executionStatusLabel(stop.execution_status)
  const unloadKey = stop.stop_type === 'PICKUP' ? assignment[stop.key] : null
  const assignedUnload = unloadKey ? (stops.find((candidate) => candidate.key === unloadKey) as EditorUnloadStop | undefined) : undefined

  return (
    <li
      ref={setNodeRef}
      data-stop-key={stop.key}
      style={{ transform: CSS.Transform.toString(transform), transition }}
      className={cn(
        'flex flex-col gap-2 rounded-lg border bg-background p-3',
        stop.stop_type === 'UNLOAD' ? 'border-l-4 border-l-amber-500' : 'border-l-4 border-l-primary',
        errors.length > 0 ? 'border-destructive' : 'border-border',
        isDragging && 'z-10 shadow-lg'
      )}
    >
      <div className="flex flex-wrap items-start gap-2">
        {editable && (
          <div className="flex items-center gap-1">
            <button
              type="button"
              ref={setActivatorNodeRef}
              className="cursor-grab rounded p-1 text-muted-foreground hover:bg-muted active:cursor-grabbing"
              aria-label={`Arrastrar parada ${position}`}
              {...attributes}
              {...listeners}
            >
              <GripVerticalIcon className="size-4" aria-hidden="true" />
            </button>
            <Input
              type="number"
              min={1}
              max={stops.length}
              aria-label={`Posición de la parada ${position}`}
              className="h-8 w-14"
              value={positionInput}
              onChange={(event) => setPositionInput(event.target.value)}
              onBlur={commitPosition}
              onKeyDown={(event) => {
                if (event.key === 'Enter') {
                  event.preventDefault()
                  commitPosition()
                }
              }}
            />
            <Button
              type="button"
              size="icon"
              variant="ghost"
              aria-label={`Subir parada ${position}`}
              disabled={index === 0}
              onClick={() => onMove(index, index - 1)}
            >
              <ArrowUpIcon aria-hidden="true" />
            </Button>
            <Button
              type="button"
              size="icon"
              variant="ghost"
              aria-label={`Bajar parada ${position}`}
              disabled={index === stops.length - 1}
              onClick={() => onMove(index, index + 1)}
            >
              <ArrowDownIcon aria-hidden="true" />
            </Button>
          </div>
        )}
        {!editable && (
          <span className="flex size-7 items-center justify-center rounded-full bg-muted text-xs font-medium" aria-label={`Parada ${position}`}>
            {position}
          </span>
        )}

        <div className="flex min-w-0 flex-1 flex-col gap-0.5">
          <div className="flex flex-wrap items-center gap-2">
            <Badge variant={stop.stop_type === 'PICKUP' ? 'default' : 'secondary'}>
              {stop.stop_type === 'PICKUP' ? 'Recolección' : 'Descargue'}
            </Badge>
            {execution && <Badge variant="outline">{execution}</Badge>}
            {stop.stop_type === 'PICKUP' && stop.service_request.is_exclusive_service && <Badge>Servicio exclusivo</Badge>}
          </div>
          {stop.stop_type === 'PICKUP' ? (
            <>
              <Link
                href={`/admin/service-requests/${stop.service_request.id}`}
                className="w-fit font-medium text-primary underline-offset-4 hover:underline"
              >
                {stop.service_request.request_code}
              </Link>
              <span className="text-sm">{stop.generator?.legal_name ?? '—'}</span>
              <span className="text-xs text-muted-foreground">
                {stop.branch?.name ?? '—'}
                {stop.branch?.locality ? ` · ${stop.branch.locality.name}` : ''}
              </span>
              <ul className="text-xs text-muted-foreground">
                {stop.items.map((item) => (
                  <li key={item.waste_service_request_item_id}>
                    {item.waste?.name ?? 'Residuo'} · {formatQuantity(item.scheduled_quantity)} {item.measurement_unit?.code ?? ''}
                    {item.actual_quantity !== null && ` · real: ${formatQuantity(item.actual_quantity)}`}
                  </li>
                ))}
              </ul>
              <span className={cn('text-xs', assignedUnload ? 'text-muted-foreground' : 'font-medium text-destructive')}>
                {assignedUnload ? `Descarga en: ${assignedUnload.unload_branch?.name ?? '—'}` : 'Sin descargue asignado'}
              </span>
              {stop.not_collected_reason && <span className="text-xs">Motivo: {stop.not_collected_reason}</span>}
            </>
          ) : (
            <>
              <span className="font-medium">{stop.unload_branch?.name ?? 'Planta sin elegir'}</span>
              {stop.unload_request && (
                <span className="text-xs">
                  Solicitud de Descargue:{' '}
                  <Link className="text-primary underline-offset-4 hover:underline" href={`/admin/unload-requests/${stop.unload_request.id}`}>
                    {stop.unload_request.request_number}
                  </Link>
                  {stop.unload_request.status ? ` · ${stop.unload_request.status.name}` : ''}
                </span>
              )}
            </>
          )}
        </div>

        <div className="flex flex-col gap-1">
          {load && (
            <>
              <LoadBar dimension="kg" value={load.kg} capacity={capacity.kg} missing={load.missingWeight} />
              <LoadBar dimension="m3" value={load.m3} capacity={capacity.m3} missing={load.missingVolume} />
            </>
          )}
        </div>

        {editable && (
          <Button
            type="button"
            size="icon"
            variant="ghost"
            aria-label={`Quitar parada ${position}`}
            onClick={() => onRemove(stop.key)}
            disabled={stop.execution_status !== null && stop.execution_status !== 'PENDING'}
          >
            <Trash2Icon aria-hidden="true" />
          </Button>
        )}
      </div>

      <div className="flex flex-wrap items-end gap-3 pl-1">
        {stop.stop_type === 'PICKUP' ? (
          <>
            <div className="flex flex-col gap-1">
              <Label htmlFor={`window-start-${stop.key}`} className="text-xs">
                Franja desde
              </Label>
              <Input
                id={`window-start-${stop.key}`}
                type="time"
                className="h-8 w-28"
                disabled={!editable}
                value={isoToTime(stop.pickup_window_start)}
                onChange={(event) => onUpdate(stop.key, { pickup_window_start: timeToIso(routeDate, event.target.value) })}
              />
            </div>
            <div className="flex flex-col gap-1">
              <Label htmlFor={`window-end-${stop.key}`} className="text-xs">
                Franja hasta
              </Label>
              <Input
                id={`window-end-${stop.key}`}
                type="time"
                className="h-8 w-28"
                disabled={!editable}
                value={isoToTime(stop.pickup_window_end)}
                onChange={(event) => onUpdate(stop.key, { pickup_window_end: timeToIso(routeDate, event.target.value) })}
              />
            </div>
          </>
        ) : (
          <div className="flex flex-col gap-1">
            <Label htmlFor={`arrival-${stop.key}`} className="text-xs">
              Llegada estimada
            </Label>
            <Input
              id={`arrival-${stop.key}`}
              type="time"
              className="h-8 w-28"
              disabled={!editable}
              value={isoToTime(stop.planned_arrival_at)}
              onChange={(event) => onUpdate(stop.key, { planned_arrival_at: timeToIso(routeDate, event.target.value) })}
            />
          </div>
        )}
        <div className="flex flex-col gap-1">
          <Label htmlFor={`leg-km-${stop.key}`} className="text-xs">
            Km del tramo
          </Label>
          <Input
            id={`leg-km-${stop.key}`}
            type="number"
            min={0}
            step="any"
            aria-label={`Km del tramo, parada ${position}`}
            className="h-8 w-24"
            disabled={!editable}
            value={stop.leg_km ?? ''}
            onChange={(event) => onUpdate(stop.key, { leg_km: parseKm(event.target.value) })}
          />
        </div>
        <span className="pb-1 text-xs text-muted-foreground">
          {cumulativeKm[stop.key] === null || cumulativeKm[stop.key] === undefined
            ? 'Acumulado: sin dato del tramo'
            : `Acumulado: ${formatKm(cumulativeKm[stop.key])}`}
        </span>

        {executing && stop.execution_status === 'PENDING' && stop.stop_type === 'PICKUP' && (
          <div className="ml-auto flex gap-2">
            <Button type="button" size="sm" disabled={isBusy} onClick={() => onCollect?.(stop)}>
              Marcar recogido
            </Button>
            <Button type="button" size="sm" variant="outline" disabled={isBusy} onClick={() => onNotCollected?.(stop)}>
              Marcar no recogido
            </Button>
          </div>
        )}
        {executing && stop.execution_status === 'PENDING' && stop.stop_type === 'UNLOAD' && (
          <Button type="button" size="sm" className="ml-auto" disabled={isBusy} onClick={() => onUnload?.(stop)}>
            Marcar descargado
          </Button>
        )}
      </div>

      {errors.length > 0 && (
        <ul className="flex flex-col gap-0.5 text-sm text-destructive" role="alert">
          {errors.map((message, errorIndex) => (
            <li key={errorIndex}>{message}</li>
          ))}
        </ul>
      )}
    </li>
  )
}
