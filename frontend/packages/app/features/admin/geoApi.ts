// ---- Spec 012b: ubicación de sedes, km, "Sugerir orden", pendientes en el
// mapa y lote de sugerencias (contracts/api.md, backend real). Se reexporta
// desde `api.ts`, así los componentes siguen importando de
// `app/features/admin/api`.
//
// Errores (api-client.ts): 422 -> `ApiValidationError` (con `body`), 409 ->
// `ConflictError` (con `body`/`code`), 503 con `code` -> `GeoServiceError`,
// 429 -> `RateLimitError`.
import { ApiValidationError, apiFetch } from '../../lib/api-client'
import type {
  BranchGeolocation,
  BranchGeolocationBatch,
  BranchGeolocationSuggestion,
  BranchLocationReviewPage,
  CollectionRouteKmStatus,
  CollectionRoutePendingMap,
  GeocodingSearchResult,
  GeoLocationStatus,
  GeoLocationWarning,
  SuggestOrderProposal,
} from './geoTypes'
import type { CollectionRouteDetail } from './collectionRouteTypes'

function query(params: Record<string, number | string | null | undefined>, arrays: Record<string, Array<number | string> | undefined> = {}): string {
  const search = new URLSearchParams()
  for (const [key, value] of Object.entries(params)) {
    if (value !== undefined && value !== null && value !== '') search.set(key, String(value))
  }
  for (const [key, values] of Object.entries(arrays)) {
    for (const value of values ?? []) search.append(`${key}[]`, String(value))
  }
  const qs = search.toString()
  return qs ? `?${qs}` : ''
}

function post<T>(path: string, body: Record<string, unknown> = {}): Promise<T> {
  return apiFetch(path, { method: 'POST', body: JSON.stringify(body) })
}

// ---- Ubicación de la sede (US1) -------------------------------------------

export async function fetchBranchGeolocation(branchId: number | string): Promise<{ data: BranchGeolocation }> {
  return apiFetch(`/api/admin/branches/${branchId}/location`)
}

// Sugerencia para la dirección GUARDADA. Solo con botón, nunca al escribir
// (política de Nominatim, research R3).
export async function suggestBranchGeolocation(
  branchId: number | string,
  params: { expectedLocationVersion: number }
): Promise<{ data: BranchGeolocationSuggestion }> {
  return post(`/api/admin/branches/${branchId}/location/suggest`, { expected_location_version: params.expectedLocationVersion })
}

// Única vía hacia CONFIRMED (SC-006). 422 con `location.warnings` (FR-007)
// si no se reconocen las advertencias: `locationWarningsOf(error)`.
export async function confirmBranchGeolocation(
  branchId: number | string,
  params: { expectedLocationVersion: number; latitude: number; longitude: number; acknowledgeWarnings?: boolean }
): Promise<{ data: BranchGeolocation }> {
  return post(`/api/admin/branches/${branchId}/location/confirm`, {
    expected_location_version: params.expectedLocationVersion,
    latitude: params.latitude,
    longitude: params.longitude,
    acknowledge_warnings: params.acknowledgeWarnings ?? false,
  })
}

// Formulario de CREAR sede (todavía no hay sede). Al buscador solo van
// dirección, municipio y departamento (FR-025).
export async function searchGeocoding(params: {
  address: string
  municipalityId: number
  departmentId?: number | null
}): Promise<{ data: GeocodingSearchResult }> {
  return post('/api/admin/geocoding/search', {
    address: params.address,
    municipality_id: params.municipalityId,
    ...(params.departmentId ? { department_id: params.departmentId } : {}),
  })
}

/** FR-007: advertencias del 422 de `confirm` / `POST /branches` (`location.warnings`). */
export function locationWarningsOf(error: unknown): GeoLocationWarning[] {
  if (!(error instanceof ApiValidationError)) return []
  const location = error.body?.location as { warnings?: GeoLocationWarning[] } | undefined
  return Array.isArray(location?.warnings) ? location.warnings : []
}

// ---- Sedes por confirmar y lote (US6) ---------------------------------------

export async function fetchBranchLocationReview(
  params: {
    scope?: 'own' | 'schedulable'
    organizationId?: number | string | null
    status?: GeoLocationStatus[]
    departmentId?: number | string
    municipalityId?: number | string
    search?: string
    page?: number
    perPage?: number
  } = {}
): Promise<BranchLocationReviewPage> {
  return apiFetch(
    `/api/admin/branches/location-review${query(
      {
        scope: params.scope,
        organization_id: params.organizationId,
        department_id: params.departmentId,
        municipality_id: params.municipalityId,
        search: params.search,
        page: params.page,
        per_page: params.perPage,
      },
      { status: params.status }
    )}`
  )
}

