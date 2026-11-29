// Spec 026 (T011, research R3/R6): geometría pura del diseño de áreas, portada
// del prototipo aprobado (`.prototipos/editor-almacenamiento.html`: `layout`,
// `dividers`, `linesIn`, límites de arrastre, cotas, superficie). Sin React ni
// DOM: el servidor revalida todo (R3, fuente de verdad); esto es la mitad de UI
// para que el lienzo no proponga diseños que el servidor va a rechazar.
//
// Convenciones:
// - Todo en metros enteros (Clarification 3); los clics se ajustan con `Math.round`.
// - Un área RECT tiene `length` (largo, eje X) y `width` (ancho, eje Y), como el
//   "Largo (m)" / "Ancho (m)" del prototipo.
// - Una ELLIPSE guarda en `x`/`y` su CENTRO (prototipo y contrato del backend).
// - Todas las áreas tienen `root`: las RECT son un árbol de cortes; las POLYGON y
//   ELLIPSE, una sola hoja (FR-003: no se dividen en esta spec).
import type { CapacityUnit, DividerDir, StoragePoint, StorageShape } from 'app/features/admin/storageLayoutTypes'

export interface Rect {
  x: number
  y: number
  w: number
  h: number
}

export interface Bounds {
  x1: number
  y1: number
  x2: number
  y2: number
}

/** Espacio (hoja). `uid` = `s-<id>` si viene del servidor o `tmp-N` si es nuevo. */
export interface DraftLeaf {
  type: 'leaf'
  uid: string
  spaceId: number | null
  name: string
  heightM: number
  capacity: number
  unit: CapacityUnit
  warnPct: number
  critPct: number
  hasStock: boolean
  /** Cantidad almacenada (spec 027) en la unidad del espacio; la capacidad no puede quedar por debajo. */
  stored: number
  /** Capacidad repartida automáticamente al dividir; deja de seguir la superficie al editarla. */
  autoCapacity?: boolean
}

/** Corte. Se identifica por su ruta en el árbol (`''`, `'a'`, `'ba'`...). */
export interface DraftSplit {
  type: 'split'
  dir: DividerDir
  at: number
  a: DraftNode
  b: DraftNode
  /** El espacio que se dividió en esta sesión: quitar la línea lo restaura. */
  origin?: DraftLeaf
}

export type DraftNode = DraftLeaf | DraftSplit

export interface AreaDraft {
  id: number
  floorId: number
  name: string
  shape: StorageShape
  /** RECT/POLYGON: esquina superior izquierda (origen de `points`). ELLIPSE: centro. */
  x: number
  y: number
  length: number
  width: number
  rx: number
  ry: number
  points: StoragePoint[]
  root: DraftNode
  version: number
  dirty: boolean
}

/** Margen del lienzo en metros (para las cotas) y píxeles por metro a zoom 1 (prototipo). */
export const CANVAS_MARGIN_M = 4
export const PX_PER_M = 28
/** Plantas de cientos de metros: hasta ~2 % para ver 1.000 m completos. */
export const ZOOM_MIN = 0.02
export const ZOOM_MAX = 2.5
/** Los botones +/− multiplican (pasos útiles también a zoom bajo). */
export const ZOOM_FACTOR = 1.25
export const POLYGON_MAX_VERTICES = 50
/** Límites técnicos del backend (contracts "Detalles de la implementación"). */
export const MAX_SIZE_M = 1000
export const MAX_SPACES_PER_AREA = 100
export const MAX_SPACES_ERROR = `El área no puede tener más de ${MAX_SPACES_PER_AREA} espacios.`

export const THRESHOLD_ERROR = 'La alerta amarilla debe ser menor que la roja, y la roja como máximo 100 %.'

const formatter0 = new Intl.NumberFormat('es-CO', { maximumFractionDigits: 0 })
const formatter1 = new Intl.NumberFormat('es-CO', { minimumFractionDigits: 1, maximumFractionDigits: 1 })

/** Formato colombiano; un decimal solo si el valor no es entero. */
export function formatMeters(value: number): string {
  return Number.isInteger(Math.round(value * 1000) / 1000) ? formatter0.format(value) : formatter1.format(value)
}

export function formatQuantity(value: number): string {
  return new Intl.NumberFormat('es-CO', { maximumFractionDigits: 3 }).format(value)
}

