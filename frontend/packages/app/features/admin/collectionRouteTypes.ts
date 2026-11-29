// ---- Planificador de recorridos (/api/admin/collection-routes, spec 012) ---
import type {
  CollectionRouteCapabilities,
  CollectionRouteMissingLocation,
  GeoLocation,
  KmCalculation,
  KmSource,
} from './geoTypes'

// Tipos tomados del backend REAL (`CollectionRouteController`,
// `CollectionRouteResource`, `CollectionRouteReadOnlyView`), no solo del
// contrato. Un recorrido es una `transport_routes` con `route_kind = TRIP`
// (research R1); cada recolección sigue siendo una `transport_schedule`.

export type CollectionRouteStatusCode = 'BOR' | 'CONF' | 'EJEC' | 'FIN' | 'CANC'

export type CollectionRouteStatus = { code: CollectionRouteStatusCode; name: string }

export type CollectionRouteFlowType = 'DIRECT' | 'CHAIN' | 'DELEGATED'

export type CollectionRouteWarningCode =
  | 'CAPACITY_EXCEEDED_KG'
  | 'CAPACITY_EXCEEDED_M3'
  | 'MISSING_WEIGHT'
  | 'MISSING_VOLUME'
  | 'RESOURCE_OVERLAP'
  | 'PLANT_NOT_TREATMENT_BRANCH'
  | 'BRANCH_LOCATION_CHANGED'

export type CollectionRouteWarning = {
  code: CollectionRouteWarningCode | string
  message: string
  stop_id?: number | null
  /** Posición 0-based de la parada en `stops` (el backend lo está agregando). */
  stop_index?: number | null
  field?: string
  other_route_id?: number
  /** `BRANCH_LOCATION_CHANGED` (spec 012b, M3): cuándo se recalcularon los km. */
  at?: string
}

export type CollectionRouteLoad = { kg: number; m3: number; missing_weight: boolean; missing_volume: boolean }

// Bloque del tablero y fila del listado (`CollectionRouteController::summary()`).
export type CollectionRouteSummary = {
  id: number
  route_code: string
  status: CollectionRouteStatus | null
  departure_at: string | null
  planned_end_at: string | null
  /**
   * Spec 016 (aclaración 7): `null` en la fila `past_crew` de "Mis
   * recorridos" (quien salió no ve los totales), igual que `total_km`,
   * `max_load_kg` y `max_load_m3`.
   */
  pickup_count: number | null
  unload_count: number | null
  total_km: number | null
  km_is_partial: boolean
  max_load_kg: number | null
  max_load_m3: number | null
  has_missing_weight: boolean
  has_missing_volume: boolean
  is_exclusive: boolean
  version: number
}

export type CollectionRouteBoardVehicle = {
  id: number
  plate_number: string
  vehicle_type: { id: number; name: string } | null
  operational_status: string
  is_active: boolean
  is_assignable: boolean
  capacity_kg: number | null
  capacity_m3: number | null
  routes: CollectionRouteSummary[]
}

export type CollectionRouteBoard = {
  date: string
  vehicles: CollectionRouteBoardVehicle[]
  pending_count: number
}

export type CollectionRoutePendingItem = {
  id: number
  waste: { id: number; name: string; code: string | null } | null
  estimated_quantity: number
  measurement_unit: { code: string } | null
  estimated_weight_kg: number | null
  estimated_volume_m3: number | null
}

export type CollectionRoutePendingRequest = {
  id: number
  request_code: string
  flow_type: CollectionRouteFlowType | null
  is_exclusive_service: boolean
  requested_collection_date: string | null
  scheduling_status: 'UNSCHEDULED' | 'PARTIAL' | 'SCHEDULED' | null
  generator: { id: number; legal_name: string } | null
  branch: {
    id: number
    name: string
    address: string | null
    municipality: { id: number; name: string } | null
    locality: { id: number; name: string } | null
    // Spec 012b (US5, P6): ubicación estándar y, si está por confirmar, el
    // punto sugerido (se dibuja como tal, FR-003).
    location?: GeoLocation
    suggested?: { latitude: number; longitude: number }
  } | null
  gestor_organization_id: number | null
  items: CollectionRoutePendingItem[]
}

// Paginación propia de este controlador: `{ data, meta }` (no el
// `Paginated<T>` plano de Laravel que usan los demás listados).
export type CollectionRoutePage<T> = {
  data: T[]
  // Spec 014 (US3, contracts §4): `unlinked: true` = Conductor/Auxiliar sin ficha ligada.
  meta: { current_page: number; last_page: number; total: number; unlinked?: boolean }
}

