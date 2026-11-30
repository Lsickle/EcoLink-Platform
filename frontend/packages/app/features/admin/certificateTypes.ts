// Spec 021 (T019, T028; contracts/api.md §1–§8): certificados de tratamiento
// y disposición final. Pesos en kg como string con 3 decimales (así los
// serializa el backend, igual que las specs 015, 019 y 020). Fechas de
// tratamiento como `YYYY-MM-DD`.

/** Clarification 7: solo tres estados en el motor de workflow (`CERTIFICATE`). */
export type CertificateStatusCode = 'DRAFT' | 'ISSUED' | 'REVOKED'

/**
 * Entrega al generador (research: fuera del motor). NULL en borrador. Sin
 * Subgestor, al emitir pasa a AVAILABLE; con Subgestor, a PENDING_ENABLEMENT.
 */
export type CertificateDeliveryStatus = 'AVAILABLE' | 'PENDING_ENABLEMENT' | 'RETAINED' | 'CORRECTION_REQUESTED'

export type CertificatePerspective = 'GESTOR' | 'SUBGESTOR' | 'GENERATOR' | 'PARENT' | 'STAFF'

/** §1 `meta.perspective`: la principal del actor (incluye el transportador con descargues externos). */
export type CertificateInboxPerspective = CertificatePerspective | 'TRANSPORTER'

/**
 * §1: pestañas por perspectiva. Una organización con varias perspectivas ve
 * la UNIÓN (las llaves de `meta.counts`, en su orden).
 */
export type GestorCertificateTab = 'drafts' | 'issued' | 'correction' | 'revoked'
export type SubgestorCertificateTab = 'to_enable' | 'retained' | 'enabled' | 'correction' | 'revoked'
/** `third_party` en solo lectura para el generador y la matriz. */
export type GeneratorCertificateTab = 'available' | 'revoked' | 'third_party'
export type TransporterCertificateTab = 'third_party'
export type StaffCertificateTab = 'drafts' | 'issued' | 'revoked'

export type CertificateTab =
  | GestorCertificateTab
  | SubgestorCertificateTab
  | GeneratorCertificateTab
  | TransporterCertificateTab
  | StaffCertificateTab

/**
 * Pestañas por perspectiva (§1, espejo de `CertificateInboxQuery::TABS_BY_PERSPECTIVE`).
 * Referencia y respaldo: la bandeja toma las pestañas visibles de las llaves
 * de `meta.counts` (la unión de las perspectivas del actor), no de aquí.
 */
export const CERTIFICATE_TABS_BY_PERSPECTIVE = {
  GESTOR: ['drafts', 'issued', 'correction', 'revoked'],
  SUBGESTOR: ['to_enable', 'retained', 'enabled', 'correction', 'revoked'],
  GENERATOR: ['available', 'revoked', 'third_party'],
  PARENT: ['available', 'revoked', 'third_party'],
  STAFF: ['drafts', 'issued', 'revoked'],
  TRANSPORTER: ['third_party'],
} as const satisfies Record<CertificatePerspective | 'TRANSPORTER', readonly CertificateTab[]>

/** Códigos de rechazo (409/422 con `code`) de §3–§7. */
export type CertificateRejectionCode =
  | 'CERTIFICATE_CHANGED'
  | 'NOT_DRAFT'
  | 'UNKNOWN_ITEM'
  | 'INCOMPLETE_DATES'
  /** Spec 025 (FR-011, contracts §10): hay residuos sin tratar. */
  | 'TREATMENT_PENDING'
  | 'INVALID_SIGNATURE'
  | 'INVALID_DELIVERY_STATE'
  | 'NOT_ISSUED'
  /** Spec 029 (contracts §1): la casilla ya está firmada. */
  | 'SLOT_ALREADY_SIGNED'
  /** Spec 029: fuentes anuladas o sin confirmar (también en una firma parcial). */
  | 'SOURCES_NOT_CONFIRMED'
  /** Spec 029 (Clarification 14): 409, cambiaron fechas o método; las firmas de otro contenido se descartaron. */
  | 'SIGNED_CONTENT_CHANGED'
  /** Spec 029 (Clarification 15): la persona del usuario no tiene nombre y documento. */
  | 'SIGNER_IDENTITY_REQUIRED'
  /** Spec 029: el trazo guardado de una casilla falta o no coincide (`slots` quedan libres). */
  | 'SIGNATURE_TRACE_INVALID'

/** §8: códigos de la carga del certificado del tercero. */
export type ThirdPartyCertificateRejectionCode = 'NOT_EXTERNAL' | 'NOT_READY' | 'REASON_REQUIRED'

