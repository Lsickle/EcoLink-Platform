// Spec 019 (T017, contracts/api.md §1–§6): conciliación de pesos de
// descargue. Pesos en kg como string con 3 decimales y porcentajes con 2
// (así los serializa el backend, igual que la spec 015).
import type { WeightDistributionSummary } from './weightDistributionTypes'

export type ConciliationStatus = 'OPEN' | 'AGREED'

/** R3: lo decide el servidor al abrir; SINGLE_PARTY nace AGREED. */
export type ConciliationMode = 'BILATERAL' | 'SINGLE_PARTY'

export type ConciliationProposalStatus = 'PENDING' | 'ACCEPTED' | 'REJECTED'

/** FR-020. El staff solo usa `open | agreed | to_conciliate` (otra pestaña: 422). */
export type ConciliationTab = 'awaiting_me' | 'awaiting_other' | 'agreed' | 'open' | 'to_conciliate'

/** research R4: cantidad mayor que lo cargado; avisa, no bloquea. */
export type ConciliationWarning = 'ABOVE_LOADED' | (string & {})

export type ConciliationRejectionCode =
  | 'CONCILIATION_EXISTS'
  | 'CONCILIATION_CHANGED'
  | 'SAME_AS_REJECTED'
  | 'EVIDENCE_REQUIRED'
  | 'NOT_REQUIRING_CONCILIATION'
  | 'RECEPTION_NOT_CLOSED'

export type ConciliationRef = { id: number; name: string | null }

export type ConciliationRouteRef = { id: number; code: string | null }

/** Comparativo de un grupo tratamiento · gestor (contracts §1, copiado en §4 por FR-013). */
export type ConciliationGroupComparison = {
  group_id: number
  reception_uuid: string
  route: ConciliationRouteRef
  weighed_at: string | null
  receiving_branch: ConciliationRef
  treatment: ConciliationRef
  gestor: ConciliationRef
  carrier_organization: ConciliationRef
  receiving_organization: ConciliationRef
  mode: ConciliationMode
  loaded_weight_kg: string
  declared_unload_kg: string | null
  received_weight_kg: string | null
  discrepancy_kg: string | null
  discrepancy_percentage: string | null
  tolerance_percent: string | null
}

/** Fila de la pestaña `to_conciliate`: un grupo sin conciliación. */
export type ConciliationToConciliateRow = ConciliationGroupComparison & {
  can_open: boolean
}

export type ConciliationLastProposal = {
  quantity_kg: string
  organization: ConciliationRef
  created_at: string
}

/**
 * Fila de las demás pestañas: una conciliación. contracts §1 nombra la
 * "última propuesta (cantidad, organización, fecha)" sin fijar la llave; se
 * asume `last_proposal` (ver flag del T017).
 */
export type ConciliationListRow = ConciliationGroupComparison & {
  uuid: string
  reference_number: string
  status: ConciliationStatus
  status_name?: string | null
  awaiting_organization: ConciliationRef | null
  last_proposal: ConciliationLastProposal | null
  agreed_quantity_kg: string | null
}

export type ConciliationPage<T> = {
  data: T[]
  meta: { current_page: number; last_page: number; per_page: number; total: number }
}

/**
 * §1b (T025b): opciones de los filtros de la bandeja, sacadas solo de los
 * grupos visibles para el actor (FR-016).
 */
export type ConciliationFilterOptions = {
  counterpart_organizations: ConciliationRef[]
  receiving_branches: (ConciliationRef & { organization_id: number | null })[]
}

/** §2: comparativo + permisos para el formulario de apertura. */
export type ConciliationGroupDetail = ConciliationGroupComparison & {
  permissions: { can_open: boolean; can_register_single_party: boolean }
}

/** §2: o el comparativo, o la conciliación que ya existe (el frontend redirige). */
export type ConciliationGroupLookup =
  | { kind: 'group'; group: ConciliationGroupDetail }
  | { kind: 'existing'; conciliationUuid: string }

export type ConciliationEvidence = {
  id: number
  original_filename: string
  mime_type: string
  size_bytes: number
}

export type ConciliationActor = {
  user: string | null
  organization: ConciliationRef
}

export type ConciliationProposal = {
  uuid: string
  sequence: number
  quantity_kg: string
  reason: string
  status: ConciliationProposalStatus
  proposed_by: ConciliationActor
  created_at: string
  responded_by: ConciliationActor | null
  responded_at: string | null
  evidence: ConciliationEvidence[]
}

export type ConciliationTimelineEvent = {
  type: 'OPENED' | 'COUNTERED' | 'AGREED' | 'SINGLE_PARTY_AGREED'
  at: string
  user: string | null
  organization: string | null
  quantity_kg: string | null
}

/** §4: detalle (FR-021). */
export type ConciliationDetail = {
  uuid: string
  reference_number: string
  status: ConciliationStatus
  status_name: string | null
  mode: ConciliationMode
  group: ConciliationGroupComparison
  reception: { uuid: string; receiving_branch: ConciliationRef }
  route: ConciliationRouteRef
  manifest_unload: { id: number; number: string } | null
  carrier_organization: ConciliationRef
  receiving_organization: ConciliationRef
  awaiting_organization: ConciliationRef | null
  proposals: ConciliationProposal[]
  agreed_quantity_kg: string | null
  agreed_at: string | null
  agreed_by: ConciliationActor | null
  timeline: ConciliationTimelineEvent[]
  permissions: { can_accept: boolean; can_counter: boolean }
  /**
   * Spec 020 (T043, contracts §7, FR-023): distribución de pesos del descargue
   * de esta conciliación. Opcional: ausente en respuestas anteriores a la 020.
   */
  weight_distribution?: WeightDistributionSummary | null
}

/** Respuesta de abrir (§3) y contraproponer (§6). */
export type ConciliationMutationResult = {
  conciliation: ConciliationDetail
  warnings: ConciliationWarning[]
}

export type ConciliationRejection = {
  status: 409 | 422
  code: ConciliationRejectionCode | (string & {})
  message: string
  /** Solo en 409 `CONCILIATION_EXISTS`. */
  conciliation_uuid?: string
}
