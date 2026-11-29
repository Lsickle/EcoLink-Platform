'use client'

// Spec 026 (T012, FR-006/FR-007, research R6): plano SVG sin librerías
// (Clarification 2). Cuadrícula de 1 m (más marcada cada 5 m) con reglas,
// zoom y arrastre con pointer capture (prototipo `renderMap`/`toM`). El lienzo
// solo traduce eventos a metros; las reglas de edición viven en la pantalla.
import { useRef } from 'react'
import { EllipseAreaShape } from './EllipseAreaShape'
import { PolygonAreaShape } from './PolygonAreaShape'
import { RectAreaShape } from './RectAreaShape'
import { CANVAS_MARGIN_M, PX_PER_M, canvasExtent, type AreaDraft } from './storageGeometry'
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
    const drag = dragRef.current
    if (!drag) return
    dragRef.current = null
    onDragEnd(drag)
  }

  const gridLines: React.ReactNode[] = []
  for (let i = 0; i <= maxX; i++) {
    gridLines.push(<line key={`gx-${i}`} x1={X(i)} y1={X(0)} x2={X(i)} y2={H} strokeWidth={1} className={i % 5 ? 'stroke-border/60' : 'stroke-border'} />)
  }
  for (let j = 0; j <= maxY; j++) {
    gridLines.push(<line key={`gy-${j}`} x1={X(0)} y1={X(j)} x2={W} y2={X(j)} strokeWidth={1} className={j % 5 ? 'stroke-border/60' : 'stroke-border'} />)
  }
  const rulers: React.ReactNode[] = []
  for (let i = 0; i <= maxX; i += 5) {
    rulers.push(
      <text key={`rx-${i}`} x={X(i)} y={12} textAnchor="middle" className="fill-muted-foreground font-mono text-[10px]">
        {i}
      </text>
    )
  }
  for (let j = 5; j <= maxY; j += 5) {
    rulers.push(
      <text key={`ry-${j}`} x={4} y={X(j) + 3} className="fill-muted-foreground font-mono text-[10px]">
        {j}
      </text>
    )
  }

  return (
    <svg
      ref={svgRef}
      role="group"
      aria-label={`Plano de ${floorName}`}
      width={W}
      height={H}
      viewBox={`0 0 ${W} ${H}`}
      className="block touch-none select-none"
      onPointerMove={(event) => {
        if (dragRef.current) onDragMove(dragRef.current, toMeters(event))
      }}
      onPointerUp={finishDrag}
      onPointerCancel={finishDrag}
    >
      <rect x={0} y={0} width={W} height={H} className="fill-card" onPointerDown={onBackgroundDown} />
      <g aria-hidden="true" pointerEvents="none">
        {gridLines}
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
