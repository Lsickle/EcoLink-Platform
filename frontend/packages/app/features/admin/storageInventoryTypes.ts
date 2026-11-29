// ---- Spec 027: inventario de almacenamiento por sede (contracts/api.md §1–§3
// y "Detalles de la implementación (backend, T001–T016)"). Formas espejo del
// contrato real; cantidades como string con 3 decimales.
import type { CapacityUnit, StorageFloor } from './storageLayoutTypes'
import type { TreatmentLotFields, TreatmentRef } from './treatmentExecutionsTypes'

/** FR-006: verde por debajo del umbral amarillo, amarillo desde él, rojo desde el rojo. */
export type StorageLevel = 'GREEN' | 'YELLOW' | 'RED'

/**
 * Residuo recibido de la spec 028 (agrupado o por residuo): los campos de
 * `TreatmentExecutionResource::lotFields` + `uuid` (alias de `lot_uuid`) y su
 * tratamiento del catálogo.
 */
export type StorageLot = TreatmentLotFields & {
  uuid: string
  treatment: TreatmentRef
  /**
   * Clarification 25: lo ubicado de más cuando una conciliación bajó el tope
   * (el operador lo ajusta con una merma). `"0.000"` si no hay.
   */
  over_placed_kg?: string | null
}

/** §1: ocupación de un espacio en el mapa. */
export interface InventorySpace {
  id: number
  name: string
  capacity_unit: CapacityUnit
  max_capacity: string
  warn_pct: number
  crit_pct: number
  used: string
  /** Con 2 decimales. */
  percent: string
  level: StorageLevel
  lots_count: number
}

export interface StorageInventoryMap {
  branch: { id: number; name: string; is_active?: boolean }
  /** Diseño de la spec 026 (geometría de solo lectura). */
  floors: StorageFloor[]
  spaces: InventorySpace[]
  /** `operate` = ingresar, trasladar y sacar; `manage` = puede diseñar (invitar a diseñar si no hay áreas). */
  permissions: { operate: boolean; manage: boolean }
}

export type NamedRef = { id: number; name: string }

/** Una estancia: un residuo recibido en un espacio. */
export interface StoragePlacementItem {
  placement_uuid: string
  lot: StorageLot
  quantity_kg: string
  /** Solo en espacios en litros. */
  quantity_l: string | null
  first_placed_at: string | null
  first_placed_by: { name: string | null } | null
  /**
   * Clarification 23: sedes activas del gestor con el tratamiento habilitado
   * (para "Tratar" desde una sede inactiva). Llega en el contenido, la búsqueda
   * y las respuestas de ubicar, trasladar y sacar.
   */
  eligible_branches?: TreatmentRef[]
}

export interface SpaceContents {
  space: Omit<InventorySpace, 'lots_count'> & { area: NamedRef; floor: NamedRef; lots_count?: number }
  used: string
  /** En la unidad del espacio. */
  free: string
  items: StoragePlacementItem[]
}

/** FR-017: lo que un residuo recibido tiene fuera del almacenamiento. En Por residuo, lo pendiente es del grupo. */
export interface UnplacedRow {
  lot: StorageLot
  treatment: TreatmentRef
  received_at: string | null
  unplaced_kg: string
}

export interface SearchPlacement {
  placement_uuid: string
  /** Clarification 23 (ver `StoragePlacementItem.eligible_branches`). */
  eligible_branches?: TreatmentRef[]
  space: NamedRef
  area: NamedRef
  floor: NamedRef
  quantity_kg: string
  quantity_l: string | null
}

/** FR-018: residuos de la sede, almacenados o por ubicar. */
export interface SearchResult {
  lot: StorageLot
  unplaced_kg: string
  placements: SearchPlacement[]
}

export interface PlaceParams {
  lot_uuid: string
  space_id: number
  quantity_kg: number
  /** Obligatorio si el espacio es en litros (422 `LITERS_REQUIRED`). */
  quantity_l?: number
}

export type PlaceResult = StoragePlacementItem & { space: NamedRef & { capacity_unit: CapacityUnit }; unplaced_kg: string }

