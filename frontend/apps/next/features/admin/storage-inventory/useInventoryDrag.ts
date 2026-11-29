'use client'

// Spec 027 (T019, research R8): arrastre con eventos de puntero propios, sin
// librerías. Se arrastra desde "Por ubicar" o desde el contenido de un espacio
// y se suelta sobre un espacio del plano (`data-space-id`), sobre la columna de
// otro espacio (`data-drop-space`) o sobre la zona "Tratar" (`data-drop-treat`).
// El arrastre empieza después de mover 4 px (un clic no arrastra) y se cancela
// con Escape. Cada acción tiene además su alternativa con botón.
import { useCallback, useEffect, useRef, useState } from 'react'
import type { StoragePlacementItem, UnplacedRow } from 'app/features/admin/storageInventoryTypes'

export type DragPayload = { kind: 'unplaced'; row: UnplacedRow } | { kind: 'placement'; item: StoragePlacementItem; fromSpaceId: number }

export type DropTarget = { kind: 'space'; spaceId: number } | { kind: 'treat' }

const DRAG_THRESHOLD_PX = 4

/** El destino bajo el puntero (o `null` si se soltó fuera de un destino). */
export function resolveDropTarget(element: Element | null): DropTarget | null {
  const zone = element?.closest?.('[data-drop-treat],[data-drop-space],[data-space-id]')
  if (!zone) return null
  if (zone.hasAttribute('data-drop-treat')) return { kind: 'treat' }
  const spaceId = Number(zone.getAttribute('data-drop-space') ?? zone.getAttribute('data-space-id'))
  return Number.isInteger(spaceId) && spaceId > 0 ? { kind: 'space', spaceId } : null
}

export interface DragGhost {
  label: string
  x: number
  y: number
  payload: DragPayload
}

export function useInventoryDrag(onDrop: (payload: DragPayload, target: DropTarget) => void) {
  const [ghost, setGhost] = useState<DragGhost | null>(null)
  const onDropRef = useRef(onDrop)
  const cleanupRef = useRef<(() => void) | null>(null)

  useEffect(() => {
    onDropRef.current = onDrop
  }, [onDrop])

  useEffect(() => () => cleanupRef.current?.(), [])

  const start = useCallback((event: React.PointerEvent, payload: DragPayload, label: string) => {
    if (event.button !== undefined && event.button > 0) return
    // Los botones y campos dentro de la fila no arrastran.
    if ((event.target as Element).closest?.('button, a, input, textarea, select, [role="combobox"]')) return
    cleanupRef.current?.()
    const startX = event.clientX
    const startY = event.clientY
    let active = false

    const move = (moveEvent: PointerEvent) => {
      if (!active && Math.hypot(moveEvent.clientX - startX, moveEvent.clientY - startY) > DRAG_THRESHOLD_PX) active = true
      if (active) setGhost({ label, x: moveEvent.clientX, y: moveEvent.clientY, payload })
    }
    const finish = () => {
      window.removeEventListener('pointermove', move)
      window.removeEventListener('pointerup', up)
      window.removeEventListener('pointercancel', finish)
      window.removeEventListener('keydown', escape)
      cleanupRef.current = null
      setGhost(null)
    }
    const up = (upEvent: PointerEvent) => {
      const wasActive = active
      finish()
      if (!wasActive) return
      // Con mouse el destino es el elemento bajo el puntero; con toque (captura implícita) se busca por posición.
      const under = typeof document.elementFromPoint === 'function' ? document.elementFromPoint(upEvent.clientX, upEvent.clientY) : null
      const target = resolveDropTarget(under ?? (upEvent.target as Element | null))
      if (target) onDropRef.current(payload, target)
    }
    const escape = (keyEvent: KeyboardEvent) => {
      if (keyEvent.key === 'Escape') finish()
    }

    window.addEventListener('pointermove', move)
    window.addEventListener('pointerup', up)
    window.addEventListener('pointercancel', finish)
    window.addEventListener('keydown', escape)
    cleanupRef.current = finish
  }, [])

  return { start, ghost }
}
