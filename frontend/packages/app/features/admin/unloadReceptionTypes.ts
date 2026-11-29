// Spec 015 (T030, contracts/api.md §1–§4): recepción del descargue por
// totales (grupos tratamiento · gestor), su manifiesto de descargue (MDE) de
// recorrido con firmas y PDF, la tolerancia y los pendientes de Logística.
// Pesos en kg como string con 3 decimales (así los serializa el backend).
import type { ReceptionGroupHandling } from './receivedLotsTypes'
import type { WeightDistributionSummary } from './weightDistributionTypes'

export type UnloadReceptionStatus = 'OPEN' | 'DECLARED' | 'WEIGHED' | 'CLOSED'

/** PLATFORM: la planta opera en EcoLink y pesa; EXTERNAL: gestor de referencia (decisión 3). */
export type UnloadReceptionMode = 'PLATFORM' | 'EXTERNAL'

/** T029 (N3): quién registró el peso recibido; se deriva del modo. */
export type UnloadReceptionDeclaredBy = 'CARRIER' | 'PLANT'

export type UnloadReceptionRef = { id: number; name: string | null }

/** FR-004: residuo sin peso registrado al recoger (vista del transportador). */
export type UnloadReceptionItemWithoutWeight = {
  transport_schedule_item_id: number
  waste_name: string | null
  stop_sequence: number | null
}

/** US4 (T027): reparto proporcional ESTIMADO de un parcial (no es "la macro"). */
export type UnloadReceptionEstimatedSplit = {
  is_estimate: true
  items: Array<{
    transport_schedule_item_id: number
    loaded_weight_kg: string | null
    unloaded_weight_kg: string | null
    remaining_weight_kg: string | null
  }>
}

/**
 * Spec 019 (T032, contracts §7, FR-022): estado de la conciliación del grupo.
 * `null` si el grupo no requiere conciliación; `NONE` si la requiere y nadie
 * la abrió todavía.
 */
export type UnloadReceptionGroupConciliation = {
  status: 'NONE' | 'OPEN' | 'AGREED'
  uuid: string | null
  reference_number: string | null
  agreed_quantity_kg: string | null
}

/** Grupo común a las dos vistas (transportador y planta). */
export type UnloadReceptionGroupBase = {
  id: number
  treatment: UnloadReceptionRef
  gestor: UnloadReceptionRef
  waste_count: number
  generator_count: number
  loaded_weight_kg: string
  missing_weight_count: number
  declared_unload_kg: string | null
  partial_reason: string | null
  received_weight_kg: string | null
  discrepancy_kg: string | null
  discrepancy_percentage: string | null
  tolerance_percent: string | null
  requires_conciliation: boolean
  /** Spec 019 (contracts §7). Opcional: ausente en respuestas anteriores a la 019. */
  conciliation?: UnloadReceptionGroupConciliation | null
  /**
   * Spec 028 (contracts §1): Agrupado / Por residuo. Solo en el detalle de
   * planta y solo para el gestor del grupo y el staff; null en los listados
   * y en recepciones sin cerrar.
   */
  handling?: ReceptionGroupHandling | null
}

/** Vista del transportador (`UnloadReceptionResource::present()`). */
export type UnloadReceptionGroup = UnloadReceptionGroupBase & {
  items_without_weight: UnloadReceptionItemWithoutWeight[]
  remaining_kg: string | null
  remainder_kg: string
  estimated_split: UnloadReceptionEstimatedSplit | null
  pending_unload: boolean
}

/** FR-003: lo que va para otra planta (OTHER_PLANT) o remanente sin receptora (REMAINDER). */
export type UnloadReceptionStillOnBoard = {
  treatment: UnloadReceptionRef
  gestor: UnloadReceptionRef
  waste_count: number
  loaded_weight_kg: string
  missing_weight_count: number
  unload_stop_id: number | null
  reason: 'OTHER_PLANT' | 'REMAINDER' | (string & {})
}

export type UnloadReceptionReceipt = {
  id: number
  original_filename: string
  mime_type: string
  file_size_bytes: number
  uploaded_at: string | null
}

export type UnloadReceptionManifestRef = {
  id: number
  manifest_number: string
  status: { code: string; name: string } | null
}

export type UnloadReceptionCarrierPermissions = {
  can_declare: boolean
  can_weigh: boolean
  can_upload_receipt: boolean
  can_close: boolean
}

type UnloadReceptionCommon = {
  id: number
  /**
   * Spec 020 (contracts §1b): uuid público de la recepción, para "Solicitar
   * distribución" (`POST unload-receptions/{uuid}/weight-distribution`).
   */
  uuid: string
  status: UnloadReceptionStatus
  mode: UnloadReceptionMode
  version: number
  requires_conciliation: boolean
  received_weight_declared_by: UnloadReceptionDeclaredBy
  plant: { id: number; name: string }
  receiving_organization: { id: number; name: string }
  declared_at: string | null
  weighed_at: string | null
  closed_at: string | null
  manifest_unload: UnloadReceptionManifestRef | null
  /**
   * Spec 020 (T043, contracts §7, FR-023): estado de la distribución de pesos
   * del descargue. Opcional: ausente en respuestas anteriores a la 020.
   */
  weight_distribution?: WeightDistributionSummary | null
}

/** GET/POST `…/stops/{stop}/reception…` (contracts §1). */
export type UnloadReception = UnloadReceptionCommon & {
  groups: UnloadReceptionGroup[]
  still_on_board: UnloadReceptionStillOnBoard[]
  receipts: UnloadReceptionReceipt[]
  permissions: UnloadReceptionCarrierPermissions
}