export function unitLabel(unit: CapacityUnit): string {
  return unit === 'L' ? 'L' : 'kg'
}

// ---------- Árbol de cortes (RECT) ----------

function childRects(split: DraftSplit, r: Rect): [Rect, Rect] {
  return split.dir === 'V'
    ? [
        { x: r.x, y: r.y, w: split.at - r.x, h: r.h },
        { x: split.at, y: r.y, w: r.x + r.w - split.at, h: r.h },
      ]
    : [
        { x: r.x, y: r.y, w: r.w, h: split.at - r.y },
        { x: r.x, y: split.at, w: r.w, h: r.y + r.h - split.at },
      ]
}

export interface LeafCell {
  leaf: DraftLeaf
  r: Rect
  path: string
}

export function layoutLeaves(node: DraftNode, r: Rect, path = '', out: LeafCell[] = []): LeafCell[] {
  if (node.type === 'leaf') {
    out.push({ leaf: node, r, path })
    return out
  }
  const [ra, rb] = childRects(node, r)
  layoutLeaves(node.a, ra, `${path}a`, out)
  layoutLeaves(node.b, rb, `${path}b`, out)
  return out
}

export interface DividerCell {
  split: DraftSplit
  r: Rect
  dir: DividerDir
  at: number
  path: string
}

export function dividersOf(node: DraftNode, r: Rect, path = '', out: DividerCell[] = []): DividerCell[] {
  if (node.type === 'leaf') return out
  out.push({ split: node, r, dir: node.dir, at: node.at, path })
  const [ra, rb] = childRects(node, r)
  dividersOf(node.a, ra, `${path}a`, out)
  dividersOf(node.b, rb, `${path}b`, out)
  return out
}

export function linesIn(node: DraftNode, dir: DividerDir, out: number[] = []): number[] {
  if (node.type === 'leaf') return out
  if (node.dir === dir) out.push(node.at)
  linesIn(node.a, dir, out)
  linesIn(node.b, dir, out)
  return out
}

export function leavesOf(node: DraftNode): DraftLeaf[] {
  return node.type === 'leaf' ? [node] : [...leavesOf(node.a), ...leavesOf(node.b)]
}

export function nodeAt(root: DraftNode, path: string): DraftNode | null {
  let node: DraftNode = root
  for (const step of path) {
    if (node.type === 'leaf') return null
    node = step === 'a' ? node.a : node.b
  }
  return node
}

/** Rectángulo del nodo en `path` dentro del área `r`. */
export function rectAt(root: DraftNode, path: string, r: Rect): Rect | null {
  let node: DraftNode = root
  let rect = r
  for (const step of path) {
    if (node.type === 'leaf') return null
    const [ra, rb] = childRects(node, rect)
    rect = step === 'a' ? ra : rb
    node = step === 'a' ? node.a : node.b
  }
  return rect
}

export function replaceAt(root: DraftNode, path: string, next: DraftNode): DraftNode {
  if (path === '') return next
  if (root.type === 'leaf') return root
  const [step, rest] = [path[0], path.slice(1)]
  return step === 'a' ? { ...root, a: replaceAt(root.a, rest, next) } : { ...root, b: replaceAt(root.b, rest, next) }
}

export function findLeafPath(root: DraftNode, uid: string): string | null {
  const hit = layoutLeaves(root, { x: 0, y: 0, w: 0, h: 0 }).find((cell) => cell.leaf.uid === uid)
  return hit ? hit.path : null
}

/** Cadena de cotas: extremos + líneas de cada dirección, sin repetir (prototipo). */
export function dimensionChain(root: DraftNode, length: number, width: number): { xs: number[]; ys: number[] } {
  const sorted = (values: number[]) => Array.from(new Set(values)).sort((p, q) => p - q)
  return { xs: sorted([0, ...linesIn(root, 'V'), length]), ys: sorted([0, ...linesIn(root, 'H'), width]) }
}

/** Largo (V) o ancho (H) mínimo del área por sus divisiones internas (US1-6). */
export function minRectSize(root: DraftNode, dir: DividerDir): number {
  return Math.max(1, ...linesIn(root, dir).map((at) => at + 1))
}

/** FR-005: reparto proporcional; entero si alcanza, si no con 3 decimales (numeric(14,3)). */
export function splitCapacity(capacity: number, ratio: number): [number, number] {
  const round3 = (value: number) => Math.round(value * 1000) / 1000
  const a = Math.round(capacity * ratio)
  if (a > 0 && capacity - a > 0) return [a, round3(capacity - a)]
  const a3 = round3(capacity * ratio)
  return [a3, round3(capacity - a3)]
}

