// ---- Spec 026: diseño de áreas de almacenamiento por sede (contracts/api.md,
// data-model.md, research R1–R2). Tipos del contrato, sin JSX.

export type StorageShape = 'RECT' | 'POLYGON' | 'ELLIPSE'
export type CapacityUnit = 'KG' | 'L'
export type DividerDir = 'V' | 'H'
export type StoragePoint = [number, number]

/**
 * `layout` de un área RECT (data-model): hoja con `space_id` (espacio existente)
 * o `key` (espacio nuevo, `"tmp-1"`), o corte `V`/`H` con posición absoluta en m
 * desde la esquina del área.
 */
export type StorageLayoutNode =
  | { space_id: number }
  | { key: string }
  | { dir: DividerDir; at: number; a: StorageLayoutNode; b: StorageLayoutNode }

/** Espacio = fila `branch_locations` con `location_type = STORAGE` (R1). */
export interface StorageSpace {
  id: number
  name: string
  height_m: number
  /** numeric(14,3): puede llegar como texto (`"20000.000"`). */
  max_capacity: number | string
  capacity_unit: CapacityUnit
  warn_pct: number
  crit_pct: number
  area_m2?: number | string | null
  volume_m3?: number | string | null
  /** Spec 027 (FR-009): con residuos no se rediseña. */
  has_stock: boolean
  /** Cantidad almacenada en la unidad del espacio (`"0.000"`); la capacidad no puede quedar por debajo. */
  stored_quantity?: number | string | null
}

/**
 * `x`/`y` en metros enteros ≥ 0: RECT esquina superior izquierda (`length` eje X,
 * `width` eje Y); ELLIPSE centro (`x >= radius_x`, `y >= radius_y`); POLYGON
 * origen de `points` (relativos).
 */
export interface StorageArea {
  id: number
  name: string
  shape: StorageShape
  x: number
  y: number
  width: number | null
  length: number | null
  radius_x: number | null
  radius_y: number | null
  points: StoragePoint[] | null
  layout: StorageLayoutNode | null
  version: number
  spaces: StorageSpace[]
}

export interface StorageFloor {
  id: number
  name: string
  sort_order: number
  version: number
  areas: StorageArea[]
}

export interface StorageLayout {
  /** Sede inactiva: `permissions.manage = false` y toda escritura -> 403. */
  branch: { id: number; name: string; is_active?: boolean }
  floors: StorageFloor[]
  permissions: { manage: boolean }
}

export interface StorageCapacityFields {
  height_m: number
  max_capacity: number
  capacity_unit: CapacityUnit
  warn_pct: number
  crit_pct: number
}

/** §3: cada forma manda solo sus medidas. */
export type CreateStorageAreaParams = StorageCapacityFields & { name: string; x: number; y: number } & (
    | { shape: 'RECT'; length: number; width: number }
    | { shape: 'ELLIPSE'; radius_x: number; radius_y: number }
    | { shape: 'POLYGON'; points: StoragePoint[] }
  )

export interface StorageSpacePayload extends StorageCapacityFields {
  id: number | null
  key: string | null
  name: string
}

/** §4: el área completa como documento. */
export interface UpdateStorageAreaParams {
  expected_version: number
  name: string
  x: number
  y: number
  width: number | null
  length: number | null
  radius_x: number | null
  radius_y: number | null
  points: StoragePoint[] | null
  layout: StorageLayoutNode | null
  spaces: StorageSpacePayload[]
}

export interface UpdateStorageFloorParams {
  name: string
  sort_order: number
  expected_version: number
}

/** 409/422 con `code` (`AREA_CHANGED`, `FLOOR_CHANGED`, `INVALID_GEOMETRY`, `SPACE_HAS_STOCK`, `INVALID_THRESHOLDS`, `FLOOR_HAS_AREAS`). */
export interface StorageRejection {
  status: 409 | 422
  code: string
  message: string
  current_version?: number
  space_ids?: number[]
  field_errors?: Record<string, string>
}
