'use client'

import { useCallback, useMemo, useState } from 'react'
import type {
  CollectionRouteDetail,
  CollectionRouteFlowType,
  CollectionRoutePendingRequest,
  CollectionRouteStopPayload,
} from 'app/features/admin/api'

/**
 * Spec 012 (US1, US3, US8, research R4/R10): estado del editor de un
 * recorrido, independiente de la librería de arrastre. Botones subir/bajar,
 * el número de posición y `@dnd-kit` llaman a la MISMA `moveStop(from, to)`
 * (D7), así se prueban igual en Vitest.
 *
 * La carga a bordo solo SUMA valores ya convertidos a kg/m³ por el backend
 * (`LoadMeasurementService`): no hay conversión de unidades en el cliente
 * (research R4). Mismo algoritmo que `CollectionRouteLoadCalculator.php`: sube
 * en cada recolección y baja en el descargue asignado (FR-004, FR-012). El
 * backend recalcula todo al guardar; esto es solo la vista previa al
 * reordenar sin ir al servidor.
 */

export type EditorItem = {
  transport_schedule_item_id: number | null
  waste_service_request_item_id: number
  waste: { id: number; name: string; code: string | null } | null
  scheduled_quantity: number
  container_quantity: number | null
  measurement_unit: { code: string } | null
  estimated_weight_kg: number | null
  estimated_volume_m3: number | null
  actual_quantity: number | null
  actual_weight_kg: number | null
  actual_volume_m3: number | null
}

export type EditorPickupStop = {
  key: string
  stop_type: 'PICKUP'
  stop_id: number | null
  transport_schedule_id: number | null
  service_request: { id: number; request_code: string; flow_type: CollectionRouteFlowType | null; is_exclusive_service: boolean }
  // Solo se conoce al agregar desde pendientes (cadena); el detalle no lo trae.
  gestor_organization_id: number | null
  generator: { id: number; legal_name: string } | null
  branch: { id: number; name: string; address?: string | null; locality?: { id: number; name: string } | null } | null
  pickup_window_start: string | null
  pickup_window_end: string | null
  leg_km: number | null
  execution_status: string | null
  not_collected_reason: string | null
  items: EditorItem[]
}

export type EditorUnloadStop = {
  key: string
  stop_type: 'UNLOAD'
  stop_id: number | null
  unload_branch: { id: number; name: string; organization_id: number | null } | null
  planned_arrival_at: string | null
  leg_km: number | null
  execution_status: string | null
  unload_request: { id: number; request_number: string; status?: { code: string; name: string } | null } | null
}

export type EditorStop = EditorPickupStop | EditorUnloadStop

export type StopLoad = {
  kg: number
  m3: number
  missingWeight: boolean
  missingVolume: boolean
  stopMissingWeight: boolean
  stopMissingVolume: boolean
  exceedsKg: boolean
  exceedsM3: boolean
}

export type Capacity = { kg: number | null; m3: number | null }

export function moveStop<T>(stops: T[], from: number, to: number): T[] {
  if (from === to || from < 0 || to < 0 || from >= stops.length || to >= stops.length) return stops
  const next = [...stops]
  const [moved] = next.splice(from, 1)
  next.splice(to, 0, moved as T)
  return next
}

export function removeStop(stops: EditorStop[], key: string): EditorStop[] {
  return stops.filter((stop) => stop.key !== key)
}

let newStopCounter = 0
function newKey(prefix: string): string {
  newStopCounter += 1
  return `${prefix}-new-${newStopCounter}`
}

/**
 * Agrega en lote (FR-009) los residuos elegidos de las solicitudes
 * pendientes. Una solicitud va una sola vez por recorrido (el backend lo
 * exige): si ya está, sus residuos nuevos se suman a esa recolección.
 */