const SPLIT_NAMES: Record<DividerDir, [string, string]> = { V: ['oeste', 'este'], H: ['norte', 'sur'] }

/**
 * US1-3: corta la hoja en `path` en el punto del clic (`rawPos`, m desde la
 * esquina del área), ajustado a 1 m y sin dejar lados de menos de 1 m.
 */
export function splitLeaf(
  root: DraftNode,
  path: string,
  area: Rect,
  dir: DividerDir,
  rawPos: number,
  uids: [string, string]
): { root: DraftNode; at: number } | { error: string } {
  const node = nodeAt(root, path)
  const r = rectAt(root, path, area)
  if (!node || node.type !== 'leaf' || !r) return { error: 'Selecciona un espacio para dividirlo.' }
  if (node.hasStock) return { error: 'Este espacio tiene residuos almacenados: primero hay que vaciarlo para dividirlo.' }
  if (leavesOf(root).length >= MAX_SPACES_PER_AREA) return { error: MAX_SPACES_ERROR }
  const v = dir === 'V'
  const start = v ? r.x : r.y
  const size = v ? r.w : r.h
  if (size < 2) return { error: 'El espacio mide menos de 2 m en esa dirección: no se puede dividir.' }
  const at = Math.min(start + size - 1, Math.max(start + 1, Math.round(rawPos)))
  const [capA, capB] = splitCapacity(node.capacity, (at - start) / size)
  const [nameA, nameB] = SPLIT_NAMES[dir]
  const child = (uid: string, suffix: string, capacity: number): DraftLeaf => ({
    ...node,
    uid,
    spaceId: null,
    name: `${node.name} ${suffix}`,
    capacity,
    hasStock: false,
    stored: 0,
    autoCapacity: true,
  })
  const split: DraftSplit = { type: 'split', dir, at, a: child(uids[0], nameA, capA), b: child(uids[1], nameB, capB), origin: node }
  return { root: replaceAt(root, path, split), at }
}

/** US1-4: rango de arrastre de la línea en `split` (rectángulo `r`): ≥ 1 m y sin cruzar otras. */
export function dividerRange(split: DraftSplit, r: Rect): { lo: number; hi: number } {
  const v = split.dir === 'V'
  const start = v ? r.x : r.y
  const end = start + (v ? r.w : r.h)
  return {
    lo: Math.max(start + 1, ...linesIn(split.a, split.dir).map((at) => at + 1)),
    hi: Math.min(end - 1, ...linesIn(split.b, split.dir).map((at) => at - 1)),
  }
}

/** Mueve la línea en `path` a `rawPos` ajustado y limitado; reparte la capacidad automática (FR-005). */
export function moveDivider(root: DraftNode, path: string, rawPos: number, area: Rect): DraftNode {
  const node = nodeAt(root, path)
  const r = rectAt(root, path, area)
  if (!node || node.type !== 'split' || !r) return root
  const { lo, hi } = dividerRange(node, r)
  const at = Math.min(hi, Math.max(lo, Math.round(rawPos)))
  if (at === node.at) return root
  let next: DraftSplit = { ...node, at }
  const { a, b } = node
  if (a.type === 'leaf' && b.type === 'leaf' && a.autoCapacity && b.autoCapacity && a.unit === b.unit) {
    const start = node.dir === 'V' ? r.x : r.y
    const size = node.dir === 'V' ? r.w : r.h
    const [capA, capB] = splitCapacity(a.capacity + b.capacity, (at - start) / size)
    next = { ...next, a: { ...a, capacity: capA }, b: { ...b, capacity: capB } }
  }
  return replaceAt(root, path, next)
}

