// Spec 025 "Registro de tratamientos del gestor" (CU-039, CU-040;
// contracts/api.md §1–§9, §12, "Implementación backend" y "Decisiones del
// usuario del 2026-11-27", Clarifications 10–12; data-model §2–§6). Formas
// espejo del contrato final; no inventar campos que la API no documenta.
//
// Cantidades en kg como string con 3 decimales (igual que las specs 015, 019,
// 020 y 021). Fechas de tratamiento como `YYYY-MM-DD`.
import type { StorageSourcesRequired, TreatmentStorageReturn, TreatmentStorageSource } from './storageInventoryTypes'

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

// ---- §1 Pendientes (spec 028 §2: una fila por lote recibido) ---------------

/** Spec 028: el agrupado (un solo residuo del grupo) o cada residuo del grupo. */
export type TreatmentLotKind = 'GROUPED' | 'PER_WASTE'

/** Spec 028 (FR-004): Por residuo sin distribución confirmada = PENDING. */
export type TreatmentLotDistribution = 'CONFIRMED' | 'PENDING'

/**
 * Spec 028 (contracts §2): datos del lote, comunes a Pendientes y a las
 * entradas del detalle. En un agrupado `generator`, `service_request` y
 * `waste` vienen en null y llegan los conteos del grupo (SC-005: el gestor no
 * ve los residuos de cada generador del agrupado).
 */
export type TreatmentLotFields = {
  lot_uuid: string
  kind: TreatmentLotKind
  /** El nombre del agrupado, o el residuo si es Por residuo. */
  name: string | null
  generator: TreatmentRef | null
  service_request: { id: number; uuid?: string; code: string | null } | null
  waste: { id: number; name: string | null; code: string | null } | null
  /** Solo en GROUPED (null en Por residuo). */
  generators_count: number | null
  wastes_count: number | null
  /** Fecha (ISO) del pesaje en planta. */
  weighed_at: string | null
  /** Alias de `weighed_at` (contrato de la 025). */
  received_at: string | null
}

/** Spec 028 (contracts §2, FR-004/FR-005/FR-012a): saldo de un lote. */
export type TreatmentLotBalance = {
  /** Tope del grupo (lo pesado; después, la base conciliada o distribuida). */
  cap_kg: string
  /** Lo distribuido al residuo; null sin distribución (o en el agrupado sin ella). */
  distributed_kg: string | null
  distribution: TreatmentLotDistribution
  /** En tratamientos finalizados. */
  treated_kg: string
  closed_kg: string
  /** En tratamientos en proceso (no descuenta). */
  in_progress_kg: string
  /** Saldo que se muestra (Por residuo con distribución: negativo = diferencia). */
  balance_kg: string
  /** Lo que el grupo todavía admite (control duro por grupo). */
  available_kg: string
  /** FR-012a: tratado y cerrado por encima de lo distribuido; 0 si no. */
  difference_kg: string
  /**
   * Clarification 22: lo que se cierra sin Administrador ni evidencia (5 % del
   * tope del agrupado); null en Por residuo. Opcional: respuestas anteriores.
   */
  free_closure_limit_kg?: string | null
}

export type TreatmentPendingLot = TreatmentLotFields &
  TreatmentLotBalance & {
    /** Clarification 10 (025): viene en las filas para que el staff vea el gestor. */
    gestor_organization_id?: number
    treatment: TreatmentRef
    /** Alias de `receiving_branch` (Clarification 11 de la 025). */
    branch: TreatmentRef
    /** Sede de la recepción en planta (el filtro `branch_id` es por esta sede). */
    receiving_branch: TreatmentRef
    /** Sedes activas del gestor con el tratamiento habilitado y vigente: donde se puede tratar. */
    eligible_branches: TreatmentRef[]
    /** Spec 027 (contracts §3): lo almacenado del residuo y en cuántos espacios. */
    stored_kg?: string
    placements_count?: number
  }

/** Nombre de la 025; la fila ahora es un lote. */
export type TreatmentPendingLine = TreatmentPendingLot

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
  /** Spec 028: reemplaza `line_ids`. */
  lot_uuids: string[]
  started_on?: string | null
  /** Spec 027 (Clarification 22): cantidad por residuo; el que falte entra con todo su saldo. */
  quantities?: Array<{ lot_uuid: string; quantity_kg: number }>
  /**
   * Spec 027 (contracts §3, FR-011): de qué estancias sale (lista plana). Ausente
   * con un residuo almacenado → 422 `STORAGE_SOURCES_REQUIRED`; `[]` = nada sale de un espacio.
   */
  storage_sources?: TreatmentStorageSource[]
}

/**
 * Spec 027 (contracts §3): `POST`, `PUT` y `cancel` traen `storage_returns`
 * junto a `data`; el cliente los adjunta al detalle.
 */
