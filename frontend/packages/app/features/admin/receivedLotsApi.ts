// ---- Spec 028: manejo de grupos recibidos y resumen de cantidades
// (contracts/api.md §1 y §5, "Detalles de la implementación"). Mismo patrón
// que `treatmentExecutionsApi.ts`: `apiFetch` compartido (RN-181: cookie de
// sesión + ciclo CSRF en los POST/PUT).
//
// Errores (api-client.ts): 409 -> `ConflictError` (`HANDLING_CHANGED`); 422
// con `code` -> `ApiValidationError` (`HANDLING_LOCKED`, `NAME_REQUIRED` con
// `proposed_name`, `STAGE_NOT_CORRECTABLE` con `process`, `REASON_REQUIRED`);
// 403 -> `ForbiddenError`; 404 (inexistente o ajeno, idéntico) -> `NotFoundError`.
import { ApiValidationError, ConflictError, apiFetch } from '../../lib/api-client'
import type {
  CorrectLoadedQuantityParams,
  CorrectedLoadedQuantity,
  CorrectWasteQuantityParams,
  CorrectedWasteQuantities,
  QuantityHistoryEntry,
  ReceivedLotRejection,
  ReceptionGroupHandling,
  UpdateReceptionGroupHandlingParams,
} from './receivedLotsTypes'

const ADMIN = '/api/admin'

function segment(value: string | number): string {
  return encodeURIComponent(String(value))
}

// §1 (FR-001–FR-003): elegir Agrupado / Por residuo y nombrar el agrupado.
export async function updateReceptionGroupHandling(id: number, params: UpdateReceptionGroupHandlingParams): Promise<ReceptionGroupHandling> {
  const payload: Record<string, unknown> = { expected_version: params.expected_version, mode: params.mode }
  if (params.mode === 'GROUPED' && params.grouped_name !== undefined) payload.grouped_name = params.grouped_name
  const body = await apiFetch<{ data: ReceptionGroupHandling }>(`${ADMIN}/reception-group-handlings/${segment(id)}`, {
    method: 'PUT',
    body: JSON.stringify(payload),
  })
  return body.data
}

// §5 (FR-023, FR-025): historial del residuo de la solicitud (el gestor solo recibe sus etapas).
export async function listItemQuantityHistory(itemId: number): Promise<QuantityHistoryEntry[]> {
  const body = await apiFetch<{ data: QuantityHistoryEntry[] }>(`${ADMIN}/service-request-items/${segment(itemId)}/quantity-history`)
  return body.data ?? []
}

// §5 (FR-020): historial del lote recibido (gestor dueño y staff).
export async function listLotQuantityHistory(lotUuid: string): Promise<QuantityHistoryEntry[]> {
  const body = await apiFetch<{ data: QuantityHistoryEntry[] }>(`${ADMIN}/received-lots/${segment(lotUuid)}/quantity-history`)
  return body.data ?? []
}

// §5 (FR-024): corrección a mano con motivo (inicial, cargada, descargada, conciliada).
export async function correctWasteQuantity(itemId: number, params: CorrectWasteQuantityParams): Promise<CorrectedWasteQuantities> {
  const body = await apiFetch<{ data: CorrectedWasteQuantities }>(`${ADMIN}/service-request-items/${segment(itemId)}/quantity-corrections`, {
    method: 'POST',
    body: JSON.stringify({ stage: params.stage, value_kg: params.value_kg, reason: params.reason }),
  })
  return body.data
}

function stopItemPath(routeId: number, stopId: number, scheduleItemId: number, action: string): string {
  return `${ADMIN}/collection-routes/${segment(routeId)}/stops/${segment(stopId)}/items/${segment(scheduleItemId)}/${action}`
}

// Clarification 21 (FR-024): el transportador corrige la cargada desde la
// parada de recolección (`scheduleItemId` = `transport_schedule_item_id`).
// 403 sin permiso, sin rol ADMINISTRADOR (salvo staff) o fuera del
// recorrido; 404 parada o ítem ajeno; 422 por campo y `REASON_REQUIRED`.
export async function correctLoadedQuantity(
  routeId: number,
  stopId: number,
  scheduleItemId: number,
  params: CorrectLoadedQuantityParams
): Promise<CorrectedLoadedQuantity> {
  const body = await apiFetch<{ data: CorrectedLoadedQuantity }>(stopItemPath(routeId, stopId, scheduleItemId, 'loaded-correction'), {
    method: 'POST',
    body: JSON.stringify({ value_kg: params.value_kg, reason: params.reason }),
  })
  return body.data
}

// Clarification 21: historial de la etapa LOADED del ítem de la parada.
export async function listLoadedQuantityHistory(routeId: number, stopId: number, scheduleItemId: number): Promise<QuantityHistoryEntry[]> {
  const body = await apiFetch<{ data: QuantityHistoryEntry[] }>(stopItemPath(routeId, stopId, scheduleItemId, 'loaded-history'))
  return body.data ?? []
}

/** 409/422 con `code` -> forma única para las pantallas; `null` si no trae código. */
export function receivedLotRejectionOf(error: unknown): ReceivedLotRejection | null {
  if (error instanceof ApiValidationError) {
    const code = error.body?.code
    if (typeof code !== 'string' || code === '') return null
    const proposed = error.body?.proposed_name
    const process = error.body?.process
    return {
      status: 422,
      code,
      message: Object.values(error.errors)[0]?.[0] ?? error.message,
      ...(typeof proposed === 'string' && proposed !== '' ? { proposed_name: proposed } : {}),
      ...(typeof process === 'string' && process !== '' ? { process } : {}),
    }
  }
  if (error instanceof ConflictError) {
    const code = error.code
    if (!code) return null
    return { status: 409, code, message: error.message }
  }
  return null
}