/** US1-5: quita la línea en `path` y une sus espacios (FR-009: nunca con residuos). */
export function removeDivider(root: DraftNode, path: string, mergedUid: string): { root: DraftNode } | { error: string } {
  const node = nodeAt(root, path)
  if (!node || node.type !== 'split') return { error: 'Selecciona una línea para quitarla.' }
  const leaves = leavesOf(node)
  if (leaves.some((l) => l.hasStock)) return { error: 'Uno de los espacios tiene residuos: vacíalo antes de quitar la línea.' }
  if (node.origin) return { root: replaceAt(root, path, node.origin) }
  const [first] = leaves
  const sameUnit = leaves.filter((l) => l.unit === first.unit)
  const merged: DraftLeaf = {
    ...first,
    uid: mergedUid,
    spaceId: null,
    capacity: Math.round(sameUnit.reduce((sum, l) => sum + l.capacity, 0) * 1000) / 1000,
    hasStock: false,
    stored: 0,
    autoCapacity: undefined,
  }
  return { root: replaceAt(root, path, merged) }
}

/** Revisión de seguridad (FR-009): un espacio con residuos no cambia de forma; solo se traslada el área completa. */
export const SHAPE_LOCKED_MESSAGE = 'Este espacio tiene residuos: su forma no se puede cambiar.'
export const HEIGHT_LOCKED_MESSAGE = 'Este espacio tiene residuos: su alto no puede bajar.'

/** FR-009: espacios con residuos cuya celda (relativa al área) cambiaría de posición o de medidas. */
export function changedStockLeaves(before: DraftNode, beforeRect: Rect, after: DraftNode, afterRect: Rect): DraftLeaf[] {
  const next = new Map(layoutLeaves(after, afterRect).map((cell) => [cell.leaf.uid, cell.r]))
  return layoutLeaves(before, beforeRect)
    .filter(({ leaf, r }) => {
      if (!leaf.hasStock) return false
      const now = next.get(leaf.uid)
      return !now || now.x !== r.x || now.y !== r.y || now.w !== r.w || now.h !== r.h
    })
    .map((cell) => cell.leaf)
}

/** FR-009: la línea toca un espacio con residuos (moverla cambiaría su celda). `r` = rectángulo del corte. */
export function dividerLocked(split: DraftSplit, r: Rect): boolean {
  return layoutLeaves(split, r).some(({ leaf, r: cell }) => {
    if (!leaf.hasStock) return false
    return split.dir === 'V' ? cell.x === split.at || cell.x + cell.w === split.at : cell.y === split.at || cell.y + cell.h === split.at
  })
}

// ---------- Polígono ----------

export function polygonArea(points: StoragePoint[]): number {
  const twice = points.reduce((sum, [x, y], i) => {
    const [x2, y2] = points[(i + 1) % points.length]
    return sum + x * y2 - x2 * y
  }, 0)
  return Math.abs(twice) / 2
}

export function polygonSides(points: StoragePoint[]): number[] {
  return points.map(([x, y], i) => {
    const [x2, y2] = points[(i + 1) % points.length]
    return Math.hypot(x2 - x, y2 - y)
  })
}

function orientation(p: StoragePoint, q: StoragePoint, r: StoragePoint): number {
  const value = (q[1] - p[1]) * (r[0] - q[0]) - (q[0] - p[0]) * (r[1] - q[1])
  return value === 0 ? 0 : value > 0 ? 1 : 2
}

function onSegment(p: StoragePoint, q: StoragePoint, r: StoragePoint): boolean {
  return q[0] <= Math.max(p[0], r[0]) && q[0] >= Math.min(p[0], r[0]) && q[1] <= Math.max(p[1], r[1]) && q[1] >= Math.min(p[1], r[1])
}

/** Los segmentos p1–p2 y p3–p4 se tocan o se cruzan (incluye solapes colineales). */
export function segmentsIntersect(p1: StoragePoint, p2: StoragePoint, p3: StoragePoint, p4: StoragePoint): boolean {
  const o1 = orientation(p1, p2, p3)
  const o2 = orientation(p1, p2, p4)
  const o3 = orientation(p3, p4, p1)
  const o4 = orientation(p3, p4, p2)
  if (o1 !== o2 && o3 !== o4) return true
  if (o1 === 0 && onSegment(p1, p3, p2)) return true
  if (o2 === 0 && onSegment(p1, p4, p2)) return true
  if (o3 === 0 && onSegment(p3, p1, p4)) return true
  if (o4 === 0 && onSegment(p3, p2, p4)) return true
  return false
}

