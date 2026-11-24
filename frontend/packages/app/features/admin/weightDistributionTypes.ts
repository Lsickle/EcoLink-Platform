// Spec 020 (T018, contracts/api.md §2–§4): distribución de pesos de un
// descargue por generador/sede. Pesos en kg como string con 3 decimales (así
// los serializa el backend, igual que las specs 015 y 019).

/** R3 / FR-003: con Subgestor se distribuye en pantalla; si no, la hace el sistema. */
export type WeightDistributionMode = 'SUBGESTOR' | 'AUTOMATIC'

/** ANNULLED (T056, FR-025): confirmada y luego anulada; se conserva en solo lectura. */
export type WeightDistributionStatusCode = 'DRAFT' | 'CONFIRMED' | 'ANNULLED'

export type WeightDistributionRejectionCode =
  | 'DISTRIBUTION_CHANGED'
  | 'GROUPS_UNBALANCED'
  | 'CONFIRMED_IMMUTABLE'
  | 'UNKNOWN_CELL'
  | 'MISSING_CELL'
  // §4b (T056): anulación. `CERTIFIED` queda reservado para la spec de certificados.
  | 'NOT_CONFIRMED'
  | 'ALREADY_ANNULLED'
  | 'CERTIFIED'

export type WeightDistributionRef = { id: number; name: string | null }

/** Grupo tratamiento · gestor del descargue, con su base y la suma de sus celdas. */
export type WeightDistributionGroup = {
  id: number
  treatment: WeightDistributionRef
  gestor: WeightDistributionRef
  base_kg: string
  /** AGREED = conciliación acordada; SCALE = báscula de la planta. */
  base_source: 'AGREED' | 'SCALE'
  conciliation_uuid: string | null
  sum_kg: string
  difference_kg: string
}

/** Columna: un residuo dentro de un grupo. `key` = `{group_id}:{waste_id}`. */
export type WeightDistributionColumn = {
  key: string
  group_id: number
  waste: WeightDistributionRef
}

/** Fila: un generador/sede. `key` = `{generator_id}:{branch_id}`. */
export type WeightDistributionRow = {
  key: string
  generator: WeightDistributionRef
  branch: WeightDistributionRef
}

/** Celda habilitada. Las que no están en `cells` están bloqueadas. */
export type WeightDistributionCell = {
  quantity_kg: string | null
  suggested_kg: string | null
  loaded_kg: string | null
  line_count: number
}

/** Llave `{group_id}:{waste_id}:{branch_id}`. */
export type WeightDistributionCellKey = string

export type WeightDistributionTimelineEvent = {
  /** ANNULLED (T056): el motivo llega en `detail.reason`, si el backend lo manda. */
  type: 'CREATED' | 'DRAFT_SAVED' | 'IMPORT_ACCEPTED' | 'IMPORT_REJECTED' | 'CONFIRMED' | 'AUTO_CONFIRMED' | 'ANNULLED'
  at: string
  user: { name: string | null } | null
  organization: { name: string | null } | null
  detail: Record<string, unknown>
}

/** §2: detalle. */
export type WeightDistributionDetail = {
  uuid: string
  mode: WeightDistributionMode
  status: { code: WeightDistributionStatusCode; name: string }
  version: number
  structure_hash: string
  reception: {
    uuid: string
    weighed_at: string | null
    route_code: string | null
    receiving_organization: WeightDistributionRef
  }
  groups: WeightDistributionGroup[]
  columns: WeightDistributionColumn[]
  rows: WeightDistributionRow[]
  cells: Record<WeightDistributionCellKey, WeightDistributionCell>
  confirmed_at: string | null
  confirmed_by: { name: string | null } | null
  /** §4b (T056, FR-025): datos de la anulación; null si no está anulada. */
  annulled_at?: string | null
  annulled_by?: { name: string | null } | null
  annulment_reason?: string | null
  /** La distribución que la reemplazó; null mientras se prepara. */
  replaced_by_uuid?: string | null
  /** Anuladas que esta distribución reemplaza (la más reciente primero, según el backend). */
  annulled_predecessors?: WeightDistributionAnnulledPredecessor[]
  timeline: WeightDistributionTimelineEvent[]
  permissions: { manage: boolean; annul?: boolean }
}

/** §4b: anulada a la que reemplaza la distribución vigente. */
export type WeightDistributionAnnulledPredecessor = {
  uuid: string
  annulled_at: string | null
  annulled_by: { name: string | null } | null
  reason: string | null
}

/** §4b: `reason` obligatorio, 1–2000 caracteres. */
export type AnnulWeightDistributionParams = { expected_version: number; reason: string }

