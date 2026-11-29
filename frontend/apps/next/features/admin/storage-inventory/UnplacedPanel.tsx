'use client'

// Spec 027 (T018/T019, FR-017, US1-2, US2): residuos recibidos con cantidad
// fuera del almacenamiento. Un agrupado es una fila con sus conteos; por
// residuo, cada residuo con su generador, su solicitud y su propio remanente
// (Clarification 26). Se arrastra a un espacio o se usa "Ubicar en…".
import { GripVertical } from 'lucide-react'
import { Button } from '@/components/ui/button'
import type { UnplacedRow } from 'app/features/admin/storageInventoryTypes'
import { formatDate } from 'app/features/admin/formatDate'
import { OVER_PLACED_CLASS, formatQty, lotDetail, lotName, num, overPlacedText } from './inventoryFormat'
import type { DragPayload } from './useInventoryDrag'

export function UnplacedPanel({
  rows,
  isLoading,
  canPlace,
  onDragStart,
  onPlace,
}: {
  rows: UnplacedRow[]
  isLoading: boolean
  canPlace: boolean
  onDragStart: (event: React.PointerEvent, payload: DragPayload, label: string) => void
  onPlace: (row: UnplacedRow) => void
}) {
  return (
    <section aria-label="Por ubicar" className="flex flex-col gap-2">
      <h2 className="text-xs font-semibold tracking-wide text-muted-foreground uppercase">Por ubicar</h2>
      {isLoading && rows.length === 0 && <p className="text-sm text-muted-foreground">Cargando…</p>}
      {!isLoading && rows.length === 0 && <p className="text-sm text-muted-foreground">No hay residuos por ubicar.</p>}
      <ul className="flex flex-col gap-1.5">
        {rows.map((row) => {
          const name = lotName(row.lot)
          // Clarification 25: también aparecen residuos sin nada por ubicar pero con lo ubicado de más.
          const placeable = canPlace && num(row.unplaced_kg) > 0
          const over = overPlacedText(row.lot)
          const quantity = `${formatQty(row.unplaced_kg)} kg por ubicar`
          return (
            <li
              key={row.lot.uuid}
              aria-label={`${name}, ${formatQty(row.unplaced_kg)} kg por ubicar`}
              className={`flex flex-col gap-1 rounded-lg border border-border bg-muted/30 p-2 text-sm ${placeable ? 'cursor-grab touch-none select-none active:cursor-grabbing' : ''}`}
              onPointerDown={placeable ? (event) => onDragStart(event, { kind: 'unplaced', row }, name) : undefined}
            >
              <div className="flex items-start gap-1.5">
                {placeable && <GripVertical className="mt-0.5 size-3.5 shrink-0 text-muted-foreground" aria-hidden="true" />}
                <div className="min-w-0">
                  <p className="truncate font-medium" title={name}>
                    {name}
                  </p>
                  <p className="truncate text-xs text-muted-foreground">{lotDetail(row.lot)}</p>
                  <p className="text-xs text-muted-foreground">
                    {row.treatment.name ?? 'Tratamiento'}
                    {row.received_at ? ` · recibido ${formatDate(row.received_at)}` : ''}
                  </p>
                  <p className="font-mono text-xs tabular-nums">{quantity}</p>
                  {over && <p className={`mt-1 ${OVER_PLACED_CLASS}`}>{over}</p>}
                </div>
              </div>
              {placeable && (
                <Button type="button" variant="outline" size="xs" className="self-start" onClick={() => onPlace(row)}>
                  Ubicar en…
                </Button>
              )}
            </li>
          )
        })}
      </ul>
    </section>
  )
}