/** Vista de la planta (contracts §2, FR-018): sin "sigue a bordo" ni residuos. */
export type PlantUnloadReception = UnloadReceptionCommon & {
  route: {
    /** Solo en `side=carrier`. */
    id?: number
    route_code: string | null
    carrier_name: string | null
    vehicle_plate: string | null
    driver_name: string | null
  }
  arrived_at: string | null
  groups: UnloadReceptionGroupBase[]
  /** Planta: `{ can_weigh, can_reweigh }`; en `side=carrier`, los del transportador. */
  permissions: { can_weigh?: boolean; can_reweigh?: boolean } & Partial<UnloadReceptionCarrierPermissions>
  /** Solo en `side=carrier`. */
  stop_id?: number
}

export type UnloadReceptionPage<T> = {
  data: T[]
  meta: { current_page: number; last_page: number; per_page: number; total: number }
}

/** GET `/unload-receptions/pending-unload` (contracts §4, FR-014b). */
export type PendingUnloadGroup = {
  group_id: number
  reception_id: number
  route: { id: number; route_code: string | null }
  stop_id: number
  plant: { id: number | null; name: string | null }
  treatment: UnloadReceptionRef
  gestor: UnloadReceptionRef
  remaining_kg: string | null
  partial_reason: string | null
  closed_at: string | null
}

export type DeclareUnloadGroupPayload = { id: number; declared_unload_kg: number; partial_reason?: string }
export type ReceivedWeightGroupPayload = { id: number; received_weight_kg: number }

/**
 * 422 de la recepción (contracts §1–§2) y de la salida del descargue
 * (`RECEPTION_NOT_CLOSED`, con `missing`).
 */
export type UnloadReceptionRejectionCode =
  | 'RECEPTION_NOT_OPEN'
  | 'RECEPTION_NOT_DECLARED'
  | 'RECEPTION_NOT_WEIGHED'
  | 'RECEPTION_NOT_CLOSED'
  | 'RECEPTION_DECLARED'
  | 'RECEPTION_EXISTS'
  | 'DECLARED_EXCEEDS_LOADED'
  | 'PARTIAL_REASON_REQUIRED'
  | 'GROUP_NOT_IN_RECEPTION'
  | 'GROUPS_MISSING'
  | 'RECEIPT_REQUIRED'
  | 'MANIFEST_SIGNED'
  | 'MANIFEST_NOT_SIGNED'
  | 'SAME_SIGNER'

export type ReceptionMissingStep = 'DECLARATION' | 'PLANT_WEIGHT' | 'SIGNATURES' | 'RECEIPT'

// ---- Manifiesto de descargue de un recorrido (MDE, contracts §2) ----------

export type ManifestUnloadSnapshotGroup = {
  treatment: { name: string | null }
  gestor: { legal_name: string | null }
  waste_count: number
  generator_count: number
  missing_weight_count: number
  loaded_weight_kg: string | null
  declared_unload_kg: string | null
  partial_reason: string | null
  received_weight_kg: string | null
  discrepancy_kg: string | null
  discrepancy_percentage: string | null
  tolerance_percent: string | null
  requires_conciliation: boolean
}

/** Instantánea congelada (`ManifestUnloadIssuer`): sin Generadores (D9/D10). */
export type ManifestUnloadSnapshot = {
  template_version?: string | number
  manifest_number: string
  plant: { name: string | null; address: string | null }
  receiving_organization: { legal_name: string | null; tax_id: string | null }
  carrier: { legal_name: string | null; tax_id: string | null }
  vehicle: { plate_number: string | null }
  driver: { full_name: string | null; document_type: string | null; document_number: string | null }
  route: { route_code: string | null }
  /** Aclaración 13: la receptora es la organización del recorrido. */
  receiver_is_carrier: boolean
  arrived_at: string | null
  weighed_at: string | null
  requires_conciliation: boolean
  groups: ManifestUnloadSnapshotGroup[]
  timezone?: string
}

export type RouteManifestUnloadSignatureRole = 'RECEIVER' | 'CARRIER'

export type RouteManifestUnloadSignature = {
  role: RouteManifestUnloadSignatureRole | (string & {})
  signer_name: string | null
  signer_capacity: string | null
  capture_mode: string | null
  signed_at: string | null
}

/** `ManifestUnloadPresenter::present()`: GET `/manifest-unloads/{id}` de un recorrido. */
export type RouteManifestUnload = {
  id: number
  manifest_number: string
  status: { code: string; name: string } | null
  version: number
  content_hash: string | null
  document_hash: string | null
  content: ManifestUnloadSnapshot | null
  signed_at: string | null
  retention_until: string | null
  has_pdf: boolean
  void: { reason: string | null; voided_at: string; voided_by: { id: number; name: string | null } | null } | null
  replaced_by: { id: number; manifest_number: string } | null
  replaces: { id: number; manifest_number: string } | null
  signatures: RouteManifestUnloadSignature[]
  permissions: { can_sign_receiver: boolean; can_sign_carrier: boolean }
}

/** Tolerancia (contracts §3). */
export type UnloadToleranceResult = { message?: string; unload_tolerance_percent: string | number | null }

/** `GET /my-organization/unload-tolerances` (contracts §3): una fila por rol con tolerancia. */
export type MyUnloadTolerance = {
  business_role_id: number
  code: string
  name: string
  unload_tolerance_percent: string | number | null
  can_edit: boolean
}