// Opciones de los filtros geográficos de `pending-items` (hallazgo de
// navegador 2026-11-09: LOGÍSTICA no tiene `geography.read`). Calculadas sobre
// TODAS las pendientes, sin paginar ni aplicar filtros (contracts/api.md).
export type CollectionRoutePendingFacets = {
  departments: Array<{ id: number; name: string }>
  municipalities: Array<{ id: number; name: string; department_id: number | null }>
  localities: Array<{ id: number; name: string; municipality_id: number | null }>
}

export type CollectionRoutePendingPage = CollectionRoutePage<CollectionRoutePendingRequest> & {
  facets?: CollectionRoutePendingFacets
}

// GET /collection-routes/resources (spec 012, hallazgo 2026-11-09: LOGÍSTICA
// no tiene `branches.read`). Mismos criterios que valida `CollectionRouteEditor`.
export type CollectionRouteResourceVehicle = {
  id: number
  plate_number: string
  vehicle_type: { id: number; name: string } | null
  operational_status: string
  max_load_capacity: string | number | null
  capacity_unit: string | null
  max_volume_m3: string | number | null
  capacity_kg: number | null
  capacity_m3: number | null
  branch_id: number | null
  /** `false` si está fuera de servicio: se lista "no disponible" y el guardado lo rechaza. */
  is_assignable: boolean
}

export type CollectionRouteResourcePersonnel = {
  id: number
  person: { id: number; full_name: string | null } | null
}

export type CollectionRouteResources = {
  vehicles: CollectionRouteResourceVehicle[]
  /** El modelo no distingue conductor de auxiliar: hoy las dos listas son el mismo conjunto. */
  drivers: CollectionRouteResourcePersonnel[]
  assistants: CollectionRouteResourcePersonnel[]
  start_branches: Array<{ id: number; name: string; address: string | null; organization_id: number }>
}

export type CollectionRoutePersonnel = {
  id: number
  /**
   * Spec 014 (T049b, aclaración 27): al Conductor/Auxiliar no se le envía el
   * documento del otro miembro de la tripulación (`document_type` y
   * `document_number` ausentes); el suyo sí.
   */
  person: { full_name: string | null; document_type?: string | null; document_number?: string | null } | null
}

export type CollectionRouteStopItem = {
  id: number
  waste_service_request_item_id: number
  waste: { id: number; name: string; code: string | null } | null
  scheduled_quantity: number | null
  container_quantity: number | null
  measurement_unit: { code: string } | null
  estimated_weight_kg: number | null
  estimated_volume_m3: number | null
  actual_quantity: number | null
  actual_weight_kg: number | null
  actual_volume_m3: number | null
  /** Spec 014 (US5, contracts §3): "Incluido en sitio a solicitud del Generador". */
  added_on_site?: boolean
  /** Spec 028 (Clarification 21): el actor puede corregir la cargada de este ítem. */
  can_correct_loaded?: boolean
}

// ---- Spec 014 (contracts §2): marcas de paso ---------------------------------

export type CollectionRouteCheckpointUser = { id: number; name: string | null }

/** `BACKFILL`: completada al desplegar (FR-026), sin `recorded_by`. */
export type CollectionRouteCheckpointSource = 'USER' | 'BACKFILL'

export type CollectionRouteCheckpointType = 'ARRIVAL' | 'DEPARTURE'

/** Marca vigente. `can_void` va en cada marca (US4, T030), no en `permissions`. */
export type CollectionRouteCheckpoint = {
  id: number
  recorded_at: string
  recorded_by: CollectionRouteCheckpointUser | null
  source: CollectionRouteCheckpointSource | string
  can_void: boolean
}

/** Marca anulada (FR-015): se conserva en el historial del punto. */
export type CollectionRouteVoidedCheckpoint = {
  id: number
  checkpoint_type: CollectionRouteCheckpointType | string
  recorded_at: string
  recorded_by: CollectionRouteCheckpointUser | null
  voided_at: string
  voided_by: CollectionRouteCheckpointUser | null
  void_reason: string | null
}

export type CollectionRouteStopCheckpoints = {
  arrival: CollectionRouteCheckpoint | null
  departure: CollectionRouteCheckpoint | null
  dwell_seconds: number | null
  voided: CollectionRouteVoidedCheckpoint[]
}

