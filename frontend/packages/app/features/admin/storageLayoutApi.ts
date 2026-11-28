// ---- Spec 026: diseño de áreas de almacenamiento (contracts/api.md §1–§5).
// Mismo patrón que `treatmentExecutionsApi.ts`: `apiFetch` compartido (RN-181:
// cookie de sesión + ciclo CSRF). 404 idéntico fuera del alcance (R5) ->
// `NotFoundError`; 409 `AREA_CHANGED` -> `ConflictError`; 422 con `code`
// (`INVALID_GEOMETRY`, `SPACE_HAS_STOCK`, `INVALID_THRESHOLDS`,
// `FLOOR_HAS_AREAS`, `FLOOR_LIMIT`, `AREA_LIMIT`) -> `ApiValidationError`;
// 429 del limitador de escrituras -> `RateLimitError`; 409 `AREA_CHANGED` y
// `FLOOR_CHANGED` (+ `current_version`) -> `ConflictError`. Ver
// "Detalles de la implementación" en contracts/api.md.
import { ApiValidationError, ConflictError, apiFetch } from '../../lib/api-client'
import type {
  CreateStorageAreaParams,
  StorageArea,
  StorageFloor,
  StorageLayout,
  StorageRejection,
  UpdateStorageAreaParams,
  UpdateStorageFloorParams,
} from './storageLayoutTypes'

const BASE = '/api/admin'

const id = (value: number | string) => encodeURIComponent(String(value))

/** Decimales del servidor (`"20000.000"`) a número; `fallback` si no es válido. */
export function toNumberOr(value: unknown, fallback: number): number {
  if (value === null || value === undefined || value === '') return fallback
  const parsed = typeof value === 'number' ? value : Number(value)
  return Number.isFinite(parsed) ? parsed : fallback
}

function withAreas(floor: StorageFloor): StorageFloor {
  return { ...floor, areas: floor.areas ?? [] }
}

// §1 (FR-001, FR-012).
export async function getStorageLayout(branchId: number | string): Promise<StorageLayout> {
  const body = await apiFetch<{ data: StorageLayout }>(`${BASE}/branches/${id(branchId)}/storage-layout`)
  return body.data
}

// §2.
export async function createStorageFloor(branchId: number | string, params: { name: string }): Promise<StorageFloor> {
  const body = await apiFetch<{ data: StorageFloor }>(`${BASE}/branches/${id(branchId)}/storage-floors`, {
    method: 'POST',
    body: JSON.stringify({ name: params.name }),
  })
  return withAreas(body.data)
}

// §2 (FR-010): con control de versión.
export async function updateStorageFloor(floorId: number, params: UpdateStorageFloorParams): Promise<StorageFloor> {
  const body = await apiFetch<{ data: StorageFloor }>(`${BASE}/storage-floors/${id(floorId)}`, {
    method: 'PUT',
    body: JSON.stringify({ name: params.name, sort_order: params.sort_order, expected_version: params.expected_version }),
  })
  return withAreas(body.data)
}

/** Los DELETE devuelven 204 y llevan siempre `expected_version` (revisión de seguridad; 409 si no coincide). */
function deleteOptions(expectedVersion: number): RequestInit {
  return { method: 'DELETE', body: JSON.stringify({ expected_version: expectedVersion }) }
}

// §2: 422 `SPACE_HAS_STOCK` (antes) o `FLOOR_HAS_AREAS`.
export async function deleteStorageFloor(floorId: number, expectedVersion: number): Promise<void> {
  await apiFetch<unknown>(`${BASE}/storage-floors/${id(floorId)}`, deleteOptions(expectedVersion))
}

// §3 (FR-002, FR-004): 201 con el área y su único espacio.
export async function createStorageArea(floorId: number, params: CreateStorageAreaParams): Promise<StorageArea> {
  const body = await apiFetch<{ data: StorageArea }>(`${BASE}/storage-floors/${id(floorId)}/areas`, {
    method: 'POST',
    body: JSON.stringify(params),
  })
  return body.data
}

// §4 (FR-003, FR-009, FR-010): documento completo; devuelve los `space_id` definitivos.
export async function updateStorageArea(areaId: number, params: UpdateStorageAreaParams): Promise<StorageArea> {
  const body = await apiFetch<{ data: StorageArea }>(`${BASE}/storage-areas/${id(areaId)}`, {
    method: 'PUT',
    body: JSON.stringify(params),
  })
  return body.data
}

// §5: 422 `SPACE_HAS_STOCK`.
export async function deleteStorageArea(areaId: number, expectedVersion: number): Promise<void> {
  await apiFetch<unknown>(`${BASE}/storage-areas/${id(areaId)}`, deleteOptions(expectedVersion))
}

/** 409/422 con `code` -> forma única para la pantalla; `null` si no trae código. */
export function storageRejectionOf(error: unknown): StorageRejection | null {
  if (error instanceof ApiValidationError) {
    const code = error.body?.code
    if (typeof code !== 'string' || code === '') return null
    const fieldErrors: Record<string, string> = {}
    for (const [field, messages] of Object.entries(error.errors)) {
      if (messages?.[0]) fieldErrors[field] = messages[0]
    }
    const spaceIds = error.body?.space_ids
    return {
      status: 422,
      code,
      message: Object.values(fieldErrors)[0] ?? error.message,
      ...(Array.isArray(spaceIds) ? { space_ids: spaceIds.filter((value): value is number => typeof value === 'number') } : {}),
      ...(Object.keys(fieldErrors).length > 0 ? { field_errors: fieldErrors } : {}),
    }
  }
  if (error instanceof ConflictError) {
    const code = error.code
    if (!code) return null
    const current = error.body?.current_version
    return { status: 409, code, message: error.message, ...(typeof current === 'number' ? { current_version: current } : {}) }
  }
  return null
}