export function addPickupsFromPending(
  stops: EditorStop[],
  requests: CollectionRoutePendingRequest[],
  selectedItemIds: number[]
): EditorStop[] {
  const selected = new Set(selectedItemIds)
  let next = [...stops]

  for (const request of requests) {
    const items: EditorItem[] = request.items
      .filter((item) => selected.has(item.id))
      .map((item) => ({
        transport_schedule_item_id: null,
        waste_service_request_item_id: item.id,
        waste: item.waste,
        scheduled_quantity: item.estimated_quantity,
        container_quantity: null,
        measurement_unit: item.measurement_unit,
        estimated_weight_kg: item.estimated_weight_kg,
        estimated_volume_m3: item.estimated_volume_m3,
        actual_quantity: null,
        actual_weight_kg: null,
        actual_volume_m3: null,
      }))
    if (items.length === 0) continue

    const existingIndex = next.findIndex(
      (stop) => stop.stop_type === 'PICKUP' && stop.service_request.id === request.id
    )
    if (existingIndex >= 0) {
      const existing = next[existingIndex] as EditorPickupStop
      const known = new Set(existing.items.map((item) => item.waste_service_request_item_id))
      next[existingIndex] = {
        ...existing,
        gestor_organization_id: existing.gestor_organization_id ?? request.gestor_organization_id,
        items: [...existing.items, ...items.filter((item) => !known.has(item.waste_service_request_item_id))],
      }
      continue
    }

    next = [
      ...next,
      {
        key: newKey('pickup'),
        stop_type: 'PICKUP',
        stop_id: null,
        transport_schedule_id: null,
        service_request: {
          id: request.id,
          request_code: request.request_code,
          flow_type: request.flow_type,
          is_exclusive_service: request.is_exclusive_service,
        },
        gestor_organization_id: request.gestor_organization_id,
        generator: request.generator,
        branch: request.branch
          ? { id: request.branch.id, name: request.branch.name, address: request.branch.address, locality: request.branch.locality }
          : null,
        pickup_window_start: null,
        pickup_window_end: null,
        leg_km: null,
        execution_status: null,
        not_collected_reason: null,
        items,
      },
    ]
  }

  return next
}

export function addUnloadStop(
  stops: EditorStop[],
  branch: { id: number; name: string; organization_id: number | null }
): EditorStop[] {
  return [
    ...stops,
    {
      key: newKey('unload'),
      stop_type: 'UNLOAD',
      stop_id: null,
      unload_branch: branch,
      planned_arrival_at: null,
      leg_km: null,
      execution_status: null,
      unload_request: null,
    },
  ]
}

function isCompatiblePlant(pickup: EditorPickupStop, unload: EditorUnloadStop, organizationId: number | null): boolean {
  const plantOrganizationId = unload.unload_branch?.organization_id ?? null
  // Sin datos de organización (p. ej. staff sin organización elegida) se
  // acepta y decide el backend al guardar.
  if (plantOrganizationId === null || organizationId === null) return true
  if (plantOrganizationId === organizationId) return true
  if (pickup.service_request.flow_type !== 'CHAIN') return false
  // El detalle no trae el Gestor de la cadena: se acepta y el backend decide.
  return pickup.gestor_organization_id === null || pickup.gestor_organization_id === plantOrganizationId
}

/** FR-004: clave del descargue asignado a cada recolección (o `null`). */
export function assignUnloads(stops: EditorStop[], organizationId: number | null): Record<string, string | null> {
  const result: Record<string, string | null> = {}
  stops.forEach((stop, index) => {
    if (stop.stop_type !== 'PICKUP') return
    const unload = stops
      .slice(index + 1)
      .find(
        (candidate): candidate is EditorUnloadStop =>
          candidate.stop_type === 'UNLOAD' && isCompatiblePlant(stop, candidate, organizationId)
      )
    result[stop.key] = unload?.key ?? null
  })
  return result
}

const round = (value: number) => Math.round(value * 1000) / 1000

