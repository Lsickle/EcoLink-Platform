// Spec 025 "Registro de tratamientos del gestor" (CU-039, CU-040;
// contracts/api.md §1–§9, §12, "Implementación backend" y "Decisiones del
// usuario del 2026-11-27", Clarifications 10–12; data-model §2–§6). Formas
// espejo del contrato final; no inventar campos que la API no documenta.
//
// Cantidades en kg como string con 3 decimales (igual que las specs 015, 019,
// 020 y 021). Fechas de tratamiento como `YYYY-MM-DD`.

/** FR-008 / research R3: estados del motor de workflow (`TREATMENT_EXECUTION`). */
export type TreatmentExecutionStatusCode = 'PENDING' | 'IN_PROGRESS' | 'FINALIZED' | 'CANCELLED'

export const TREATMENT_EXECUTION_STATUS_LABEL: Record<TreatmentExecutionStatusCode, string> = {
  PENDING: 'Pendiente',
  IN_PROGRESS: 'En proceso',
  FINALIZED: 'Finalizado',
  CANCELLED: 'Anulado',
}

export const TREATMENT_EXECUTION_STATUSES: TreatmentExecutionStatusCode[] = ['PENDING', 'IN_PROGRESS', 'FINALIZED', 'CANCELLED']

/**
 * El contrato final manda `{code, name}` en §2 y §4; el código suelto se sigue
 * aceptando por robustez. Leer siempre con `treatmentStatusCodeOf()`.
 */
export type TreatmentExecutionStatus = TreatmentExecutionStatusCode | { code: TreatmentExecutionStatusCode; name?: string | null }

export type TreatmentRef = { id: number; name: string | null }

// ---- §1 Pendientes ----------------------------------------------------------

export type TreatmentPendingLine = {
  line_id: number
  /** Clarification 10: viene en las filas para que el staff vea el gestor. */
  gestor_organization_id?: number
  generator: TreatmentRef
  service_request: { id: number; uuid?: string; code: string | null }
  waste: { id: number; name: string | null; code: string | null }
  treatment: TreatmentRef
  /** Alias de `receiving_branch` (Clarification 11). */
  branch: TreatmentRef
  /** Sede de la recepción en planta (el filtro `branch_id` es por esta sede). */
  receiving_branch: TreatmentRef
  /** Sedes activas del gestor con el tratamiento habilitado y vigente: donde se puede tratar. */
  eligible_branches: TreatmentRef[]
  /** Fecha (ISO) de la recepción en planta. */
  received_at: string | null
  distributed_kg: string
  /** En tratamientos finalizados. */
  treated_kg: string
  /** En tratamientos en proceso (no descuenta, research R1). */
  committed_kg: string
  closed_kg: string
  balance_kg: string
  /** Saldo − comprometido. */
  available_kg: string
}

export type TreatmentPendingFilters = {
  /** Clarification 10: solo el staff. */
  gestor_organization_id?: number
  branch_id?: number
  treatment_id?: number
  generator_organization_id?: number
  /** `YYYY-MM-DD`. */
  received_from?: string
  received_to?: string
}

/**
 * Parámetros que no van en la URL de Pendientes: los usa "Agregar residuos" del
 * detalle (hallazgo del code review). `eligible_branch_id` = sede donde se
 * puede tratar (no la de recepción); `available_only` = solo con disponible > 0;
 * `per_page` ≤ 100.
 */
export type TreatmentPendingQueryParams = TreatmentPendingFilters & {
  eligible_branch_id?: number
  available_only?: boolean
  per_page?: number
}

export type ListTreatmentPendingParams = TreatmentPendingQueryParams & { page?: number }

/** §1/§2 `meta.filters`. `gestors` solo llega para el staff (Clarification 10). */
export type TreatmentFilterOptions = {
  gestors?: TreatmentRef[]
  branches?: TreatmentRef[]
  treatments?: TreatmentRef[]
  generators?: TreatmentRef[]
}