/** Guía de interfaz (research R4): el servidor revalida todo. */
export type CollectionRouteStopPermissions = {
  can_arrive: boolean
  can_depart: boolean
  can_add_additional_waste: boolean
}

type CollectionRouteStopBase = {
  id: number
  stop_sequence: number
  execution_status: string | null
  leg_km: number | null
  // Spec 012b (US2, R5): origen, duración y geometría (polyline5) del tramo
  // que LLEGA a esta parada. `null` = sin km / por recalcular.
  leg_km_source?: KmSource | null
  leg_duration_seconds?: number | null
  leg_geometry?: string | null
  cumulative_km: number | null
  load_after: CollectionRouteLoad | null
  executed_at: string | null
  // Spec 014 (FR-024, contracts §2). Opcionales: respuestas anteriores a la 014.
  checkpoints?: CollectionRouteStopCheckpoints
  permissions?: CollectionRouteStopPermissions
  /**
   * Spec 016 (contracts/api.md, "Cambios en respuestas existentes"): la
   * parada se puede traspasar (`CollectionRouteStopTransfer::eligibleStopIds()`).
   * Solo `true` en la vista `full` de quien gestiona, con el recorrido
   * Confirmado o En ruta. Guía de interfaz: el traspaso revalida todo.
   * Opcional: respuestas anteriores a la 016.
   */
  transferable?: boolean
}

export type CollectionRoutePickupStop = CollectionRouteStopBase & {
  stop_type: 'PICKUP'
  transport_schedule_id: number | null
  schedule_number: string | null
  service_request: {
    id: number
    request_code: string
    flow_type: CollectionRouteFlowType | null
    is_exclusive_service: boolean
  } | null
  generator: { id: number; legal_name: string } | null
  branch: {
    id: number
    name: string
    address: string | null
    locality: { id: number; name: string } | null
    location?: GeoLocation
  } | null
  pickup_window_start: string | null
  pickup_window_end: string | null
  unload_stop_id: number | null
  items: CollectionRouteStopItem[]
  missing_weight: boolean
  missing_volume: boolean
  not_collected_reason: string | null
  // Spec 013 (contracts "collect"): manifiesto vigente de la recolección.
  manifest_load?: CollectionRouteStopManifest | null
  // Quinta ronda: En ruta, Recogida y sin manifiesto vigente.
  can_generate_manifest?: boolean
}

// Spec 013 (FR-001): `signatures_done` 0, 1 o 2.
export type CollectionRouteStopManifest = {
  id: number
  manifest_number: string
  status: { code: string; name: string } | null
  signatures_done: number
  /**
   * Spec 016 (vista `past_crew`): `false` cuando quien consulta no puede abrir
   * el manifiesto (no lo firmó); el backend respondería 403. Ausente = se puede.
   */
  can_view?: boolean
}

export type CollectionRouteUnloadStop = CollectionRouteStopBase & {
  stop_type: 'UNLOAD'
  unload_branch: { id: number; name: string; organization_id: number; location?: GeoLocation } | null
  planned_arrival_at: string | null
  unload_request: { id: number; request_number: string; status: { code: string; name: string } | null } | null
  /**
   * Spec 015 (contracts §1 "Recepción en el detalle del recorrido"): `null`
   * mientras nadie la abra (el detalle no la crea). Ausente en respuestas
   * anteriores a la 015.
   */
  reception?: CollectionRouteStopReception | null
}

export type CollectionRouteStopReception = {
  id: number
  status: 'OPEN' | 'DECLARED' | 'WEIGHED' | 'CLOSED'
  mode: 'PLATFORM' | 'EXTERNAL'
  requires_conciliation: boolean
}

export type CollectionRouteStop = CollectionRoutePickupStop | CollectionRouteUnloadStop