export function computeLoads(
  stops: EditorStop[],
  organizationId: number | null,
  capacity: Capacity
): Record<string, StopLoad> {
  const assignment = assignUnloads(stops, organizationId)
  const buckets = new Map<string, { kg: number; m3: number; missingWeight: boolean; missingVolume: boolean }>()
  const result: Record<string, StopLoad> = {}

  for (const stop of stops) {
    let stopMissingWeight = false
    let stopMissingVolume = false

    if (stop.stop_type === 'PICKUP') {
      const counts = stop.execution_status !== 'NOT_COLLECTED' && stop.execution_status !== 'CANCELLED'
      const useActual = stop.execution_status === 'COLLECTED'
      const bucketKey = assignment[stop.key] ?? 'none'
      const bucket = buckets.get(bucketKey) ?? { kg: 0, m3: 0, missingWeight: false, missingVolume: false }

      for (const item of stop.items) {
        const kg = useActual ? item.actual_weight_kg : item.estimated_weight_kg
        const m3 = useActual ? item.actual_volume_m3 : item.estimated_volume_m3
        stopMissingWeight = stopMissingWeight || kg === null
        stopMissingVolume = stopMissingVolume || m3 === null
        if (!counts) continue
        bucket.kg += kg ?? 0
        bucket.m3 += m3 ?? 0
        bucket.missingWeight = bucket.missingWeight || kg === null
        bucket.missingVolume = bucket.missingVolume || m3 === null
      }
      buckets.set(bucketKey, bucket)
    } else {
      buckets.delete(stop.key)
    }

    const values = Array.from(buckets.values())
    const kg = round(values.reduce((sum, bucket) => sum + bucket.kg, 0))
    const m3 = round(values.reduce((sum, bucket) => sum + bucket.m3, 0))
    result[stop.key] = {
      kg,
      m3,
      missingWeight: values.some((bucket) => bucket.missingWeight),
      missingVolume: values.some((bucket) => bucket.missingVolume),
      stopMissingWeight,
      stopMissingVolume,
      exceedsKg: capacity.kg !== null && kg > capacity.kg,
      exceedsM3: capacity.m3 !== null && m3 > capacity.m3,
    }
  }

  return result
}

/** FR-032 / research R12: acumulado por parada, total y si es parcial. */
export function computeKm(
  stops: EditorStop[],
  returnLegKm: number | null
): { cumulative: Record<string, number | null>; total: number | null; isPartial: boolean } {
  let sum = 0
  let isPartial = stops.length === 0
  const cumulative: Record<string, number | null> = {}
  for (const stop of stops) {
    if (stop.leg_km === null) {
      isPartial = true
      cumulative[stop.key] = null
    } else {
      sum += stop.leg_km
      cumulative[stop.key] = Math.round(sum * 100) / 100
    }
  }
  if (returnLegKm !== null) sum += returnLegKm
  const hasAnyKm = stops.some((stop) => stop.leg_km !== null) || returnLegKm !== null
  return { cumulative, total: hasAnyKm ? Math.round(sum * 100) / 100 : null, isPartial }
}

export function stopsFromDetail(detail: CollectionRouteDetail): EditorStop[] {
  return detail.stops.map((stop): EditorStop => {
    if (stop.stop_type === 'UNLOAD') {
      return {
        key: `unload-${stop.id}`,
        stop_type: 'UNLOAD',
        stop_id: stop.id,
        unload_branch: stop.unload_branch,
        planned_arrival_at: stop.planned_arrival_at,
        leg_km: stop.leg_km,
        execution_status: stop.execution_status,
        unload_request: stop.unload_request,
      }
    }
    return {
      key: `pickup-${stop.transport_schedule_id ?? stop.id}`,
      stop_type: 'PICKUP',
      stop_id: stop.id,
      transport_schedule_id: stop.transport_schedule_id,
      service_request: stop.service_request ?? { id: 0, request_code: '', flow_type: null, is_exclusive_service: false },
      gestor_organization_id: null,
      generator: stop.generator,
      branch: stop.branch,
      pickup_window_start: stop.pickup_window_start,
      pickup_window_end: stop.pickup_window_end,
      leg_km: stop.leg_km,
      execution_status: stop.execution_status,
      not_collected_reason: stop.not_collected_reason,
      items: stop.items.map((item) => ({
        transport_schedule_item_id: item.id,
        waste_service_request_item_id: item.waste_service_request_item_id,
        waste: item.waste,
        scheduled_quantity: item.scheduled_quantity ?? 0,
        container_quantity: item.container_quantity,
        measurement_unit: item.measurement_unit,
        estimated_weight_kg: item.estimated_weight_kg,
        estimated_volume_m3: item.estimated_volume_m3,
        actual_quantity: item.actual_quantity,
        actual_weight_kg: item.actual_weight_kg,
        actual_volume_m3: item.actual_volume_m3,
      })),
    }
  })
}