export type TreatmentListPermissions = {
  /** `treatments.executions.manage`: crear, editar, finalizar, anular. */
  manage?: boolean
  /** `treatments.executions.close_balance`. */
  close_balance?: boolean
}

export type TreatmentPage<Row> = {
  data: Row[]
  meta: {
    current_page: number
    last_page: number
    per_page: number
    total: number
    filters?: TreatmentFilterOptions
    permissions?: TreatmentListPermissions
  }
}

export type TreatmentPendingPage = TreatmentPage<TreatmentPendingLine>

// ---- §2 Lista de tratamientos ------------------------------------------------

export type TreatmentExecutionRow = {
  uuid: string
  code: string
  gestor_organization_id?: number
  status: TreatmentExecutionStatus
  branch: TreatmentRef
  treatment: TreatmentRef
  started_on: string | null
  finished_on: string | null
  total_kg: string
  inputs_count: number
}

export type TreatmentExecutionFilters = {
  /** Clarification 10: solo el staff. */
  gestor_organization_id?: number
  status?: TreatmentExecutionStatusCode
  branch_id?: number
  treatment_id?: number
  /** `YYYY-MM-DD`. */
  from?: string
  to?: string
}

export type ListTreatmentExecutionsParams = TreatmentExecutionFilters & { page?: number }

export type TreatmentExecutionPage = TreatmentPage<TreatmentExecutionRow>

// ---- §3 Crear ----------------------------------------------------------------

export type CreateTreatmentExecutionParams = {
  branch_id: number
  treatment_id: number
  line_ids: number[]
  started_on?: string | null
}

// ---- §4 Detalle --------------------------------------------------------------

export type TreatmentExecutionInput = {
  line_id: number
  generator: TreatmentRef
  service_request: { id: number; code: string | null }
  waste: { id: number; name: string | null; code: string | null }
  distributed_kg: string
  /** Saldo disponible para este tratamiento (el tope de `quantity_kg`). */
  balance_kg: string
  quantity_kg: string | null
  /** Recepción en planta: la fecha de fin no puede ser anterior a la última (FR-009). */
  received_at: string | null
}

/** data-model §4: `kind`. */
export type TreatmentOutputKind = 'SUBPRODUCT' | 'RESULTING_WASTE'

export const TREATMENT_OUTPUT_KIND_LABEL: Record<TreatmentOutputKind, string> = {
  SUBPRODUCT: 'Subproducto',
  RESULTING_WASTE: 'Residuo resultante',
}

/** data-model §4 (`waste_treatment_outputs`). */
export type TreatmentOutput = {
  id?: number
  kind: TreatmentOutputKind
  description: string
  quantity: string
  measurement_unit_id: number
  measurement_unit?: TreatmentMeasurementUnit | null
  destination: string
}

/** §4 `measurement_units` (`symbol` = `code` del catálogo). */
export type TreatmentMeasurementUnit = { id: number; name: string | null; symbol: string | null }

/** §5 `outputs`: reemplazo completo. */
export type TreatmentOutputInput = {
  kind: TreatmentOutputKind
  description: string
  quantity: number
  measurement_unit_id: number
  destination: string
}

export type TreatmentEvidence = { uuid: string; name: string; size: number; mime_type?: string | null; uploaded_at: string }

/** §4 `history`: transición del motor de workflow (la creación aparece como PENDING). */
export type TreatmentHistoryEntry = {
  to_status: string
  to_status_name: string | null
  at: string
  user: { name: string | null } | null
  /** Motivo de la anulación. */
  comment: string | null
}

/** §4: todo en false para el staff (Clarification 10). */
export type TreatmentExecutionPermissions = {
  manage: boolean
  finalize?: boolean
  cancel?: boolean
}

