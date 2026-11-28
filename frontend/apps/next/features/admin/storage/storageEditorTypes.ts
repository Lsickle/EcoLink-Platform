// Spec 026 (T012): tipos del editor compartidos por el lienzo, las formas y la pantalla.
import type { AreaDraft } from './storageGeometry'

/** Herramienta activa: seleccionar/mover o dividir con línea vertical u horizontal. */
export type Tool = 'select' | 'V' | 'H'

/** Qué está seleccionado: un área, un espacio de una RECT, una línea (por ruta) o un vértice. */
export interface Selection {
  areaId: number
  leafUid?: string
  dividerPath?: string
  vertex?: number
}

/** Elemento del plano sobre el que se presionó el puntero. */
export type CanvasTarget =
  | { kind: 'leaf'; areaId: number; leafUid: string }
  | { kind: 'divider'; areaId: number; path: string }
  | { kind: 'vertex'; areaId: number; index: number }
  | { kind: 'mid'; areaId: number; index: number }
  | { kind: 'radius'; areaId: number; axis: 'rx' | 'ry' }

/** Arrastre en curso; `start` es el área al empezar (si al soltar cambió, se guarda). */
export type DragSpec =
  | { kind: 'divider'; areaId: number; path: string; start: AreaDraft }
  | { kind: 'vertex'; areaId: number; index: number; start: AreaDraft }
  | { kind: 'radius'; areaId: number; axis: 'rx' | 'ry'; start: AreaDraft }
  | { kind: 'move'; areaId: number; ox: number; oy: number; start: AreaDraft }

export interface MeterPoint {
  x: number
  y: number
}

/** Props comunes de las tres formas. */
export interface ShapeProps {
  area: AreaDraft
  /** Píxeles por metro con el zoom aplicado. */
  s: number
  /** Metros del piso -> píxeles del lienzo (con margen para cotas). */
  X: (meters: number) => number
  selection: Selection | null
  editable: boolean
  tool: Tool
  overlapping: boolean
  onTargetDown: (event: React.PointerEvent<SVGElement>, target: CanvasTarget) => void
  onTargetKey: (event: React.KeyboardEvent<SVGElement>, target: CanvasTarget) => void
}