/** FR-002 / R3: 3–50 vértices, sin vértices repetidos, sin lados que se crucen ni pliegues, superficie > 0. */
export function polygonIsSimple(points: StoragePoint[]): boolean {
  const n = points.length
  if (n < 3 || n > POLYGON_MAX_VERTICES) return false
  const keys = new Set(points.map(([x, y]) => `${x},${y}`))
  if (keys.size !== n) return false
  if (polygonArea(points) <= 0) return false
  for (let i = 0; i < n; i++) {
    const a1 = points[i]
    const a2 = points[(i + 1) % n]
    for (let j = i + 1; j < n; j++) {
      const b1 = points[j]
      const b2 = points[(j + 1) % n]
      const adjacent = j === i + 1 || (i === 0 && j === n - 1)
      if (!adjacent) {
        if (segmentsIntersect(a1, a2, b1, b2)) return false
        continue
      }
      // Lados vecinos: comparten un vértice; se rechaza que se doblen sobre sí mismos.
      const shared = j === i + 1 ? a2 : a1
      const otherA = j === i + 1 ? a1 : a2
      const otherB = j === i + 1 ? b2 : b1
      if (orientation(otherA, shared, otherB) === 0) {
        const backtracks = onSegment(shared, otherA, otherB) || onSegment(shared, otherB, otherA)
        if (backtracks) return false
      }
    }
  }
  return true
}

/** US2-1: mueve el vértice `i` (ajustado a 1 m); `null` si dejaría lados cruzados. */
export function moveVertex(points: StoragePoint[], i: number, raw: StoragePoint): StoragePoint[] | null {
  const next = points.map((p, k): StoragePoint => (k === i ? [Math.round(raw[0]), Math.round(raw[1])] : p))
  return polygonIsSimple(next) ? next : null
}

/** US2-2: vértice en la mitad del lado `i`; `null` si no cabe (lado de 1 m) o si cruzaría. */
export function insertVertex(points: StoragePoint[], i: number): StoragePoint[] | null {
  if (points.length >= POLYGON_MAX_VERTICES) return null
  const p = points[i]
  const q = points[(i + 1) % points.length]
  const mid: StoragePoint = [Math.round((p[0] + q[0]) / 2), Math.round((p[1] + q[1]) / 2)]
  const next = [...points.slice(0, i + 1), mid, ...points.slice(i + 1)]
  return polygonIsSimple(next) ? next : null
}

/** US2-2: quita el vértice `i`; nunca quedan menos de 3. */
export function removeVertex(points: StoragePoint[], i: number): StoragePoint[] | null {
  if (points.length <= 3) return null
  const next = points.filter((_, k) => k !== i)
  return polygonIsSimple(next) ? next : null
}

/** Deja los vértices relativos con mínimo 0 y el área en coordenadas ≥ 0 (desplaza, no deforma). */
export function normalizePolygon(x: number, y: number, points: StoragePoint[]): { x: number; y: number; points: StoragePoint[] } {
  const minX = Math.min(...points.map((p) => p[0]))
  const minY = Math.min(...points.map((p) => p[1]))
  return {
    x: Math.max(0, x + minX),
    y: Math.max(0, y + minY),
    points: points.map(([px, py]): StoragePoint => [px - minX, py - minY]),
  }
}

// ---------- Elipse ----------

export function ellipseArea(rx: number, ry: number): number {
  return Math.PI * rx * ry
}

// ---------- Área, lienzo y validaciones ----------

export function areaBounds(area: Pick<AreaDraft, 'shape' | 'x' | 'y' | 'length' | 'width' | 'rx' | 'ry' | 'points'>): Bounds {
  if (area.shape === 'RECT') return { x1: area.x, y1: area.y, x2: area.x + area.length, y2: area.y + area.width }
  if (area.shape === 'ELLIPSE') return { x1: area.x - area.rx, y1: area.y - area.ry, x2: area.x + area.rx, y2: area.y + area.ry }
  const xs = area.points.map((p) => p[0] + area.x)
  const ys = area.points.map((p) => p[1] + area.y)
  return { x1: Math.min(...xs), y1: Math.min(...ys), x2: Math.max(...xs), y2: Math.max(...ys) }
}

/** Edge case "áreas superpuestas": se permiten, pero se marcan (aproximación por rectángulo envolvente). */
export function boundsOverlap(p: Bounds, q: Bounds): boolean {
  return p.x1 < q.x2 && q.x1 < p.x2 && p.y1 < q.y2 && q.y1 < p.y2
}