export type CertificateRef = { id: number; name: string | null }

export type CertificateServiceRequestRef = { uuid: string; code: string | null }

export type CertificateItemSource = {
  reception_uuid: string
  route_code: string | null
  quantity_kg: string
}

export type CertificateItem = {
  id: number
  waste: { id: number; name: string | null; streams: string | null; hazard: string | null }
  quantity_kg: string
  treatment: CertificateRef
  disposal_method: string | null
  /** Mínimo para `treated_from` (no antes de la primera recepción). */
  first_received_on: string | null
  treated_from: string | null
  treated_until: string | null
  sources: CertificateItemSource[]
  /**
   * Spec 025 (FR-012, contracts §10): fechas y métodos tomados de los
   * tratamientos finalizados del residuo, en solo lectura.
   */
  treatment_summary?: CertificateTreatmentSummary | null
}

/**
 * Spec 028 (FR-012, contracts §3): de qué lote (agrupado o residuo) sale el
 * ítem, cuánto necesita, cuánto tratado disponible tiene y cuánto falta. En
 * un emitido `needed_kg` = lo comprometido y `available_kg` = null.
 */
export type CertificateLotNeed = {
  lot_uuid: string | null
  kind: 'GROUPED' | 'PER_WASTE' | null
  name: string | null
  needed_kg: string
  available_kg: string | null
  missing_kg: string
  /**
   * Clarification 19 (solo en emitidos): kilos respaldados como "emitido
   * antes de Tratamientos" (migración); `0.000` si no hay.
   */
  legacy_kg?: string
}

/** Spec 025 (contracts §10) + spec 028 (contracts §3): resumen de tratamiento de un ítem. */
export type CertificateTreatmentSummary = {
  /**
   * Spec 028: solo para el gestor emisor y el staff; vacío para generador,
   * Subgestor y matriz (el disponible de un agrupado suma kilos de otros
   * generadores, SC-005). Opcional: ausente en respuestas anteriores a la 028.
   */
  lots?: CertificateLotNeed[]
  /** Spec 028 (FR-008): el disponible alcanza en todos sus lotes. */
  ready?: boolean
  /** Primera fecha de inicio (`YYYY-MM-DD`). */
  treated_from: string | null
  /** Última fecha de fin (`YYYY-MM-DD`). */
  treated_until: string | null
  /** Métodos aplicados distintos (FR-012, US3 escenario 4). */
  methods: string[]
  /** Solo para el gestor emisor y el staff; vacío para generador, Subgestor y matriz. */
  executions: Array<{ uuid: string; code: string | null }>
  /** Spec 028: lo que falta (alias de la 025). */
  balance_kg: string
  /** Spec 028: alias de `ready`. */
  is_treated: boolean
}

/** Spec 025 (contracts §10): residuo con saldo en el 422 `TREATMENT_PENDING` al emitir. */
export type CertificatePendingTreatment = {
  /** Ítem del certificado (hallazgo del code review); si falta, se empareja por residuo. */
  item_id?: number
  /** Contrato final: `{id, name}`; el texto suelto se sigue aceptando. */
  waste: string | { id?: number; name: string | null } | null
  generator: string | { id?: number; name: string | null } | null
  balance_kg: string | number
}

export type CertificateTimelineEventType =
  | 'DRAFT_CREATED'
  | 'DRAFT_SAVED'
  | 'ISSUED'
  | 'ENABLED'
  | 'RETAINED'
  | 'CORRECTION_REQUESTED'
  | 'CORRECTION_ANSWERED'
  | 'REVOKED'
  | 'NEW_VERSION'
  | 'DOWNLOADED'

export type CertificateTimelineEvent = {
  type: CertificateTimelineEventType
  at: string
  user: { name: string | null } | null
  organization: { name: string | null } | null
  /** Las notas de retención/corrección solo llegan al gestor, Subgestor y staff. */
  detail: { note?: string | null } & Record<string, unknown>
}

export type CertificatePermissions = {
  edit: boolean
  sign: boolean
  enable: boolean
  retain: boolean
  request_correction: boolean
  answer_correction: boolean
  revoke: boolean
  download: boolean
}

/**
 * §2: el contrato deja `signer` como `null` en borrador sin fijar su forma
 * emitida; se tipan los campos que §4 envía (ver flag del T019).
 */
export type CertificateSigner = {
  name: string | null
  document_type?: string | null
  document_number?: string | null
  signed_at?: string | null
}

/** Spec 029 (Clarification 1): casillas de firma del gestor, en este orden. */
export type CertificateSignatureSlot = 'OPERATIONS' | 'PLANT_DIRECTION' | 'LOGISTICS'