export type TreatmentExecutionDetail = {
  uuid: string
  code: string
  status: TreatmentExecutionStatus
  branch: TreatmentRef
  /** `method`: método del catálogo, "{nombre} ({tipo})". */
  treatment: TreatmentRef & { method?: string | null; requires_evidence?: boolean }
  started_on: string | null
  finished_on: string | null
  method_applied: string | null
  observations: string | null
  responsible: { name: string | null } | null
  cancellation_reason: string | null
  finalized_at?: string | null
  cancelled_at?: string | null
  total_kg?: string
  inputs: TreatmentExecutionInput[]
  outputs: TreatmentOutput[]
  evidences: TreatmentEvidence[]
  /** `treatments.requires_evidence` (Clarification 7). */
  requires_evidence: boolean
  history: TreatmentHistoryEntry[]
  version: number
  permissions: TreatmentExecutionPermissions
  /** §4: catálogo de unidades para el editor de subproductos. */
  measurement_units: TreatmentMeasurementUnit[]
}

// ---- §5–§9 -------------------------------------------------------------------

export type UpdateTreatmentExecutionParams = {
  expected_version: number
  started_on?: string | null
  method_applied?: string | null
  observations?: string | null
  inputs?: Array<{ line_id: number; quantity_kg: number | null }>
  add_line_ids?: number[]
  remove_line_ids?: number[]
  outputs?: TreatmentOutputInput[]
}

export type FinalizeTreatmentExecutionParams = { expected_version: number; finished_on: string }

export type CancelTreatmentExecutionParams = { expected_version: number; reason: string }

export type CloseBalanceParams = { justification: string }

/** §9: la línea con sus kg tras el cierre. */
export type CloseBalanceResult = {
  line_id: number
  distributed_kg: string
  treated_kg: string
  committed_kg: string
  closed_kg: string
  balance_kg: string
  available_kg: string
}

/** §6 GET: evidencia descargada. */
export type TreatmentEvidenceFile = { blob: Blob; filename: string }

/** Códigos documentados en §3, §5, §7 y §9. */
export type TreatmentRejectionCode =
  | 'NO_TREATMENT_YET'
  | 'EMPTY_EXECUTION'
  | 'UNKNOWN_LINE'
  /** §6: 20 evidencias o 100 MB por tratamiento, contando las quitadas. */
  | 'EVIDENCE_LIMIT'
  /** §6: 500 subidas por organización en el día (America/Bogota). */
  | 'EVIDENCE_DAILY_QUOTA'
  /** §7: la habilitación no está vigente en `[started_on, finished_on]` (Clarification 14). */
  | 'TREATMENT_NOT_VALID_ON_DATES'
  | 'MIXING_NOT_ALLOWED'
  | 'TREATMENT_NOT_ENABLED'
  | 'LINE_NOT_PENDING'
  | 'DIFFERENT_TREATMENT_OR_BRANCH'
  | 'EXECUTION_CHANGED'
  | 'QUANTITY_EXCEEDS_BALANCE'
  | 'NOT_EDITABLE'
  | 'EVIDENCE_REQUIRED'
  | 'INVALID_DATES'
  | 'ZERO_QUANTITY'
  | 'NO_BALANCE'
  | 'LINE_IN_PROGRESS'

export type TreatmentRejection = {
  status: 409 | 422
  code: TreatmentRejectionCode | (string & {})
  message: string
  /** §5/§7 `QUANTITY_EXCEEDS_BALANCE`. */
  line_id?: number
  balance_kg?: string
  /** Errores por campo que vengan junto al código (`errors`). */
  field_errors?: Record<string, string>
}

// ---- §12 Solicitud (generador / Subgestor) ------------------------------------

export type ServiceRequestItemTreatmentStatus = 'PENDING' | 'IN_PROGRESS' | 'TREATED'

export const SERVICE_REQUEST_ITEM_TREATMENT_LABEL: Record<ServiceRequestItemTreatmentStatus, string> = {
  PENDING: 'Pendiente de tratar',
  IN_PROGRESS: 'En tratamiento',
  TREATED: 'Tratado',
}
