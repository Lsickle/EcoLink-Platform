// ---- Spec 012b: mapa, ubicación de sedes, km reales y "Sugerir orden" -----
// Tipos tomados del backend REAL (`BranchGeolocationController`,
// `BranchGeolocationService::present()`, `GeocodingController`,
// `BranchGeolocationBatch::present()`, `CollectionRouteController::{km,
// suggestOrder, pendingItemsMap}`, `RouteOrderSuggester`), no solo del
// contrato (specs/012b-mapa-recorridos/contracts/api.md).

export type GeoLocationStatus = 'NONE' | 'PENDING' | 'CONFIRMED'

/** Objeto `location` estándar: lat/lng solo con `CONFIRMED` (FR-003). */
export type GeoLocation = { status: GeoLocationStatus; latitude: number | null; longitude: number | null }

export type GeoCoordinates = { latitude: number; longitude: number }

/** Códigos del 503 de servicios externos (research R8). */
export type GeoServiceCode =
  | 'GEOCODER_UNAVAILABLE'
  | 'GEOCODER_QUOTA_EXCEEDED'
  | 'GEOCODER_BUSY'
  | 'ROUTING_UNAVAILABLE'
  | 'ROUTING_QUOTA_EXCEEDED'
  | 'ROUTING_NOT_CONFIGURED'

export type GeoSuggestionStatus = 'FOUND' | 'NOT_FOUND' | 'FAILED'

/**
 * Hallazgo navegador 012b (F): precisión del punto encontrado por el buscador.
 * Opcional: el backend lo está agregando; si no viene, no se muestra aviso.
 */
export type GeoPrecision = 'ADDRESS' | 'STREET' | 'NEIGHBOURHOOD' | 'MUNICIPALITY'

export type GeoSuggested = {
  latitude: number | null
  longitude: number | null
  suggested_at: string | null
  status: GeoSuggestionStatus | string | null
  precision?: GeoPrecision | string | null
}

/** FR-007: advertencias antes de confirmar un punto. */
export type GeoLocationWarning = {
  code: 'OUTSIDE_COLOMBIA' | 'FAR_FROM_MUNICIPALITY' | 'MUNICIPALITY_DISTANCE_UNVERIFIED' | string
  message: string
  distance_km?: number
}

export type GeocodeCandidate = { latitude: number; longitude: number; label: string | null; precision?: GeoPrecision | string | null }

// GET /branches/{branch}/location (US1).
export type BranchGeolocation = {
  branch_id: number
  address: string | null
  municipality: { id: number; name: string } | null
  department: { id: number; name: string } | null
  location: GeoLocation
  /** P1: la ubicación anterior a un cambio de dirección, "no vigente". */
  is_previous_location: boolean
  suggested: GeoSuggested | null
  source: 'SUGGESTED' | 'MANUAL' | null
  confirmed: {
    at: string | null
    /** Solo para la dueña (minimización, Ley 1581). */
    by?: { id: number; name: string | null } | null
    /**
     * M1 (revisión de seguridad 2026-11-10): solo para la dueña, el staff o
     * la organización que confirmó. A las demás programadoras no llega la
     * clave: nunca asumir que existe.
     */
    organization?: { id: number; legal_name: string } | null
    by_owner: boolean
  } | null
  municipality_center: GeoCoordinates | null
  location_version: number
  can_confirm: boolean
  can_suggest: boolean
  blocked_reason: 'LOCATION_CONFIRMED_BY_OWNER' | string | null
  attribution: string | null
}

// POST /branches/{branch}/location/suggest.
export type BranchGeolocationSuggestion = {
  candidates: GeocodeCandidate[]
  location: GeoLocation
  suggested: GeoSuggested | null
  warnings: GeoLocationWarning[]
  location_version: number
  // `from_cache` ya no se envía (B4, revisión de seguridad 2026-11-10).
}

// POST /geocoding/search (formulario de crear sede).
export type GeocodingSearchResult = {
  candidates: GeocodeCandidate[]
  municipality_center: GeoCoordinates | null
  warnings: GeoLocationWarning[]
  attribution?: string | null
}

// GET /branches/location-review (US6-2).
export type BranchLocationReviewRow = {
  id: number
  name: string
  address: string | null
  municipality: { id: number; name: string } | null
  organization: { id: number; legal_name: string } | null
  location: GeoLocation
  suggested: GeoSuggested | null
  pending_requests_count: number
  can_confirm: boolean
  blocked_reason: string | null
  location_version: number
}

/**
 * Hallazgo web 2026-11-10: opciones de los filtros geográficos sobre TODAS las
 * sedes del alcance, sin paginar ni filtrar (LOGÍSTICA no tiene
 * `geography.read`).
 */
export type BranchLocationReviewFacets = {
  departments: Array<{ id: number; name: string }>
  municipalities: Array<{ id: number; name: string; department_id: number | null }>
}

export type BranchLocationReviewPage = {
  data: BranchLocationReviewRow[]
  meta: { current_page: number; last_page: number; total: number }
  counts: Record<GeoLocationStatus, number>
  facets?: BranchLocationReviewFacets
}