export const CERTIFICATE_SIGNATURE_SLOTS: CertificateSignatureSlot[] = ['OPERATIONS', 'PLANT_DIRECTION', 'LOGISTICS']

export const CERTIFICATE_SIGNATURE_SLOT_LABEL: Record<CertificateSignatureSlot, string> = {
  OPERATIONS: 'Operaciones',
  PLANT_DIRECTION: 'Dirección de planta',
  LOGISTICS: 'Logística',
}

/** Spec 029 (contracts §2): una casilla de firma del certificado. */
export type CertificateSlotSignature = {
  slot: CertificateSignatureSlot
  label: string
  signed: boolean
  /** `document` = tipo y número ("CC 1020304050"). */
  signer: { name: string | null; document: string | null } | null
  signed_at: string | null
  /** El actor puede firmar esa casilla ahora. */
  can_sign: boolean
}

/** §2: detalle. */
export type CertificateDetail = {
  uuid: string
  certificate_code: string | null
  status: { code: CertificateStatusCode; name: string }
  delivery_status: CertificateDeliveryStatus | null
  /** Bloqueo optimista (`expected_version`). */
  version: number
  /** Versión del certificado (1, 2… tras revocar). */
  version_number: number
  service_request: CertificateServiceRequestRef
  generator: CertificateRef
  branch: CertificateRef
  gestor: CertificateRef
  subgestor: CertificateRef | null
  items: CertificateItem[]
  issued_at: string | null
  /** Spec 029: firma única solo en los emitidos antes de la 029 (en los nuevos, `null`). */
  signer: CertificateSigner | null
  /** Spec 029: huella del contenido del borrador; se manda al firmar (`content_hash`). */
  content_hash?: string | null
  /**
   * Spec 029 (contracts §2): las tres casillas, en orden Operaciones,
   * Dirección de planta y Logística. `[]` en los emitidos antes de la 029.
   * Opcional para respuestas anteriores.
   */
  signatures?: CertificateSlotSignature[]
  replaces: { uuid: string; certificate_code: string | null } | null
  /**
   * §7: el borrador nuevo tras revocar. Null si la solicitud aún no está
   * lista (el borrador se genera cuando vuelva a estarlo).
   */
  replaced_by: { uuid: string } | null
  timeline: CertificateTimelineEvent[]
  permissions: CertificatePermissions
}

/** §1: fila de la bandeja (`service_request.id` para el filtro por solicitud). */
export type CertificateRow = {
  uuid: string
  certificate_code: string | null
  status: { code: CertificateStatusCode; name: string }
  delivery_status: CertificateDeliveryStatus | null
  version_number: number
  service_request: CertificateServiceRequestRef & { id: number }
  generator: CertificateRef
  branch: CertificateRef
  gestor: CertificateRef
  subgestor: CertificateRef | null
  waste_count: number
  total_kg: string
  issued_at: string | null
  perspective: CertificatePerspective
  /** Spec 029 (contracts §3): casillas ya firmadas de un borrador (`[]` en emitidos). */
  signed_slots?: CertificateSignatureSlot[]
  /** Spec 028 (FR-012): solo en `drafts`, el borrador ya se puede emitir. */
  ready_to_issue?: boolean
}

export type CertificateInboxPage = {
  data: CertificateRow[]
  meta: {
    current_page: number
    last_page: number
    per_page: number
    total: number
    /**
     * Una llave por pestaña visible (la unión de las perspectivas del actor),
     * en el orden en que se muestran.
     */
    counts: Partial<Record<CertificateTab, number>>
    /** La principal del actor (la primera de `perspectives`). */
    perspective?: CertificateInboxPerspective
    /** Todas las perspectivas del actor, la principal primero. */
    perspectives?: CertificateInboxPerspective[]
    /** Spec 028 (B6): con `ready_to_issue=1`, cuántos borradores recientes se evalúan como máximo. */
    ready_to_issue_limit?: number
    /** Spec 028 (B6): hay más borradores que el límite; el filtro no los evaluó todos. */
    ready_to_issue_truncated?: boolean
  }
}

/**
 * §1 fila de la pestaña `third_party` (T040; `ThirdPartyInboxQuery::present`):
 * una por solicitud. Transportador: por certificado del tercero y ya
 * subidos; generador/matriz: solo con certificado del tercero vigente y
 * `can_upload` false.
 */