// Vista COMPLETA (`CollectionRouteResource::present()`), solo para la
// organización que programa y el personal de EcoLink.
export type CollectionRouteDetail = {
  id: number
  // Spec 012: organización que programa el recorrido. Solo viaja para el
  // personal de EcoLink (la necesita para `GET …/unload-branches`).
  organization_id?: number
  route_code: string
  version: number
  /**
   * Spec 016 (aclaración 7, R7): `true` para el conductor o auxiliar que
   * salió del recorrido (solo sus paradas, sin acciones). La vista se
   * decide con `view` (`collectionRouteView()`), no con este campo.
   */
  read_only: boolean
  /** Spec 016 (contracts/api.md): `full` o `past_crew` (quien salió). */
  view: 'full' | 'past_crew'
  status: CollectionRouteStatus | null
  route_date: string | null
  departure_at: string | null
  planned_end_at: string | null
  vehicle: {
    id: number
    plate_number: string
    capacity_kg: number | null
    capacity_m3: number | null
    is_assignable: boolean
  } | null
  driver: CollectionRoutePersonnel | null
  assistant: CollectionRoutePersonnel | null
  /**
   * Spec 014 (T071, aclaraciones 30 y 36): tripulación sin cuenta activa
   * ligada a su ficha, misma forma que el 422 `CREW_ACCOUNT_REQUIRED`
   * (`[]` si no falta nadie). Solo para quien gestiona el recorrido; al
   * Conductor/Auxiliar le llega `null`.
   */
  missing_crew?: CollectionRouteMissingCrew[] | null
  start_branch: { id: number; name: string; location?: GeoLocation } | null
  observations: string | null
  return_leg_km: number | null
  // Spec 012b (US2, US3, contracts): regreso, cálculo de km, capacidades y
  // sedes por confirmar. Opcionales: el backend de la 012 no los mandaba.
  return_leg_km_source?: KmSource | null
  return_leg_duration_seconds?: number | null
  return_leg_geometry?: string | null
  total_duration_seconds?: number | null
  km_calculation?: KmCalculation
  capabilities?: CollectionRouteCapabilities
  missing_locations?: CollectionRouteMissingLocation[]
  /**
   * Spec 012b, M3 (revisión de seguridad 2026-11-10): última vez que OTRA
   * organización confirmó la ubicación de una sede del recorrido y se
   * recalcularon sus km. Con valor, `warnings[]` trae `BRANCH_LOCATION_CHANGED`.
   */
  branch_location_changed_at?: string | null
  total_km: number | null
  km_is_partial: boolean
  pickup_count: number
  unload_count: number
  max_load_kg: number | null
  max_load_m3: number | null
  has_missing_weight: boolean
  has_missing_volume: boolean
  is_exclusive: boolean
  cancellation_reason: string | null
  confirmed_at: string | null
  started_at: string | null
  /** Spec 014 (FR-001): salida del punto de inicio; `started_at` = su `recorded_at`. */
  start_departure?: CollectionRouteCheckpoint | null
  finished_at: string | null
  cancelled_at: string | null
  /** Spec 016 (R1, FR-011): historia de tramos. Opcional: respuestas anteriores a la 016. */
  segments?: CollectionRouteSegment[]
  stops: CollectionRouteStop[]
  warnings: CollectionRouteWarning[]
}

// ---- Spec 016 (contracts/api.md): reasignación y traspaso -------------------

export type CollectionRouteSegmentKind = 'START' | 'TRANSFER' | 'CREW_CHANGE'

/**
 * Tramo del recorrido (FR-011): vehículo y tripulación desde `started_at`.
 * `reason` solo llega a Logística/Administrador (aclaración 19, Ley 1581):
 * para la tripulación viene vacío o ausente.
 */
export type CollectionRouteSegment = {
  sequence: number
  kind: CollectionRouteSegmentKind | (string & {})
  vehicle: { id: number; plate_number: string | null } | null
  driver: { id: number; name: string | null } | null
  assistant: { id: number; name: string | null } | null
  started_at: string
  recorded_by: { name: string | null } | null
  reason?: string | null
  source: 'USER' | 'BACKFILL' | (string & {})
}

/** POST /collection-routes/{id}/reassign. Lo que no se envía no cambia; `null` quita el auxiliar. */
export type ReassignCollectionRouteParams = {
  expectedVersion: number
  vehicleId?: number
  transportPersonnelId?: number
  assistantPersonnelId?: number | null
  reason?: string | null
}

export type ReassignCollectionRouteResult = {
  collection_route: CollectionRouteDetail
  /** `CAPACITY_EXCEEDED_KG`, `CAPACITY_EXCEEDED_M3`, `RESOURCE_OVERLAP` (no bloquean). */
  warnings: CollectionRouteWarning[]
}

export type TransferCollectionRouteStopsParams = {
  expectedVersion: number
  targetRouteId: number
  targetExpectedVersion: number
  stopIds: number[]
  reason: string
}

export type TransferCollectionRouteStopsResult = {
  source_route: CollectionRouteDetail
  target_route: CollectionRouteDetail
  warnings: CollectionRouteWarning[]
}

