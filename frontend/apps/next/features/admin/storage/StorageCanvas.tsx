'use client'

// Spec 026 (T012, FR-006/FR-007, research R6): plano SVG sin librerías
// (Clarification 2). Zoom y arrastre con pointer capture (prototipo
// `renderMap`/`toM`). El lienzo solo traduce eventos a metros; las reglas de
// edición viven en la pantalla.
//
// Plantas grandes (pedido del usuario, 2026-11-29): la cuadrícula se adapta al
// zoom (1, 5, 10, 50 o 100 m) y se dibuja con `<pattern>` (pocos nodos aunque
// la planta mida 1.000 m); las medidas y el arrastre siguen en 1 m. Se desplaza
// con el scroll del contenedor, con espacio + arrastrar o con el botón central,
// y al arrastrar una forma cerca del borde el contenedor se desplaza solo.
import { useEffect, useId, useRef, useState } from 'react'
import { EllipseAreaShape } from './EllipseAreaShape'
import { PolygonAreaShape } from './PolygonAreaShape'
import { RectAreaShape } from './RectAreaShape'
import { CANVAS_MARGIN_M, PX_PER_M, canvasExtent, edgeScrollDelta, gridSteps, type AreaDraft } from './storageGeometry'
import type { CanvasTarget, DecorateLeaf, DragSpec, MeterPoint, Selection, TargetModifiers, Tool } from './storageEditorTypes'