/** Superficie (m²) del espacio hoja `cell` o del área no rectangular. */
export function spaceArea(area: AreaDraft, cell?: Rect): number {
  if (area.shape === 'ELLIPSE') return ellipseArea(area.rx, area.ry)
  if (area.shape === 'POLYGON') return polygonArea(area.points)
  return cell ? cell.w * cell.h : area.length * area.width
}

/** Extensión del lienzo en m: al menos 40 × 28, con 6 m de aire tras la última área (prototipo). */
export function canvasExtent(areas: AreaDraft[]): { maxX: number; maxY: number } {
  let maxX = 40
  let maxY = 28
  for (const area of areas) {
    const b = areaBounds(area)
    maxX = Math.max(maxX, b.x2 + 6)
    maxY = Math.max(maxY, b.y2 + 6)
  }
  return { maxX, maxY }
}

/** Zoom "ajustar al ancho": hasta 125 %; sin piso del 50 % (plantas grandes), en pasos de 5 % (de 0,1 % bajo el 10 %). */
export function fitZoom(containerWidth: number, maxX: number): number {
  if (containerWidth <= 0) return 1
  const exact = containerWidth / ((maxX + CANVAS_MARGIN_M) * PX_PER_M)
  const raw = exact >= 0.1 ? Math.floor(exact * 20) / 20 : Math.floor(exact * 1000) / 1000
  return Math.max(ZOOM_MIN, Math.min(1.25, raw))
}

export function zoomIn(zoom: number): number {
  return Math.min(ZOOM_MAX, zoom * ZOOM_FACTOR)
}

export function zoomOut(zoom: number): number {
  return Math.max(ZOOM_MIN, zoom / ZOOM_FACTOR)
}

const zoomFormat = new Intl.NumberFormat('es-CO', { maximumFractionDigits: 1 })

/** "100 %"; bajo el 10 %, con un decimal ("3,5 %"). */
export function formatZoom(zoom: number): string {
  return zoom < 0.1 ? `${zoomFormat.format(Math.round(zoom * 1000) / 10)} %` : `${Math.round(zoom * 100)} %`
}

/** Escalones de la cuadrícula en metros. Las medidas y el arrastre siguen en 1 m. */
const GRID_LADDER = [1, 5, 10, 50, 100, 500, 1000]
const MIN_GRID_PX = 8
const MIN_LABEL_PX = 40

/**
 * Cuadrícula adaptable: `minor` = el menor escalón que deja las líneas a ≥ 8 px;
 * `major` = el siguiente (líneas marcadas); `label` = paso de las reglas (≥ 40 px, mínimo 5 m).
 */
export function gridSteps(zoom: number): { minor: number; major: number; label: number } {
  const s = PX_PER_M * zoom
  const found = GRID_LADDER.findIndex((step) => step * s >= MIN_GRID_PX)
  const minorIndex = found === -1 ? GRID_LADDER.length - 1 : found
  const minor = GRID_LADDER[minorIndex]
  const major = GRID_LADDER[Math.min(minorIndex + 1, GRID_LADDER.length - 1)]
  const label = GRID_LADDER.find((step) => step >= 5 && step * s >= MIN_LABEL_PX) ?? GRID_LADDER[GRID_LADDER.length - 1]
  return { minor, major, label }
}

/**
 * Desplazamiento automático al arrastrar cerca del borde del contenedor (o
 * fuera de él, con el puntero capturado): px por cuadro, mayor cuanto más cerca.
 */
export function edgeScrollDelta(
  point: { x: number; y: number },
  rect: { left: number; top: number; right: number; bottom: number },
  threshold = 32,
  maxSpeed = 24
): { dx: number; dy: number } {
  const speed = (distance: number) => (distance >= threshold ? 0 : Math.ceil(maxSpeed * (1 - Math.max(0, distance) / threshold)))
  const dx = point.x > rect.right - threshold ? speed(rect.right - point.x) : point.x < rect.left + threshold ? -speed(point.x - rect.left) : 0
  const dy = point.y > rect.bottom - threshold ? speed(rect.bottom - point.y) : point.y < rect.top + threshold ? -speed(point.y - rect.top) : 0
  return { dx, dy }
}

/** FR-004 / R3: enteros con 1 ≤ amarilla < roja ≤ 100. */
export function thresholdError(warn: number, crit: number): string | null {
  const ok = Number.isInteger(warn) && Number.isInteger(crit) && warn >= 1 && warn < crit && crit <= 100
  return ok ? null : THRESHOLD_ERROR
}