export async function createBranchGeolocationBatch(params: {
  organizationId?: number | null
  includeNotFound?: boolean
}): Promise<{ data: BranchGeolocationBatch }> {
  return post('/api/admin/branches/location-suggestions/batches', {
    ...(params.organizationId !== undefined ? { organization_id: params.organizationId } : {}),
    ...(params.includeNotFound !== undefined ? { include_not_found: params.includeNotFound } : {}),
  })
}

// Hallazgo web 2026-11-10: lote activo (QUEUED, RUNNING o PAUSED_RATE_LIMITED)
// del alcance del actor, para retomar el polling al recargar. Staff sin
// `organizationId` = el lote global; ADMINISTRADOR, siempre su organización.
export async function fetchActiveBranchGeolocationBatch(
  params: { organizationId?: number | null } = {}
): Promise<{ data: BranchGeolocationBatch | null }> {
  return apiFetch(`/api/admin/branches/location-suggestions/batches/active${query({ organization_id: params.organizationId })}`)
}

export async function fetchBranchGeolocationBatch(batchId: number | string): Promise<{ data: BranchGeolocationBatch }> {
  return apiFetch(`/api/admin/branches/location-suggestions/batches/${batchId}`)
}

export async function cancelBranchGeolocationBatch(batchId: number | string): Promise<{ data: BranchGeolocationBatch }> {
  return post(`/api/admin/branches/location-suggestions/batches/${batchId}/cancel`)
}

// ---- Km reales (US2) ----------------------------------------------------------

// "Calcular km". Con `resetManual*` se pide recalcular tramos MANUAL (sube la
// versión). 202 = en cola; 200 = DONE/PARTIAL sin nada calculable.
export async function calculateCollectionRouteKm(
  routeId: number | string,
  params: { expectedVersion: number; resetManualStopIds?: number[]; resetManualReturnLeg?: boolean }
): Promise<{ collection_route: CollectionRouteDetail }> {
  return post(`/api/admin/collection-routes/${routeId}/km`, {
    expected_version: params.expectedVersion,
    ...(params.resetManualStopIds && params.resetManualStopIds.length > 0 ? { reset_manual_stop_ids: params.resetManualStopIds } : {}),
    ...(params.resetManualReturnLeg ? { reset_manual_return_leg: true } : {}),
  })
}

// Polling liviano del editor (research R4).
export async function fetchCollectionRouteKm(routeId: number | string): Promise<{ data: CollectionRouteKmStatus }> {
  return apiFetch(`/api/admin/collection-routes/${routeId}/km`)
}

// ---- "Sugerir orden" (US4) ---------------------------------------------------

// No guarda nada; trabaja sobre lo GUARDADO (409 si la versión no coincide).
export async function suggestCollectionRouteOrder(
  routeId: number | string,
  params: { expectedVersion: number; excludeMissingLocations?: boolean }
): Promise<{ proposal: SuggestOrderProposal }> {
  return post(`/api/admin/collection-routes/${routeId}/suggest-order`, {
    expected_version: params.expectedVersion,
    exclude_missing_locations: params.excludeMissingLocations ?? true,
  })
}

/**
 * US4-5/US4-6: causa del 422 de "Sugerir orden" (`{message, code, errors}`).
 * El mensaje (incluido el límite de recolecciones) lo arma el servidor; aquí
 * no se fija ningún número.
 */
export function suggestOrderRejectionOf(error: unknown): { code: string; message: string } | null {
  if (!(error instanceof ApiValidationError)) return null
  const code = typeof error.body?.code === 'string' ? error.body.code : null
  if (!code) return null
  const fieldMessage = Object.values(error.errors)[0]?.[0]
  return { code, message: (typeof error.body?.message === 'string' ? error.body.message : null) ?? fieldMessage ?? error.message }
}

// ---- Pendientes en el mapa (US5) ------------------------------------------

// Mismos filtros que `pending-items` (US5-3). `organizationId` solo para el
// personal de EcoLink. El Generador recibe 200 vacío.
export async function fetchCollectionRoutePendingMap(
  params: {
    departmentId?: number | string
    municipalityId?: number | string
    localityId?: number | string
    search?: string
    organizationId?: number | string
  } = {}
): Promise<{ data: CollectionRoutePendingMap }> {
  return apiFetch(
    `/api/admin/collection-routes/pending-items/map${query({
      department_id: params.departmentId,
      municipality_id: params.municipalityId,
      locality_id: params.localityId,
      search: params.search,
      organization_id: params.organizationId,
    })}`
  )
}