export function StorageCanvas({
  floorName,
  areas,
  selection,
  tool,
  editable,
  zoom,
  overlaps,
  onTargetDown,
  onDragMove,
  onDragEnd,
  onNudge,
  onActivate,
  onBackgroundDown,
  decorateLeaf,
}: {
  floorName: string
  areas: AreaDraft[]
  selection: Selection | null
  tool: Tool
  editable: boolean
  zoom: number
  overlaps: Set<number>
  /** Devuelve el arrastre a iniciar (o `null` si el clic solo selecciona o divide). */
  onTargetDown: (target: CanvasTarget, at: MeterPoint, modifiers: TargetModifiers) => DragSpec | null
  onDragMove: (drag: DragSpec, at: MeterPoint) => void
  onDragEnd: (drag: DragSpec) => void
  /** Flechas del teclado sobre una línea, un vértice o un asa: mueve 1 m. */
  onNudge: (target: CanvasTarget, dx: number, dy: number) => void
  /** Enter/espacio sobre un espacio o un área: lo selecciona. */
  onActivate: (target: CanvasTarget) => void
  onBackgroundDown: () => void
  /** Spec 027: ocupación, selección múltiple y resaltado por espacio. */
  decorateLeaf?: DecorateLeaf
}) {
  const svgRef = useRef<SVGSVGElement | null>(null)
  const dragRef = useRef<DragSpec | null>(null)
  const s = PX_PER_M * zoom
  const { maxX, maxY } = canvasExtent(areas)
  const W = (maxX + CANVAS_MARGIN_M) * s
  const H = (maxY + CANVAS_MARGIN_M) * s
  const X = (meters: number) => (meters + CANVAS_MARGIN_M) * s

  const patternId = `grid-${useId().replace(/[^a-zA-Z0-9_-]/g, '')}`
  const { minor, major, label } = gridSteps(zoom)

  // ---------- Desplazamiento (espacio + arrastrar, botón central) ----------
  const [spaceHeld, setSpaceHeld] = useState(false)
  const panRef = useRef<{ x: number; y: number; left: number; top: number } | null>(null)
  const scrollBox = () => svgRef.current?.parentElement ?? null

  useEffect(() => {
    const typing = (target: EventTarget | null) => target instanceof HTMLElement && (target.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(target.tagName))
    const down = (event: KeyboardEvent) => {
      if (event.code === 'Space' && !typing(event.target)) setSpaceHeld(true)
    }
    const up = (event: KeyboardEvent) => {
      if (event.code === 'Space') setSpaceHeld(false)
    }
    const blur = () => setSpaceHeld(false)
    window.addEventListener('keydown', down)
    window.addEventListener('keyup', up)
    window.addEventListener('blur', blur)
    return () => {
      window.removeEventListener('keydown', down)
      window.removeEventListener('keyup', up)
      window.removeEventListener('blur', blur)
    }
  }, [])

  /** Antes que las formas: con espacio o el botón central el puntero desplaza, no selecciona. */
  function handlePointerDownCapture(event: React.PointerEvent<SVGSVGElement>) {
    if (!(event.button === 1 || (spaceHeld && event.button === 0))) return
    const box = scrollBox()
    if (!box) return
    event.preventDefault()
    event.stopPropagation()
    panRef.current = { x: event.clientX, y: event.clientY, left: box.scrollLeft, top: box.scrollTop }
    try {
      svgRef.current?.setPointerCapture?.(event.pointerId)
    } catch {
      // Sin captura el desplazamiento sigue por los eventos del SVG.
    }
  }

  // ---------- Desplazamiento automático al arrastrar cerca del borde ----------
  const lastPointer = useRef<{ x: number; y: number } | null>(null)
  const frameRef = useRef<number | null>(null)

  function stopEdgeScroll() {
    if (frameRef.current !== null && typeof cancelAnimationFrame === 'function') cancelAnimationFrame(frameRef.current)
    frameRef.current = null
  }

  function edgeScrollLoop() {
    const drag = dragRef.current
    const box = scrollBox()
    const point = lastPointer.current
    if (!drag || !box || !point) {
      frameRef.current = null
      return
    }
    const { dx, dy } = edgeScrollDelta(point, box.getBoundingClientRect())
    if (dx !== 0 || dy !== 0) {
      box.scrollLeft += dx
      box.scrollTop += dy
      // El contenido se movió bajo el puntero quieto: la forma sigue al puntero (el lienzo crece con ella).
      onDragMove(drag, toMeters({ clientX: point.x, clientY: point.y }))
    }
    frameRef.current = requestAnimationFrame(edgeScrollLoop)
  }

  useEffect(() => stopEdgeScroll, [])

  function toMeters(event: { clientX: number; clientY: number }): MeterPoint {
    const box = svgRef.current?.getBoundingClientRect()
    return {
      x: (event.clientX - (box?.left ?? 0)) / s - CANVAS_MARGIN_M,
      y: (event.clientY - (box?.top ?? 0)) / s - CANVAS_MARGIN_M,
    }
  }

  function handleTargetDown(event: React.PointerEvent<SVGElement>, target: CanvasTarget) {
    if (event.button !== undefined && event.button > 0) return
    event.stopPropagation()
    const drag = onTargetDown(target, toMeters(event), { multi: event.ctrlKey || event.shiftKey || event.metaKey })
    if (!drag) return
    dragRef.current = drag
    lastPointer.current = { x: event.clientX, y: event.clientY }
    if (frameRef.current === null && typeof requestAnimationFrame === 'function') frameRef.current = requestAnimationFrame(edgeScrollLoop)
    try {
      svgRef.current?.setPointerCapture?.(event.pointerId)
    } catch {
      // Puntero ya liberado (o entorno sin captura): el arrastre sigue por los eventos del SVG.
    }
  }

  function handleTargetKey(event: React.KeyboardEvent<SVGElement>, target: CanvasTarget) {
    if (event.key === 'Enter' || event.key === ' ') {
      event.preventDefault()
      onActivate(target)
      return
    }
    const delta: Record<string, [number, number]> = { ArrowLeft: [-1, 0], ArrowRight: [1, 0], ArrowUp: [0, -1], ArrowDown: [0, 1] }
    const step = delta[event.key]
    if (!step || target.kind === 'leaf' || target.kind === 'mid' || !editable) return
    event.preventDefault()
    onNudge(target, step[0], step[1])
  }

  function finishDrag() {
    panRef.current = null
    stopEdgeScroll()
    const drag = dragRef.current
    if (!drag) return
    dragRef.current = null
    onDragEnd(drag)
  }

  // Reglas cada `label` m (pocas etiquetas aunque la planta sea grande).
  const rulers: React.ReactNode[] = []
  for (let i = 0; i <= maxX; i += label) {
    rulers.push(
      <text key={`rx-${i}`} x={X(i)} y={12} textAnchor="middle" className="fill-muted-foreground font-mono text-[10px]">
        {i}
      </text>
    )
  }
  for (let j = label; j <= maxY; j += label) {
    rulers.push(
      <text key={`ry-${j}`} x={4} y={X(j) + 3} className="fill-muted-foreground font-mono text-[10px]">
        {j}
      </text>
    )
  }
  const minorPx = Math.round(minor * s * 1000) / 1000
  const majorPx = Math.round(major * s * 1000) / 1000

  return (
    <svg
      ref={svgRef}
      role="group"
      aria-label={`Plano de ${floorName}`}
      width={W}
      height={H}
      viewBox={`0 0 ${W} ${H}`}
      className="block touch-none select-none"
      style={panRef.current || spaceHeld ? { cursor: panRef.current ? 'grabbing' : 'grab' } : undefined}
      onPointerDownCapture={handlePointerDownCapture}
      onPointerMove={(event) => {
        const pan = panRef.current
        const box = scrollBox()
        if (pan && box) {
          box.scrollLeft = pan.left - (event.clientX - pan.x)
          box.scrollTop = pan.top - (event.clientY - pan.y)
          return
        }
        if (dragRef.current) {
          lastPointer.current = { x: event.clientX, y: event.clientY }
          onDragMove(dragRef.current, toMeters(event))
        }
      }}
      onPointerUp={finishDrag}
      onPointerCancel={finishDrag}
    >
      <rect x={0} y={0} width={W} height={H} className="fill-card" onPointerDown={onBackgroundDown} />
      <defs>
        <pattern id={`${patternId}-minor`} x={X(0)} y={X(0)} width={minorPx} height={minorPx} patternUnits="userSpaceOnUse">
          <path d={`M ${minorPx} 0 L 0 0 0 ${minorPx}`} fill="none" strokeWidth={1} className="stroke-border/60" />
        </pattern>
        <pattern id={`${patternId}-major`} x={X(0)} y={X(0)} width={majorPx} height={majorPx} patternUnits="userSpaceOnUse">
          <path d={`M ${majorPx} 0 L 0 0 0 ${majorPx}`} fill="none" strokeWidth={1} className="stroke-border" />
        </pattern>
      </defs>
      <g aria-hidden="true" pointerEvents="none">
        <rect x={X(0)} y={X(0)} width={maxX * s} height={maxY * s} fill={`url(#${patternId}-minor)`} />
        <rect x={X(0)} y={X(0)} width={maxX * s} height={maxY * s} fill={`url(#${patternId}-major)`} className="stroke-border" strokeWidth={1} />
        {rulers}
      </g>
      {areas.map((area) => {
        const props = {
          area,
          s,
          X,
          selection,
          editable,
          tool,
          overlapping: overlaps.has(area.id),
          onTargetDown: handleTargetDown,
          onTargetKey: handleTargetKey,
          decorateLeaf,
        }
        if (area.shape === 'RECT') return <RectAreaShape key={area.id} {...props} />
        if (area.shape === 'ELLIPSE') return <EllipseAreaShape key={area.id} {...props} />
        return <PolygonAreaShape key={area.id} {...props} />
      })}
    </svg>
  )
}