export type BranchGeolocationBatchStatus = 'QUEUED' | 'RUNNING' | 'PAUSED_RATE_LIMITED' | 'DONE' | 'FAILED' | 'CANCELLED'

export type BranchGeolocationBatch = {
  id: number
  status: BranchGeolocationBatchStatus
  organization_id: number | null
  include_not_found: boolean
  total: number
  processed: number
  found: number
  not_found: number
  failed: number
  cache_hits: number
  estimated_seconds_left: number
  message: string | null
  started_at: string | null
  finished_at: string | null
}

// ---- Km reales (US2) --------------------------------------------------------

export type KmSource = 'MANUAL' | 'CALCULATED'

export type KmCalculationStatus = 'IDLE' | 'PENDING' | 'DONE' | 'PARTIAL' | 'UNAVAILABLE' | 'QUOTA_EXCEEDED' | 'NOT_CONFIGURED'

export type KmCalculation = {
  status: KmCalculationStatus | string
  requested_at?: string | null
  finished_at: string | null
  message: string | null
  attribution?: string | null
}

export type CollectionRouteCapabilities = {
  routing: boolean
  /**
   * Hallazgo web 2026-11-10: con `routing: false`, `NOT_CONFIGURED` o
   * `QUOTA_EXCEEDED`; con `routing: true`, `UNAVAILABLE` / `QUOTA_EXCEEDED` si
   * la última corrida de ESTE recorrido terminó así (se puede reintentar).
   */
  routing_reason?: 'NOT_CONFIGURED' | 'QUOTA_EXCEEDED' | 'UNAVAILABLE' | string | null
  optimization: boolean
  suggest_order: boolean
  suggest_order_reason: 'STATUS' | 'EXCLUSIVE_SERVICE' | 'NOT_CONFIGURED' | 'QUOTA_EXCEEDED' | string | null
}

/** FR-011: sede del recorrido sin ubicación confirmada. */
export type CollectionRouteMissingLocation = {
  branch_id: number
  name: string
  role: 'START' | 'PICKUP' | 'UNLOAD'
  stop_id: number | null
  location_status: GeoLocationStatus
  can_confirm: boolean
}

// GET /collection-routes/{id}/km (polling liviano).
export type CollectionRouteKmLeg = {
  stop_id: number
  km: number | null
  source: KmSource | null
  duration_seconds: number | null
  geometry: string | null
}

export type CollectionRouteKmStatus = {
  version: number
  km_calculation: KmCalculation
  total_km: number | null
  km_is_partial: boolean
  total_duration_seconds: number | null
  return_leg: { km: number | null; source: KmSource | null; duration_seconds: number | null; geometry: string | null }
  legs: CollectionRouteKmLeg[]
  missing_locations: CollectionRouteMissingLocation[]
}

// ---- "Sugerir orden" (US4) --------------------------------------------------

export type SuggestOrderProposalStop =
  | { stop_type: 'PICKUP'; transport_schedule_id: number | null; stop_id: number | null; excluded?: boolean }
  | { stop_type: 'UNLOAD'; id: number | null; unload_branch_id: number; is_new?: boolean; excluded?: boolean }

export type SuggestOrderIssue = {
  code: string
  message: string
  transport_schedule_id?: number | null
  stop_id?: number | null
  branch_id?: number | null
  eta?: string
  window_end?: string
}

export type SuggestOrderUnloadChange = { unload_branch_id: number; visits_current: number; visits_proposed: number }

export type SuggestOrderKmComparison = { available: boolean; message: string | null }

export type SuggestOrderProposal = {
  based_on_version: number
  stops: SuggestOrderProposalStop[]
  // Revisión 2026-11-10 (RouteOrderSuggester): null cuando la comparación no
  // está disponible (paradas excluidas/sin asignar, km guardados parciales).
  km_current: number | null
  km_proposed: number | null
  km_difference: number | null
  duration_current_seconds: number | null
  duration_proposed_seconds: number | null
  /** Si `available` es false, `message` explica por qué no se comparan km. */
  km_comparison: SuggestOrderKmComparison
  compared_stops_count: number
  issues: SuggestOrderIssue[]
  unload_changes: SuggestOrderUnloadChange[]
  attribution: string | null
}

// ---- Pendientes en el mapa (US5) ------------------------------------------

export type CollectionRoutePendingMapPoint = {
  service_request_id: number
  request_code: string
  branch_id: number
  branch_name: string
  generator: { id: number; legal_name: string } | null
  latitude: number
  longitude: number
  /** P6: `PENDING` = punto sugerido, "ubicación por confirmar". */
  location_status: 'CONFIRMED' | 'PENDING'
  unscheduled_items_count: number
  requested_collection_date: string | null
  is_exclusive_service: boolean
}

export type CollectionRoutePendingMapWithoutLocation = {
  service_request_id: number
  request_code: string
  branch_id: number
  branch_name: string
  location_status: GeoLocationStatus
  can_confirm: boolean
}

export type CollectionRoutePendingMap = {
  points: CollectionRoutePendingMapPoint[]
  without_location: CollectionRoutePendingMapWithoutLocation[]
  truncated: boolean
  limit: number
}