export type ThirdPartyInboxRow = {
  service_request: { id: number; uuid: string; code: string | null }
  generator: CertificateRef
  branch: CertificateRef
  /** Gestores externos de los descargues de la solicitud; con certificado vigente o no. */
  external_gestors: Array<CertificateRef & { has_current_certificate: boolean }>
  /** Última carga de un certificado del tercero (ISO), o null si ninguno. */
  last_uploaded_at: string | null
  /** El actor puede subir (y reemplazar) certificados del tercero en esta solicitud. */
  can_upload: boolean
}

export type ThirdPartyInboxPage = Omit<CertificateInboxPage, 'data'> & { data: ThirdPartyInboxRow[] }

/** §1b: opciones de los filtros, solo de lo visible para el actor. */
export type CertificateFilterOptions = {
  generators: CertificateRef[]
  branches: Array<CertificateRef & { generator_id: number | null }>
  wastes: CertificateRef[]
}

/** §1. En `third_party` solo aplican `generator_id`, `branch_id` y los de solicitud. */
export type CertificateInboxFilters = {
  generator_id?: number
  branch_id?: number
  service_request_id?: number
  /** Código exacto de la solicitud (alternativa a `service_request_id`). */
  service_request_code?: string
  waste_id?: number
  /** `YYYY-MM-DD`. */
  from?: string
  to?: string
}

/** §1: sin `tab`, el backend usa la primera pestaña de la perspectiva del actor. */
export type ListCertificatesParams = {
  tab?: CertificateTab
  page?: number
  /** Spec 028 (FR-012): solo en `drafts`, los listos para emitir (`ready_to_issue=1`). */
  ready_to_issue?: boolean
} & CertificateInboxFilters

/** §3: ítem editable del borrador. */
export type CertificateDraftItemInput = {
  id: number
  disposal_method: string | null
  treated_from: string | null
  treated_until: string | null
}

export type SaveCertificateDraftParams = {
  expected_version: number
  items: CertificateDraftItemInput[]
}

/** §4: firma en pantalla como data URL PNG. */
export type IssueCertificateParams = {
  expected_version: number
  /** Spec 029 (contracts §1): la casilla que se firma. */
  slot: CertificateSignatureSlot
  signature: string
  /**
   * Spec 029: huella del contenido que se ve al firmar (viene en el detalle del
   * borrador). Aún no documentada en el contrato: solo viaja si llega.
   */
  content_hash?: string
}

/** §6. */
export type EnableCertificateParams = { expected_version: number }
/** §6: `note` obligatoria (retener, pedir y responder corrección). */
export type CertificateNoteParams = { expected_version: number; note: string }
/** §7: `reason` 1–2000. */
export type RevokeCertificateParams = { expected_version: number; reason: string }

/** Errores por ítem: `errors["items.N.campo"]` -> `{ N: { campo: primer mensaje } }`, N = índice en `items` enviados. */
export type CertificateItemErrors = Record<number, Record<string, string>>

export type CertificateRejection = {
  status: 409 | 422
  code: CertificateRejectionCode | ThirdPartyCertificateRejectionCode | (string & {})
  message: string
  /** Solo en 422 `INCOMPLETE_DATES`: ids de los ítems sin fechas completas. */
  incomplete_items?: number[]
  /** Errores por ítem que vengan junto al código. */
  item_errors?: CertificateItemErrors
  /** Spec 025: solo en 422 `TREATMENT_PENDING`, los residuos sin tratar con su saldo. */
  pending?: CertificatePendingTreatment[]
  /** Spec 028 (FR-008): solo en 422 `TREATMENT_PENDING`, los lotes que no alcanzan. */
  missing?: CertificateLotNeed[]
  /** Spec 029: casillas afectadas (`SIGNED_CONTENT_CHANGED`, `SIGNATURE_TRACE_INVALID`). */
  slots?: CertificateSignatureSlot[]
}

/** §5 y §8: binario y su nombre (Content-Disposition). */
export type CertificateFile = { blob: Blob; filename: string }

// ---- §8: certificado del tercero (US5) --------------------------------------

/** §8 GET: una versión del certificado del tercero (la vigente primero, por gestor externo). */
export type ThirdPartyCertificate = {
  uuid: string
  external_gestor: CertificateRef
  external_certificate_number: string
  external_issued_on: string
  external_gestor_name: string
  is_current: boolean
  replacement_reason: string | null
  uploaded_by: { name: string | null } | null
  created_at: string | null
  permissions: { replace: boolean; download: boolean }
}

export type UploadThirdPartyCertificateParams = {
  external_gestor_organization_id: number
  file: File
  external_certificate_number: string
  /** `YYYY-MM-DD`, ≤ hoy. */
  external_issued_on: string
  external_gestor_name: string
  /** Obligatorio al reemplazar uno vigente (`REASON_REQUIRED`). */
  replacement_reason?: string
}