/**
 * §3: reemplazo completo; se envían todas las celdas habilitadas. `null` =
 * celda vacía en el borrador (FR-008 acepta borradores incompletos; el
 * contrato no fija cómo viaja una celda vacía, ver flag del T018).
 */
export type SaveWeightDistributionDraftParams = {
  expected_version: number
  cells: Record<WeightDistributionCellKey, string | null>
}

export type ConfirmWeightDistributionParams = { expected_version: number }

/** §4: grupo descuadrado de un 422 `GROUPS_UNBALANCED`. */
export type WeightDistributionUnbalancedGroup = {
  id: number
  base_kg: string
  sum_kg: string
  difference_kg: string
  /** Celdas vacías del grupo (también impiden confirmar). */
  empty_count?: number
}

export type WeightDistributionRejection = {
  status: 409 | 422
  code: WeightDistributionRejectionCode | (string & {})
  message: string
  /** Solo en 422 `GROUPS_UNBALANCED`. */
  groups?: WeightDistributionUnbalancedGroup[]
  /** Errores por celda (`errors["cells.<llave>"]`), si vienen junto al código. */
  cell_errors?: Record<WeightDistributionCellKey, string>
}

// ---- US2 (T034, contracts §5–§6): plantilla de Excel ----------------------

/** §5: el `.xlsx` y su nombre (Content-Disposition). */
export type WeightDistributionTemplateFile = { blob: Blob; filename: string }

export type WeightDistributionImportStatus = 'ACCEPTED' | 'REJECTED'

export type WeightDistributionImportRef = {
  uuid: string
  status: WeightDistributionImportStatus
  error_count?: number
}

/** §6: error ubicado de una plantilla rechazada (`IMPORT_REJECTED`). */
export type WeightDistributionImportError = {
  row: number | null
  /** Letra de la columna de Excel (p. ej. "E"). */
  column: string | null
  /** Encabezado de esa columna ("Tratamiento · gestor / residuo"). */
  header: string | null
  code: string
  message: string
}

/** §6 200: el borrador quedó reemplazado. */
export type WeightDistributionImportResult = {
  import: WeightDistributionImportRef
  distribution: WeightDistributionDetail
}

export type WeightDistributionImportRejectionCode =
  | 'IMPORT_REJECTED'
  | 'TEMPLATE_OUTDATED'
  | 'TEMPLATE_OTHER_DISTRIBUTION'
  | 'INVALID_FILE'
  | 'CONFIRMED_IMMUTABLE'

/** §6 422 normalizado para el panel de la plantilla. */
export type WeightDistributionImportRejection = {
  code: WeightDistributionImportRejectionCode | (string & {})
  message: string
  /** Solo en `IMPORT_REJECTED`. */
  import?: WeightDistributionImportRef
  /** Solo en `IMPORT_REJECTED` (el backend guarda hasta 200). */
  errors: WeightDistributionImportError[]
}

// ---- US4 (T043, contracts §1, §1b, §7): bandeja e integración -------------

export type WeightDistributionTab = 'pending' | 'draft' | 'confirmed' | 'awaiting_conciliation'

/** §1: fila de la bandeja. `uuid` null en `awaiting_conciliation` y con `needs_preparation`. */
export type WeightDistributionInboxRow = {
  uuid: string | null
  reception: {
    uuid: string
    weighed_at: string | null
    route_code: string | null
    receiving_organization: WeightDistributionRef
    mode: 'PLATFORM' | 'EXTERNAL'
  }
  mode: WeightDistributionMode | null
  status: { code: WeightDistributionStatusCode; name: string } | null
  group_count: number
  generator_count: number
  total_base_kg: string | null
  draft_saved_at: string | null
  confirmed_at: string | null
  can_manage: boolean
  /** FR-024: descargue con base y sin distribución preparada (solo en `pending`). */
  needs_preparation?: boolean
}

export type WeightDistributionInboxPage = {
  data: WeightDistributionInboxRow[]
  meta: {
    current_page: number
    last_page: number
    per_page: number
    total: number
    counts: Record<WeightDistributionTab, number>
  }
}

/**
 * §7: estado de la distribución de un descargue, en las recepciones (spec
 * 015) y las conciliaciones (spec 019). Sin `weight_distributions.read` el
 * backend manda solo `status` (sin `uuid`).
 */
export type WeightDistributionSummaryStatus = 'AWAITING_CONCILIATION' | 'NOT_PREPARED' | 'PENDING' | 'DRAFT' | 'CONFIRMED'

export type WeightDistributionSummary = {
  status: WeightDistributionSummaryStatus
  mode?: WeightDistributionMode | null
  uuid?: string | null
  can_request?: boolean
}
