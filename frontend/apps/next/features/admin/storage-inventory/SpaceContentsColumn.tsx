'use client'

// Spec 027 (T018–T020, FR-016, US3-3): contenido de un espacio seleccionado.
// Cada residuo recibido con su cantidad (kg y litros si aplica), fecha de
// ingreso y quién lo ubicó; total y cupo del espacio. La columna es destino de
// arrastre (`data-drop-space`) para trasladar entre las dos columnas, y cada
// residuo se arrastra o se mueve con sus botones.
import { useEffect, useState } from 'react'
import { GripVertical, X } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { getSpaceContents } from 'app/features/admin/storageInventoryApi'
import type { SpaceContents, StoragePlacementItem } from 'app/features/admin/storageInventoryTypes'
import { formatDateTime } from '../collection-routes/collectionRouteFormat'
import { LEVEL_BADGE, LEVEL_LABEL, OVER_PLACED_CLASS, formatPercent, formatQty, inventoryErrorText, lotDetail, lotName, overPlacedText, unitText } from './inventoryFormat'
import type { DragPayload } from './useInventoryDrag'

export type PlacementAction = 'transfer' | 'treat' | 'withdraw' | 'history'

export function SpaceContentsColumn({
  spaceId,
  spaceName,
  reloadKey,
  canMove,
  canExit,
  dragging,
  onDragStart,
  onAction,
  onSpaceHistory,
  onClose,
}: {
  spaceId: number
  spaceName: string
  reloadKey: number
  /** Trasladar (no en una sede inactiva). */
  canMove: boolean
  /** Tratar, entregar o registrar merma. */
  canExit: boolean
  dragging: boolean
  onDragStart: (event: React.PointerEvent, payload: DragPayload, label: string) => void
  onAction: (action: PlacementAction, item: StoragePlacementItem, contents: SpaceContents) => void
  onSpaceHistory: () => void
  onClose: () => void
}) {
  const [contents, setContents] = useState<SpaceContents | null>(null)
  const [error, setError] = useState<string | null>(null)

  useEffect(() => {
    let cancelled = false
    setError(null)
    getSpaceContents(spaceId)
      .then((data) => {
        if (!cancelled) setContents(data)
      })
      .catch((err: unknown) => {
        if (!cancelled) setError(inventoryErrorText(err, 'No se pudo cargar el contenido del espacio.'))
      })
    return () => {
      cancelled = true
    }
  }, [spaceId, reloadKey])

  const space = contents?.space
  const unit = space ? unitText(space.capacity_unit) : 'kg'
  const draggable = canMove || canExit

  return (
    <section
      aria-label={`Contenido de ${spaceName}`}
      data-drop-space={spaceId}
      className={`flex min-h-0 min-w-0 flex-1 flex-col gap-2 overflow-auto rounded-lg border p-2 ${dragging && canMove ? 'border-dashed border-sky-500 bg-sky-500/5' : 'border-border'}`}
    >
      <header className="flex items-start justify-between gap-2">
        <div className="min-w-0">
          <h3 className="truncate text-sm font-semibold" title={spaceName}>
            {spaceName}
          </h3>
          {space && (
            <p className="truncate text-xs text-muted-foreground">
              {space.area.name} · {space.floor.name}
            </p>
          )}
        </div>
        <Button type="button" variant="ghost" size="icon-xs" aria-label="Quitar de la selección" title="Quitar de la selección" onClick={onClose}>
          <X aria-hidden="true" />
        </Button>
      </header>

      {error && (
        <p className="text-sm text-destructive" role="alert">
          {error}
        </p>
      )}
      {!contents && !error && <p className="text-sm text-muted-foreground">Cargando…</p>}

      {contents && space && (
        <>
          <div className="flex flex-col gap-1 text-xs">
            <div className="flex items-center gap-2">
              <span aria-hidden="true" className={`inline-block size-2.5 rounded-sm ${LEVEL_BADGE[space.level]}`} />
              <span className="font-medium">
                {formatPercent(space.percent)} · {LEVEL_LABEL[space.level]}
              </span>
            </div>
            <div className="h-1.5 overflow-hidden rounded bg-muted" aria-hidden="true">
              <i className={`block h-full ${LEVEL_BADGE[space.level]}`} style={{ width: `${Math.min(100, Number(space.percent) || 0)}%` }} />
            </div>
            <p className="font-mono tabular-nums">
              Ocupación: {formatQty(contents.used)} / {formatQty(space.max_capacity)} {unit}
            </p>
            <p className="font-mono tabular-nums">
              Libre: {formatQty(contents.free)} {unit}
            </p>
            <p className="text-muted-foreground">
              Alerta amarilla desde {space.warn_pct} % · roja desde {space.crit_pct} %
            </p>
          </div>

          {contents.items.length === 0 ? (
            <p className="rounded-md border border-dashed border-border p-2 text-xs text-muted-foreground">
              Espacio vacío.{canMove ? ' Arrastre aquí un residuo de "Por ubicar" o de otro espacio.' : ''}
            </p>
          ) : (
            <ul className="flex flex-col gap-1.5">
              {contents.items.map((item) => {
                const name = lotName(item.lot)
                return (
                  <li
                    key={item.placement_uuid}
                    aria-label={`${name}, ${formatQty(item.quantity_kg)} kg`}
                    className={`flex flex-col gap-1 rounded-lg border border-border bg-background p-2 text-sm ${draggable ? 'cursor-grab touch-none select-none active:cursor-grabbing' : ''}`}
                    onPointerDown={draggable ? (event) => onDragStart(event, { kind: 'placement', item, fromSpaceId: spaceId }, name) : undefined}
                  >
                    <div className="flex items-start gap-1.5">
                      {draggable && <GripVertical className="mt-0.5 size-3.5 shrink-0 text-muted-foreground" aria-hidden="true" />}
                      <div className="min-w-0 flex-1">
                        <div className="flex items-baseline justify-between gap-2">
                          <p className="truncate font-medium" title={name}>
                            {name}
                          </p>
                          <span className="shrink-0 font-mono text-xs tabular-nums">
                            {formatQty(item.quantity_kg)} kg{item.quantity_l !== null ? ` · ${formatQty(item.quantity_l)} L` : ''}
                          </span>
                        </div>
                        <p className="truncate text-xs text-muted-foreground">{lotDetail(item.lot)}</p>
                        {overPlacedText(item.lot) && <p className={`my-0.5 ${OVER_PLACED_CLASS}`}>{overPlacedText(item.lot)}</p>}
                        <p className="text-xs text-muted-foreground">
                          Ingresó {formatDateTime(item.first_placed_at)}
                          {item.first_placed_by?.name ? ` · ${item.first_placed_by.name}` : ''}
                        </p>
                      </div>
                    </div>
                    <div className="flex flex-wrap gap-1">
                      {canMove && (
                        <Button type="button" variant="outline" size="xs" onClick={() => onAction('transfer', item, contents)}>
                          Trasladar…
                        </Button>
                      )}
                      {canExit && (
                        <>
                          <Button type="button" variant="outline" size="xs" onClick={() => onAction('treat', item, contents)}>
                            Tratar…
                          </Button>
                          <Button type="button" variant="outline" size="xs" onClick={() => onAction('withdraw', item, contents)}>
                            Sacar…
                          </Button>
                        </>
                      )}
                      <Button type="button" variant="ghost" size="xs" onClick={() => onAction('history', item, contents)}>
                        Historial
                      </Button>
                    </div>
                  </li>
                )
              })}
            </ul>
          )}
          <Button type="button" variant="ghost" size="sm" className="self-start" onClick={onSpaceHistory}>
            Historial del espacio
          </Button>
        </>
      )}
    </section>
  )
}