/** El orden del arreglo ES el orden (el servidor asigna `stop_sequence`). */
export function toStopPayloads(stops: EditorStop[]): CollectionRouteStopPayload[] {
  return stops.map((stop): CollectionRouteStopPayload => {
    if (stop.stop_type === 'UNLOAD') {
      return {
        stop_type: 'UNLOAD',
        ...(stop.stop_id ? { id: stop.stop_id } : {}),
        unload_branch_id: stop.unload_branch?.id ?? 0,
        planned_arrival_at: stop.planned_arrival_at,
        leg_km: stop.leg_km,
      }
    }
    return {
      stop_type: 'PICKUP',
      ...(stop.transport_schedule_id ? { transport_schedule_id: stop.transport_schedule_id } : {}),
      service_request_id: stop.service_request.id,
      items: stop.items.map((item) => ({
        waste_service_request_item_id: item.waste_service_request_item_id,
        scheduled_quantity: item.scheduled_quantity,
        container_quantity: item.container_quantity,
      })),
      pickup_window_start: stop.pickup_window_start,
      pickup_window_end: stop.pickup_window_end,
      leg_km: stop.leg_km,
    }
  })
}

export function useCollectionRouteEditor({
  stops: initialStops,
  organizationId,
  capacity,
  returnLegKm = null,
}: {
  stops: EditorStop[]
  organizationId: number | null
  capacity: Capacity
  returnLegKm?: number | null
}) {
  const [stops, setStops] = useState<EditorStop[]>(initialStops)
  const [isDirty, setIsDirty] = useState(false)

  const change = useCallback((updater: (current: EditorStop[]) => EditorStop[]) => {
    setStops((current) => {
      const next = updater(current)
      if (next !== current) setIsDirty(true)
      return next
    })
  }, [])

  const reset = useCallback((next: EditorStop[]) => {
    setStops(next)
    setIsDirty(false)
  }, [])

  const loads = useMemo(() => computeLoads(stops, organizationId, capacity), [stops, organizationId, capacity])
  const assignment = useMemo(() => assignUnloads(stops, organizationId), [stops, organizationId])
  const km = useMemo(() => computeKm(stops, returnLegKm), [stops, returnLegKm])

  return {
    stops,
    isDirty,
    loads,
    assignment,
    km,
    reset,
    markDirty: () => setIsDirty(true),
    moveStop: (from: number, to: number) => change((current) => moveStop(current, from, to)),
    removeStop: (key: string) => change((current) => removeStop(current, key)),
    addPickups: (requests: CollectionRoutePendingRequest[], itemIds: number[]) =>
      change((current) => addPickupsFromPending(current, requests, itemIds)),
    addUnload: (branch: { id: number; name: string; organization_id: number | null }) =>
      change((current) => addUnloadStop(current, branch)),
    updateStop: (key: string, patch: Partial<EditorPickupStop> | Partial<EditorUnloadStop>) =>
      change((current) => current.map((stop) => (stop.key === key ? ({ ...stop, ...patch } as EditorStop) : stop))),
  }
}

/** Cabecera vigente de un recorrido, para un `PUT` que solo cambia paradas. */
export function headerPayloadFromDetail(detail: CollectionRouteDetail) {
  return {
    vehicle_id: detail.vehicle?.id ?? 0,
    transport_personnel_id: detail.driver?.id ?? 0,
    assistant_personnel_id: detail.assistant?.id ?? null,
    start_branch_id: detail.start_branch?.id ?? null,
    departure_at: detail.departure_at ?? '',
    planned_end_at: detail.planned_end_at,
    return_leg_km: detail.return_leg_km,
    observations: detail.observations,
  }
}
