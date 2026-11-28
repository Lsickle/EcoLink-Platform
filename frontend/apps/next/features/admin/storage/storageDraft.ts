// Spec 026 (research R2, contracts §4): conversión entre el área del contrato y
// el borrador que edita el lienzo en memoria. Es el ÚNICO lugar que conoce la
// forma del contrato. Convenciones (iguales a las del backend y el prototipo):
// RECT `x`/`y` esquina superior izquierda, `length` eje X, `width` eje Y;
// ELLIPSE `x`/`y` centro (`x >= radius_x`, `y >= radius_y`); POLYGON `x`/`y`
// origen de `points` relativos.
import { toNumberOr } from 'app/features/admin/storageLayoutApi'
import type { StorageArea, StorageLayoutNode, StorageSpace, StorageSpacePayload, UpdateStorageAreaParams } from 'app/features/admin/storageLayoutTypes'
import { layoutLeaves, leavesOf, type AreaDraft, type DraftLeaf, type DraftNode } from './storageGeometry'

let tmpCounter = 0

/** Clave de un espacio nuevo (`"tmp-1"`), única en la sesión. */
export function nextTmpKey(): string {
  tmpCounter += 1
  return `tmp-${tmpCounter}`
}

export function leafFromSpace(space: StorageSpace): DraftLeaf {
  const stored = toNumberOr(space.stored_quantity, 0)
  return {
    type: 'leaf',
    uid: `s-${space.id}`,
    spaceId: space.id,
    name: space.name,
    heightM: toNumberOr(space.height_m, 1),
    capacity: toNumberOr(space.max_capacity, 0),
    unit: space.capacity_unit,
    warnPct: toNumberOr(space.warn_pct, 70),
    critPct: toNumberOr(space.crit_pct, 90),
    hasStock: Boolean(space.has_stock) || stored > 0,
    stored,
  }
}

function placeholderLeaf(uid: string, spaceId: number | null): DraftLeaf {
  return { type: 'leaf', uid, spaceId, name: 'Espacio', heightM: 1, capacity: 0, unit: 'KG', warnPct: 70, critPct: 90, hasStock: false, stored: 0 }
}

function nodeFromLayout(node: StorageLayoutNode, spaces: Map<number, StorageSpace>): DraftNode {
  if ('dir' in node) {
    return { type: 'split', dir: node.dir, at: node.at, a: nodeFromLayout(node.a, spaces), b: nodeFromLayout(node.b, spaces) }
  }
  if ('space_id' in node) {
    const space = spaces.get(node.space_id)
    return space ? leafFromSpace(space) : placeholderLeaf(`s-${node.space_id}`, node.space_id)
  }
  return placeholderLeaf(node.key, null)
}

/** Área del servidor -> borrador. */
export function draftFromServer(area: StorageArea, floorId: number): AreaDraft {
  const spaces = new Map(area.spaces.map((space) => [space.id, space]))
  const first = area.spaces[0]
  const single: DraftNode = first ? leafFromSpace(first) : placeholderLeaf(`area-${area.id}`, null)
  const rx = toNumberOr(area.radius_x, 1)
  const ry = toNumberOr(area.radius_y, 1)
  return {
    id: area.id,
    floorId,
    name: area.name,
    shape: area.shape,
    x: area.x,
    y: area.y,
    length: toNumberOr(area.length, 1),
    width: toNumberOr(area.width, 1),
    rx,
    ry,
    points: area.points ?? [],
    root: area.shape === 'RECT' && area.layout ? nodeFromLayout(area.layout, spaces) : single,
    version: area.version,
    dirty: false,
  }
}

function layoutFromNode(node: DraftNode): StorageLayoutNode {
  if (node.type === 'split') return { dir: node.dir, at: node.at, a: layoutFromNode(node.a), b: layoutFromNode(node.b) }
  return node.spaceId !== null ? { space_id: node.spaceId } : { key: node.uid }
}

function spacePayload(leaf: DraftLeaf): StorageSpacePayload {
  return {
    id: leaf.spaceId,
    key: leaf.spaceId === null ? leaf.uid : null,
    name: leaf.name,
    height_m: leaf.heightM,
    max_capacity: leaf.capacity,
    capacity_unit: leaf.unit,
    warn_pct: leaf.warnPct,
    crit_pct: leaf.critPct,
  }
}

/** Borrador -> documento del PUT (§4), con `expected_version` (FR-010). */
export function areaPayload(draft: AreaDraft): UpdateStorageAreaParams {
  const rect = draft.shape === 'RECT'
  const ellipse = draft.shape === 'ELLIPSE'
  return {
    expected_version: draft.version,
    name: draft.name,
    x: draft.x,
    y: draft.y,
    length: rect ? draft.length : null,
    width: rect ? draft.width : null,
    radius_x: ellipse ? draft.rx : null,
    radius_y: ellipse ? draft.ry : null,
    points: draft.shape === 'POLYGON' ? draft.points : null,
    layout: rect ? layoutFromNode(draft.root) : null,
    spaces: leavesOf(draft.root).map(spacePayload),
  }
}

/** Tras guardar, el espacio `tmp-N` seleccionado pasa a `s-<id>`: misma posición en el árbol. */
export function remapLeafUid(before: DraftNode, after: DraftNode, uid: string): string | null {
  const zero = { x: 0, y: 0, w: 0, h: 0 }
  const path = layoutLeaves(before, zero).find((cell) => cell.leaf.uid === uid)?.path
  if (path === undefined) return null
  return layoutLeaves(after, zero).find((cell) => cell.path === path)?.leaf.uid ?? null
}
