// Spec 028 "Residuo agrupado, resumen de cantidades por etapa y certificación
// desde lo tratado" (contracts/api.md §1 y §5, "Detalles de la
// implementación (backend, 2026-11-28)"). Formas espejo del contrato real;
// cantidades en kg como string con 3 decimales.

// ---- §1 Manejo de un grupo recibido (FR-001–FR-003, FR-016) -----------------

/** FR-001: Agrupado (un solo residuo) o Por residuo. */
export type ReceptionGroupHandlingMode = 'GROUPED' | 'PER_WASTE'

export const RECEPTION_GROUP_HANDLING_LABEL: Record<ReceptionGroupHandlingMode, string> = {
  GROUPED: 'Agrupado',
  PER_WASTE: 'Por residuo',
}

/** Lote recibido: el agrupado o cada residuo del grupo. */
export type ReceivedLotKind = 'GROUPED' | 'PER_WASTE'

export type ReceptionGroupLot = {
  uuid: string
  kind: ReceivedLotKind
  /** El nombre del agrupado, o el residuo si es Por residuo. */
  name: string | null
  unloaded_kg: string | null
  conciliated_kg: string | null
  treated_kg: string | null
  certified_kg: string | null
}

/**
 * `handling` de cada grupo en `GET unload-receptions/{id}` (solo el detalle de
 * planta, solo para el gestor del grupo y el staff; `null` en los listados).
 */
export type ReceptionGroupHandling = {
  /** Para el PUT. */
  id: number
  mode: ReceptionGroupHandlingMode
  suggested_mode: ReceptionGroupHandlingMode
  grouped_name: string | null
  /** "Agrupado {tratamiento} · {número MDE}", para precargar el nombre. */
  proposed_name: string | null
  version: number
  /** FR-003 + FR-016: elegir el modo; false si hay movimiento o si el actor no puede elegir. */
  can_change: boolean
  /** Renombrar el agrupado (también con movimiento). Opcional: respuestas anteriores. */
  can_rename?: boolean
  /** Por qué ya no se puede cambiar el modo; null si no hay movimiento. */
  locked_reason: string | null
  lots: ReceptionGroupLot[]
}

export type UpdateReceptionGroupHandlingParams = {
  expected_version: number
  mode: ReceptionGroupHandlingMode
  /** Obligatorio en GROUPED (422 `NAME_REQUIRED`). */
  grouped_name?: string | null
}

// ---- §5 Resumen de cantidades (FR-019–FR-025) -------------------------------

/** Etapas del resumen, en el orden del proceso. */
export type QuantityStage = 'INITIAL' | 'LOADED' | 'UNLOADED' | 'CONCILIATED' | 'DISTRIBUTED' | 'TREATED' | 'CERTIFIED'

export const QUANTITY_STAGES: QuantityStage[] = ['INITIAL', 'LOADED', 'UNLOADED', 'CONCILIATED', 'DISTRIBUTED', 'TREATED', 'CERTIFIED']

export const QUANTITY_STAGE_LABEL: Record<QuantityStage, string> = {
  INITIAL: 'Inicial',
  LOADED: 'Cargada',
  UNLOADED: 'Descargada',
  CONCILIATED: 'Conciliada',
  DISTRIBUTED: 'Distribuida',
  TREATED: 'Tratada',
  CERTIFIED: 'Certificada',
}

/** Etapa → clave de `quantities`. */
export const QUANTITY_STAGE_KEY = {
  INITIAL: 'initial_kg',
  LOADED: 'loaded_kg',
  UNLOADED: 'unloaded_kg',
  CONCILIATED: 'conciliated_kg',
  DISTRIBUTED: 'distributed_kg',
  TREATED: 'treated_kg',
  CERTIFIED: 'certified_kg',
} as const satisfies Record<QuantityStage, string>

export type QuantityKey = (typeof QUANTITY_STAGE_KEY)[QuantityStage]

/**
 * Solo las claves que ve el actor (generador, matriz, Subgestor y staff: las
 * 7; el gestor del residuo: las 5 desde `unloaded_kg`; los demás: `{}`).
 * Una clave presente con `null` = la etapa todavía no ocurre.
 */
