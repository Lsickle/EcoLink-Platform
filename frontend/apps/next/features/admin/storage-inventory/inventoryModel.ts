// Spec 027 (T018): índice de espacios del mapa (piso, área y ocupación) y
// borradores de geometría de la 026 para dibujar el plano en solo lectura.
import type { InventorySpace, StorageInventoryMap } from 'app/features/admin/storageInventoryTypes'
import { draftFromServer } from '../storage/storageDraft'
import { leavesOf, type AreaDraft } from '../storage/storageGeometry'
import { formatQty, num, unitText } from './inventoryFormat'

export interface SpaceInfo {
  space: InventorySpace
  floorId: number
  floorName: string
  areaName: string
}

export function sortedFloors(map: StorageInventoryMap) {
  return [...map.floors].sort((p, q) => p.sort_order - q.sort_order || p.id - q.id)
}

export function inventoryDrafts(map: StorageInventoryMap): AreaDraft[] {
  return sortedFloors(map).flatMap((floor) => floor.areas.map((area) => draftFromServer(area, floor.id)))
}

/** Espacios en el orden del plano: piso, área y hoja. */
export function buildSpaceIndex(map: StorageInventoryMap, drafts: AreaDraft[]): SpaceInfo[] {
  const byId = new Map(map.spaces.map((space) => [space.id, space]))
  const floorNames = new Map(map.floors.map((floor) => [floor.id, floor.name]))
  const out: SpaceInfo[] = []
  for (const area of drafts) {
    for (const leaf of leavesOf(area.root)) {
      const space = leaf.spaceId !== null ? byId.get(leaf.spaceId) : undefined
      if (space) out.push({ space, floorId: area.floorId, floorName: floorNames.get(area.floorId) ?? '', areaName: area.name })
    }
  }
  return out
}

/** Cupo en la unidad del espacio. */
export function freeOf(space: Pick<InventorySpace, 'max_capacity' | 'used'>): number {
  return Math.max(0, num(space.max_capacity) - num(space.used))
}

export function spaceOptionLabel(info: SpaceInfo): string {
  return `${info.floorName} · ${info.areaName} · ${info.space.name} (libre ${formatQty(freeOf(info.space))} ${unitText(info.space.capacity_unit)})`
}