// Vista del Gestor de la cadena (`CollectionRouteReadOnlyView`, FR-016):
// sin versión, km, carga, advertencias, conteos ni base.
export type CollectionRouteReadOnlyPickupStop = {
  stop_sequence: number
  stop_type: 'PICKUP'
  execution_status: string | null
  service_request: { id: number; request_code: string }
  // Spec 012b (FR-014, R7): solo sus sedes, lat/lng solo confirmadas.
  branch: { id: number; name: string; address: string | null; location?: GeoLocation } | null
  pickup_window_start: string | null
  pickup_window_end: string | null
  items: Array<{
    waste: { name: string; code: string | null } | null
    scheduled_quantity: number | null
    measurement_unit: { code: string } | null
    actual_quantity: number | null
  }>
}

export type CollectionRouteReadOnlyUnloadStop = {
  stop_sequence: number
  stop_type: 'UNLOAD'
  execution_status: string | null
  unload_branch: { id: number; name: string; address: string | null; location?: GeoLocation }
  planned_arrival_at: string | null
  unload_request: { id: number; request_number: string } | null
}

export type CollectionRouteReadOnlyStop = CollectionRouteReadOnlyPickupStop | CollectionRouteReadOnlyUnloadStop

export type CollectionRouteReadOnly = {
  id: number
  route_code: string
  read_only: true
  /** Spec 016 (contracts/api.md): vista del Gestor de la cadena. */
  view: 'chain'
  status: CollectionRouteStatus | null
  route_date: string | null
  departure_at: string | null
  vehicle: { id: number; plate_number: string; vehicle_type_id: number | null } | null
  driver: CollectionRoutePersonnel | null
  assistant: CollectionRoutePersonnel | null
  stops: CollectionRouteReadOnlyStop[]
}

export type CollectionRouteAny = CollectionRouteDetail | CollectionRouteReadOnly

/** Spec 016 (contracts/api.md): marca explícita de la vista recibida. */
export type CollectionRouteView = 'full' | 'chain' | 'past_crew'

// Fila de `GET /collection-routes`: la propia (resumen) o la del Gestor de
// la cadena (vista de solo lectura).
export type CollectionRouteListRow =
  | (CollectionRouteSummary & {
      vehicle: { id: number; plate_number: string } | null
      route_date: string | null
      /** Spec 016 (aclaración 7): en "Mis recorridos", `true` = ya no está asignado (solo lectura). */
      read_only: boolean
      /** Spec 016 (contracts/api.md): `full` (propio) o `past_crew` (ya no está asignado). */
      view: 'full' | 'past_crew'
    })
  | CollectionRouteReadOnly

export type CollectionRoutePickupStopPayload = {
  stop_type: 'PICKUP'
  transport_schedule_id?: number | null
  service_request_id: number
  items: Array<{ waste_service_request_item_id: number; scheduled_quantity: number; container_quantity?: number | null }>
  pickup_window_start?: string | null
  pickup_window_end?: string | null
  leg_km?: number | null
  leg_km_source?: KmSource | null
}

export type CollectionRouteUnloadStopPayload = {
  stop_type: 'UNLOAD'
  id?: number | null
  unload_branch_id: number
  planned_arrival_at?: string | null
  leg_km?: number | null
  leg_km_source?: KmSource | null
}

export type CollectionRouteStopPayload = CollectionRoutePickupStopPayload | CollectionRouteUnloadStopPayload

export type CollectionRoutePayload = {
  organization_id?: number
  vehicle_id: number
  transport_personnel_id: number
  assistant_personnel_id?: number | null
  start_branch_id?: number | null
  departure_at: string
  planned_end_at?: string | null
  return_leg_km?: number | null
  return_leg_km_source?: KmSource | null
  observations?: string | null
  stops?: CollectionRouteStopPayload[]
}

export type UpdateCollectionRoutePayload = CollectionRoutePayload & { expected_version: number }

export type CollectionRouteUpdateResult = {
  collection_route: CollectionRouteDetail
  notified_generators: number[]
  unload_requests_reset: Array<{ id: number; request_number: string }>
  unload_requests_cancelled: Array<{ id: number; request_number: string }>
}

export type CollectionRouteConfirmResult = {
  collection_route: CollectionRouteDetail
  unload_requests: Array<{ id: number; request_number: string; receiving_branch_id: number }>
  warnings: CollectionRouteWarning[]
}