export type WasteQuantities = Partial<Record<QuantityKey, string | null>>

/** FR-024: solo estas etapas se corrigen a mano. */
export type CorrectableQuantityStage = 'INITIAL' | 'LOADED' | 'UNLOADED' | 'CONCILIATED'

/** Etapas visibles (claves presentes), en el orden del proceso. */
export function visibleQuantityStages(quantities: WasteQuantities | null | undefined): QuantityStage[] {
  if (!quantities) return []
  return QUANTITY_STAGES.filter((stage) => QUANTITY_STAGE_KEY[stage] in quantities)
}

/** `waste_quantity_events.source`. */
export type QuantitySource =
  | 'SERVICE_REQUEST'
  | 'COLLECTION'
  | 'RECEPTION_CLOSE'
  | 'CONCILIATION'
  | 'DISTRIBUTION_CONFIRM'
  | 'DISTRIBUTION_ANNUL'
  | 'TREATMENT'
  | 'BALANCE_CLOSURE'
  | 'CERTIFICATE_ISSUE'
  | 'CERTIFICATE_REVOKE'
  | 'HANDLING_CHANGE'
  | 'MANUAL'
  | 'BACKFILL'

export const QUANTITY_SOURCE_LABEL: Record<QuantitySource, string> = {
  SERVICE_REQUEST: 'Solicitud',
  COLLECTION: 'Recolección',
  RECEPTION_CLOSE: 'Cierre del descargue',
  CONCILIATION: 'Conciliación',
  DISTRIBUTION_CONFIRM: 'Distribución confirmada',
  DISTRIBUTION_ANNUL: 'Distribución anulada',
  TREATMENT: 'Tratamiento',
  BALANCE_CLOSURE: 'Cierre de saldo',
  CERTIFICATE_ISSUE: 'Emisión del certificado',
  CERTIFICATE_REVOKE: 'Revocación del certificado',
  HANDLING_CHANGE: 'Cambio entre Agrupado y Por residuo',
  MANUAL: 'Corrección manual',
  BACKFILL: 'Carga inicial',
}

/** Un origen que la web no conoce se muestra tal cual. */
export function quantitySourceLabel(source: string): string {
  return QUANTITY_SOURCE_LABEL[source as QuantitySource] ?? source
}

/** FR-023: un cambio del historial. `user` null si es de otra organización (o del sistema). */
export type QuantityHistoryEntry = {
  stage: QuantityStage | 'DELIVERED' | (string & {})
  old_kg: string | null
  new_kg: string | null
  source: QuantitySource | (string & {})
  reason: string | null
  user: { name: string | null } | null
  /**
   * true = alguien de otra organización (no se muestra el nombre); false con
   * `user` null = el sistema o la carga inicial. Opcional: respuestas anteriores.
   */
  user_hidden?: boolean
  created_at: string | null
}

export type CorrectWasteQuantityParams = {
  stage: CorrectableQuantityStage
  /** 0–999.999.999,999, 3 decimales. */
  value_kg: number
  reason: string
}

/** Respuesta de la corrección. */
export type CorrectedWasteQuantities = {
  id: number
  quantities: WasteQuantities
  can_correct: CorrectableQuantityStage[]
}

/** Códigos de §1 y §5. */
export type ReceivedLotRejectionCode = 'HANDLING_CHANGED' | 'HANDLING_LOCKED' | 'NAME_REQUIRED' | 'STAGE_NOT_CORRECTABLE' | 'REASON_REQUIRED'

export type ReceivedLotRejection = {
  status: 409 | 422
  code: ReceivedLotRejectionCode | (string & {})
  message: string
  /** `NAME_REQUIRED`. */
  proposed_name?: string
  /** `STAGE_NOT_CORRECTABLE`: la etapa pedida. */
  process?: string
}

// ---- Clarification 21: cargada desde la parada de recolección -----------------

export type CorrectLoadedQuantityParams = { value_kg: number; reason: string }

/** `POST …/items/{scheduleItem}/loaded-correction` → `{data}`. */
export type CorrectedLoadedQuantity = { transport_schedule_item_id: number; loaded_kg: string | null }