export type TreatmentExecutionWriteResult = TreatmentExecutionDetail & { storage_returns?: TreatmentStorageReturn[] }

// ---- §4 Detalle --------------------------------------------------------------

/**
 * Spec 028 (contracts §2): una entrada es un lote, con sus campos de saldo.
 * `balance_kg` = lo que el lote todavía puede tomar en ESTE tratamiento (el
 * tope de `quantity_kg`).
 */
export type TreatmentExecutionInput = TreatmentLotFields &
  Partial<Omit<TreatmentLotBalance, 'balance_kg'>> & {
    balance_kg: string | null
    quantity_kg: string | null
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
  /** Spec 028: por lote (reemplaza `line_id`, `add_line_ids`, `remove_line_ids`). */
  inputs?: Array<{ lot_uuid: string; quantity_kg: number | null }>
  add_lot_uuids?: string[]
  remove_lot_uuids?: string[]
  outputs?: TreatmentOutputInput[]
  /** Spec 027 (FR-011): fuentes de lo que crece (lista plana). */
  storage_sources?: TreatmentStorageSource[]
}

export type FinalizeTreatmentExecutionParams = { expected_version: number; finished_on: string }

export type CancelTreatmentExecutionParams = { expected_version: number; reason: string }

/**
 * Spec 028 (contracts §2, Clarification 16): `POST …/balance-closures`. Sin
 * `quantity_kg` cierra todo el saldo; se puede cerrar varias veces.
 */
export type CloseBalanceParams = {
  lot_uuid: string
  quantity_kg?: number
  justification: string
  /**
   * Clarification 22: PDF, JPG o PNG ≤ 10 MB, máximo 10. Obligatorias si lo
   * cerrado del agrupado supera el 5 % del tope (422 `EVIDENCE_REQUIRED`).
   */
  evidences?: File[]
}

/** El lote con su saldo tras el cierre. */
export type CloseBalanceResult = { lot_uuid: string } & Partial<TreatmentLotBalance>

/**
 * Spec 028 (Clarification 22): un cierre de saldo del lote con sus evidencias
 * (`GET treatment-executions/lots/{lot_uuid}/balance-closures`).
 */
export type TreatmentBalanceClosure = {
  uuid: string
  quantity_kg: string
  justification: string
  closed_at: string | null
  closed_by: { name: string | null } | null
  evidences: Array<{ uuid: string; name: string; size: number; uploaded_at: string | null }>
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
  /** Spec 028 (Clarification 17): cierre Por residuo sin distribución confirmada. */
  | 'DISTRIBUTION_REQUIRED'
  /** Spec 028 (Clarification 22): por encima del 5 % del tope del agrupado solo cierra el Administrador. */
  | 'CLOSURE_REQUIRES_ADMIN'
  /** Spec 027 (contracts §3): el residuo está almacenado y no se indicó de qué espacio sale. */
  | 'STORAGE_SOURCES_REQUIRED'
  | 'STORAGE_SOURCES_EXCEEDED'
  | 'UNKNOWN_PLACEMENT'
  | 'UNPLACED_EXCEEDED'

export type TreatmentRejection = {
  status: 409 | 422
  code: TreatmentRejectionCode | (string & {})
  message: string
  /** Spec 028: `QUANTITY_EXCEEDS_BALANCE` trae el lote y lo que admite. */
  lot_uuid?: string
  available_kg?: string
  /** Alias de `available_kg` (contrato de la 025). */
  balance_kg?: string
  /** Clarification 22, `CLOSURE_REQUIRES_ADMIN`: lo que se cierra sin Administrador y lo ya cerrado. */
  free_limit_kg?: string
  closed_kg?: string
  /** Spec 027: `STORAGE_SOURCES_REQUIRED` trae las ubicaciones del residuo. */
  placements?: StorageSourcesRequired['placements']
  /** Revisión de seguridad: todos los residuos almacenados que crecen sin fuentes, con sus ubicaciones. */
  lots?: StorageSourcesRequired[]
  /** Spec 027: `STORAGE_SOURCES_EXCEEDED` (lo que crece) y `UNPLACED_EXCEEDED` (lo que falta). */
  increase_kg?: string
  excess_kg?: string
  /** Errores por campo que vengan junto al código (`errors`). */
  field_errors?: Record<string, string>
}

// ---- §12 Solicitud (generador / Subgestor) ------------------------------------

/** Spec 028 (FR-015, R6): suma `CERTIFIED`. */
export type ServiceRequestItemTreatmentStatus = 'PENDING' | 'IN_PROGRESS' | 'TREATED' | 'CERTIFIED'

export const SERVICE_REQUEST_ITEM_TREATMENT_LABEL: Record<ServiceRequestItemTreatmentStatus, string> = {
  PENDING: 'Pendiente de tratar',
  IN_PROGRESS: 'En tratamiento',
  TREATED: 'Tratado',
  CERTIFIED: 'Certificado',
}