// GET /collection-routes/unload-branches (spec 012, contracts/api.md): sedes
// donde puede descargar el recorrido. Propias primero; en cadena también las
// del Gestor de cada solicitud con vínculo activo. De la ajena solo id y
// legal_name.
export type CollectionRouteUnloadBranch = {
  id: number
  name: string
  address: string | null
  municipality: { id: number; name: string } | null
  organization: { id: number; legal_name: string }
  is_own: boolean
}

// ---- Spec 014 (US5, contracts §3): residuo adicional en el punto ------------

export type AdditionalWasteEligible = {
  waste_treatment_approval_id: number
  waste: { id: number; name: string; code: string | null }
  treatment: { name: string | null }
  /** `null` cuando la planta no se debe ver (cadena o delegada, D9/D10). */
  treatment_plant: { id: number; name: string } | null
  plant_in_route: boolean
  /**
   * Spec 015 (aclaración 16): ids de `unload_stops` válidos para ESTE residuo
   * (sin la planta de otro gestor). Ausente en respuestas anteriores: todos.
   */
  unload_stop_ids?: number[]
}

export type AdditionalWasteUnloadStop = {
  id: number
  stop_sequence: number
  branch: { id: number; name: string }
}

export type AdditionalWasteOptions = {
  eligible: AdditionalWasteEligible[]
  unload_stops: AdditionalWasteUnloadStop[]
}

export type AddAdditionalWasteResult = {
  collection_route: CollectionRouteDetail
  /** `PLANT_NOT_TREATMENT_BRANCH` y `CAPACITY_EXCEEDED_KG/M3` (no bloquean). */
  warnings: CollectionRouteWarning[]
}

/** 422 de las marcas, la anulación y el residuo adicional (contracts §1, §3). */
export type CollectionRouteRejectionCode =
  | 'ROUTE_NOT_EXECUTING'
  | 'STOP_NOT_PENDING'
  | 'ALREADY_RECORDED'
  | 'ARRIVAL_REQUIRED'
  | 'OUTCOME_REQUIRED'
  | 'MANIFEST_NOT_SIGNED'
  | 'ROUTE_CLOSED'
  | 'LATER_CHECKPOINT_EXISTS'
  | 'MANIFEST_EXISTS'
  | 'OUTCOME_EXISTS'
  | 'ALREADY_VOIDED'
  | 'NOT_ELIGIBLE'
  | 'ALREADY_IN_STOP'
  | 'INVALID_UNLOAD_STOP'
  | 'NOT_ADDED_ON_SITE'
  | 'ALREADY_WITHDRAWN'
  | 'CREW_ACCOUNT_REQUIRED'
  // Spec 016 (contracts/api.md): reasignación y traspaso.
  | 'NOTHING_TO_CHANGE'
  | 'ROUTE_NOT_REASSIGNABLE'
  | 'STOP_NOT_TRANSFERABLE'
  | 'TARGET_NOT_AVAILABLE'
  | 'NO_PENDING_COMPATIBLE_UNLOAD'
  | 'PLANT_NOT_TREATMENT_BRANCH'
  | 'PICKUP_WINDOW_DATE_MISMATCH'

/**
 * Spec 014 (US6, T066, aclaración 30): miembro de la tripulación sin cuenta
 * activa ligada a su ficha (`CollectionRouteCrew::missingAccounts()`), en el
 * orden conductor y luego auxiliar.
 */
export type CollectionRouteMissingCrew = {
  role: 'CONDUCTOR' | 'AUXILIAR' | (string & {})
  transport_personnel_id: number
  name: string | null
}

export type CollectionRouteRejection = {
  code: CollectionRouteRejectionCode | string
  message: string
  /** `ALREADY_RECORDED`: hora de la marca existente. */
  recorded_at?: string
  /** `MANIFEST_NOT_SIGNED` (null si la recolección no tiene manifiesto) y `MANIFEST_EXISTS`. */
  manifest_load?: { id: number; manifest_number: string; status: { code: string; name: string } | null } | null
  /** `LATER_CHECKPOINT_EXISTS`: la marca que hay que anular primero. */
  later_checkpoint?: { id: number; checkpoint_type: string; transport_route_stop_id: number | null; recorded_at: string }
  /** `CREW_ACCOUNT_REQUIRED` (confirmar o "Registrar salida" del inicio): quién falta. */
  missing_crew?: CollectionRouteMissingCrew[]
  /** Spec 016 (traspaso): paradas afectadas por el 422. */
  stop_ids?: number[]
}