export interface TransferParams {
  to_space_id: number
  quantity_kg: number
  /** Litros que salen de un origen en litros. */
  quantity_l_out?: number
  /** Litros que entran a un destino en litros. */
  quantity_l_in?: number
}

export interface TransferResult {
  from: StoragePlacementItem
  to: StoragePlacementItem
}

export type WithdrawType = 'DELIVERY' | 'SHRINKAGE'

export interface WithdrawParams {
  type: WithdrawType
  quantity_kg: number
  quantity_l?: number
  /** DELIVERY: destino (≤ 200) y referencia (≤ 100). */
  destination?: string
  reference?: string
  /** SHRINKAGE: justificación (≤ 1000). */
  reason?: string
}

/** `execution_uuid` (en proceso, misma sede y tratamiento) **o** `new` (excluyentes). */
export type TreatParams = { quantity_kg: number; quantity_l?: number } & (
  | { execution_uuid: string; new?: never }
  | { new: { branch_id?: number; treatment_id: number; started_on?: string }; execution_uuid?: never }
)

export interface TreatResult {
  execution_uuid: string
  execution_code: string
}

export type StorageMovementType = 'PLACE' | 'TRANSFER' | 'TREATMENT' | 'RETURN' | 'DELIVERY' | 'SHRINKAGE'

export const STORAGE_MOVEMENT_LABEL: Record<StorageMovementType, string> = {
  PLACE: 'Ingreso',
  TRANSFER: 'Traslado',
  TREATMENT: 'Salida a tratamiento',
  RETURN: 'Regreso de tratamiento',
  DELIVERY: 'Entrega a otro gestor',
  SHRINKAGE: 'Merma o ajuste',
}

export interface StorageBalance {
  space_id: number
  unit: CapacityUnit
  before: string
  after: string
}

/** FR-019: una fila del libro (solo inserción). */
export interface StorageMovement {
  uuid: string
  type: StorageMovementType
  created_at: string
  user: { name: string | null } | null
  lot: StorageLot
  quantity_kg: string
  quantity_l_out: string | null
  quantity_l_in: string | null
  /** En un RETURN, `to` null = volvió a Por ubicar. */
  from: NamedRef | null
  to: NamedRef | null
  execution: { uuid: string; code: string } | null
  destination: string | null
  reference: string | null
  reason: string | null
  balances: { from?: StorageBalance; to?: StorageBalance } | null
}

export interface StorageMovementPage {
  data: StorageMovement[]
  meta: { current_page: number; last_page: number; per_page: number; total: number }
}

/** Rechazos con su extra (contracts "Detalles", §2–§3). */
export interface StorageInventoryRejection {
  status: 409 | 422
  code: string
  message: string
  /** `CAPACITY_EXCEEDED`: cupo en la unidad del espacio. */
  free?: string
  unit?: CapacityUnit
  /** `UNPLACED_EXCEEDED`. */
  unplaced_kg?: string
  excess_kg?: string
  /** `QUANTITY_EXCEEDS_STORED`. */
  stored_kg?: string
  stored_l?: string
  /** Tratamientos: `QUANTITY_EXCEEDS_BALANCE`, `STORAGE_SOURCES_EXCEEDED`. */
  available_kg?: string
  lot_uuid?: string
  increase_kg?: string
  field_errors?: Record<string, string>
}

/** Spec 027 (contracts §3): una fuente de almacenamiento al crear o editar un tratamiento. */
export interface TreatmentStorageSource {
  placement_uuid: string
  quantity_kg: number
  quantity_l?: number
}

/** §3: lo que regresó al anular, quitar o bajar (junto a `data`). */
export interface TreatmentStorageReturn {
  space: NamedRef
  quantity_kg: string
  quantity_l: string | null
  /** No cabía en el espacio: quedó en Por ubicar. */
  to_unplaced: boolean
}

/** §3 `STORAGE_SOURCES_REQUIRED`: ubicaciones de un residuo almacenado. */
export interface StorageSourcesRequired {
  lot_uuid: string
  placements: Array<{ placement_uuid: string; space: NamedRef; quantity_kg: string; quantity_l: string | null }>
}

/** `GET received-lots/{uuid}/storage-placements`: estancias con cantidad de un residuo recibido. */
export type LotStoragePlacement = SearchPlacement
