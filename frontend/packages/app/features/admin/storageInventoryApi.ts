// ---- Spec 027: inventario de almacenamiento (contracts/api.md §1–§2 y
// "Detalles de la implementación"). Mismo patrón que `storageLayoutApi.ts`:
// `apiFetch` compartido (RN-181: cookie de sesión + ciclo CSRF).
//
// Errores: 404 idéntico fuera de alcance -> `NotFoundError`; 403 (sin
// `storage_inventory.operate`, staff) -> `ForbiddenError`; 422 con `code`
// (`CAPACITY_EXCEEDED` con `free`/`unit`, `UNPLACED_EXCEEDED` con
// `unplaced_kg`, `QUANTITY_EXCEEDS_STORED` con `stored_kg`/`stored_l`,
// `LITERS_REQUIRED`, `SAME_SPACE`, `WRONG_BRANCH`, `DESTINATION_REQUIRED`,
// `REASON_REQUIRED` y los de Tratamientos) -> `ApiValidationError`; 409
// `EXECUTION_CHANGED` -> `ConflictError`; 429 del limitador -> `RateLimitError`.
import { ApiValidationError, ConflictError, apiFetch } from '../../lib/api-client'
import type {
  LotStoragePlacement,
  PlaceParams,
  PlaceResult,
  SearchResult,
  SpaceContents,
  StorageInventoryMap,
  StorageInventoryRejection,
  StorageMovementPage,
  TransferParams,
  TransferResult,
  TreatParams,
  TreatResult,
  UnplacedRow,
  WithdrawParams,
} from './storageInventoryTypes'

const BASE = '/api/admin'
const id = (value: number | string) => encodeURIComponent(String(value))

function post<T>(path: string, payload: unknown): Promise<{ data: T }> {
  return apiFetch<{ data: T }>(path, { method: 'POST', body: JSON.stringify(payload) })
}

const withPage = (path: string, page?: number) => (page && page > 1 ? `${path}?page=${page}` : path)

// §1 (FR-016).
export async function getStorageInventory(branchId: number | string): Promise<StorageInventoryMap> {
  return (await apiFetch<{ data: StorageInventoryMap }>(`${BASE}/branches/${id(branchId)}/storage-inventory`)).data
}

// §1.
export async function getSpaceContents(spaceId: number): Promise<SpaceContents> {
  return (await apiFetch<{ data: SpaceContents }>(`${BASE}/storage-spaces/${id(spaceId)}/contents`)).data
}

// §1 (FR-017).
export async function listUnplaced(branchId: number | string): Promise<UnplacedRow[]> {
  return (await apiFetch<{ data: UnplacedRow[] }>(`${BASE}/branches/${id(branchId)}/storage-inventory/unplaced`)).data
}

// §1 (FR-018): 2–100 caracteres.
export async function searchStorageInventory(branchId: number | string, q: string): Promise<SearchResult[]> {
  const query = new URLSearchParams({ q: q.trim() })
  return (await apiFetch<{ data: SearchResult[] }>(`${BASE}/branches/${id(branchId)}/storage-inventory/search?${query}`)).data
}

// §2 (FR-002–FR-005): 201 con la estancia y lo que le queda por ubicar al residuo.
export async function placeLot(params: PlaceParams): Promise<PlaceResult> {
  return (await post<PlaceResult>(`${BASE}/storage-placements`, params)).data
}

// §2 (FR-009).
export async function transferPlacement(placementUuid: string, params: TransferParams): Promise<TransferResult> {
  return (await post<TransferResult>(`${BASE}/storage-placements/${id(placementUuid)}/transfer`, params)).data
}

// §2 (FR-012).
export async function withdrawPlacement(placementUuid: string, params: WithdrawParams): Promise<unknown> {
  return (await post<unknown>(`${BASE}/storage-placements/${id(placementUuid)}/withdraw`, params)).data
}

// §2 (FR-010): tratamiento nuevo o en proceso de la misma sede.
export async function treatPlacement(placementUuid: string, params: TreatParams): Promise<TreatResult> {
  return (await post<TreatResult>(`${BASE}/storage-placements/${id(placementUuid)}/treat`, params)).data
}

// FR-011: ubicaciones vigentes de un residuo recibido (precarga "¿De qué espacio sale?").
export async function listLotStoragePlacements(lotUuid: string): Promise<LotStoragePlacement[]> {
  return (await apiFetch<{ data: LotStoragePlacement[] }>(`${BASE}/received-lots/${id(lotUuid)}/storage-placements`)).data
}

// §2 (FR-019): historiales paginados, más reciente primero.
export async function listSpaceMovements(spaceId: number, page?: number): Promise<StorageMovementPage> {
  return apiFetch<StorageMovementPage>(withPage(`${BASE}/storage-spaces/${id(spaceId)}/movements`, page))
}

export async function listPlacementMovements(placementUuid: string, page?: number): Promise<StorageMovementPage> {
  return apiFetch<StorageMovementPage>(withPage(`${BASE}/storage-placements/${id(placementUuid)}/movements`, page))
}

export async function listLotStorageMovements(lotUuid: string, page?: number): Promise<StorageMovementPage> {
  return apiFetch<StorageMovementPage>(withPage(`${BASE}/received-lots/${id(lotUuid)}/storage-movements`, page))
}

const EXTRA_STRINGS = ['free', 'unplaced_kg', 'excess_kg', 'stored_kg', 'stored_l', 'available_kg', 'lot_uuid', 'increase_kg'] as const

/** 409/422 con `code` -> forma única con su extra; `null` si no trae código. */
export function storageInventoryRejectionOf(error: unknown): StorageInventoryRejection | null {
  if (error instanceof ApiValidationError) {
    const body = error.body ?? {}
    const code = body.code
    if (typeof code !== 'string' || code === '') return null
    const fieldErrors: Record<string, string> = {}
    for (const [field, messages] of Object.entries(error.errors)) {
      if (messages?.[0]) fieldErrors[field] = messages[0]
    }
    const rejection: StorageInventoryRejection = { status: 422, code, message: Object.values(fieldErrors)[0] ?? error.message }
    for (const key of EXTRA_STRINGS) {
      const value = body[key]
      if (typeof value === 'string' || typeof value === 'number') rejection[key] = String(value)
    }
    if (body.unit === 'KG' || body.unit === 'L') rejection.unit = body.unit
    if (Object.keys(fieldErrors).length > 0) rejection.field_errors = fieldErrors
    return rejection
  }
  if (error instanceof ConflictError && error.code) return { status: 409, code: error.code, message: error.message }
  return null
}
