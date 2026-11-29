import { act, renderHook } from '@testing-library/react'
import { describe, expect, test } from 'vitest'
import {
  addPickupsFromPending,
  addUnloadStop,
  assignUnloads,
  computeKm,
  computeLoads,
  moveStop,
  removeStop,
  stopsFromDetail,
  toStopPayloads,
  useCollectionRouteEditor,
  type EditorStop,
} from './useCollectionRouteEditor'
import type { CollectionRouteDetail, CollectionRoutePendingRequest } from 'app/features/admin/api'

const OWN_ORG = 31

function pending(overrides: Partial<CollectionRoutePendingRequest> = {}): CollectionRoutePendingRequest {
  return {
    id: 812,
    request_code: 'SOL-2026-0812',
    flow_type: 'DIRECT',
    is_exclusive_service: false,
    requested_collection_date: '2026-11-12',
    scheduling_status: 'UNSCHEDULED',
    generator: { id: 77, legal_name: 'Clínica Norte' },
    branch: { id: 140, name: 'Sede Calle 80', address: 'Cra 1', municipality: { id: 1, name: 'Bogotá' }, locality: { id: 11, name: 'Suba' } },
    gestor_organization_id: null,
    items: [
      { id: 3001, waste: { id: 9, name: 'Biosanitarios', code: 'A4020' }, estimated_quantity: 120, measurement_unit: { code: 'KG' }, estimated_weight_kg: 120, estimated_volume_m3: null },
    ],
    ...overrides,
  }
}

function pickup(key: string, kg: number | null, m3: number | null = 1, extra: Partial<EditorStop> = {}): EditorStop {
  return {
    key,
    stop_type: 'PICKUP',
    stop_id: null,
    transport_schedule_id: null,
    service_request: { id: Number(key.replace(/\D/g, '')) || 1, request_code: `SOL-${key}`, flow_type: 'DIRECT', is_exclusive_service: false },
    gestor_organization_id: null,
    generator: null,
    branch: null,
    pickup_window_start: null,
    pickup_window_end: null,
    leg_km: null,
    execution_status: null,
    not_collected_reason: null,
    items: [
      {
        transport_schedule_item_id: null,
        waste_service_request_item_id: 1,
        waste: { id: 1, name: 'Residuo', code: null },
        scheduled_quantity: 1,
        container_quantity: null,
        measurement_unit: { code: 'KG' },
        estimated_weight_kg: kg,
        estimated_volume_m3: m3,
        actual_quantity: null,
        actual_weight_kg: null,
        actual_volume_m3: null,
      },
    ],
    ...extra,
  } as EditorStop
}

function unload(key: string, organizationId = OWN_ORG, extra: Partial<EditorStop> = {}): EditorStop {
  return {
    key,
    stop_type: 'UNLOAD',
    stop_id: null,
    unload_branch: { id: 55, name: `Planta ${key}`, organization_id: organizationId },
    planned_arrival_at: null,
    leg_km: null,
    execution_status: null,
    unload_request: null,
    ...extra,
  } as EditorStop
}

describe('moveStop (D7: botones y arrastre usan la misma operación)', () => {
  test('mueve una parada de una posición a otra sin perder ninguna', () => {
    const stops = [pickup('a', 1), pickup('b', 1), unload('u')]
    expect(moveStop(stops, 0, 2).map((stop) => stop.key)).toEqual(['b', 'u', 'a'])
    expect(moveStop(stops, 2, 0).map((stop) => stop.key)).toEqual(['u', 'a', 'b'])
  })

  test('posiciones fuera de rango no cambian nada', () => {
    const stops = [pickup('a', 1), pickup('b', 1)]
    expect(moveStop(stops, 0, 5)).toBe(stops)
    expect(moveStop(stops, -1, 0)).toBe(stops)
  })
})

describe('agregar y quitar paradas', () => {
  test('agrega recolecciones desde pendientes con sus residuos y valores convertidos', () => {
    const result = addPickupsFromPending([], [pending()], [3001])
    expect(result).toHaveLength(1)
    expect(result[0]).toMatchObject({ stop_type: 'PICKUP', service_request: { id: 812 } })
    const item = (result[0] as Extract<EditorStop, { stop_type: 'PICKUP' }>).items[0]!
    expect(item).toMatchObject({ waste_service_request_item_id: 3001, scheduled_quantity: 120, estimated_weight_kg: 120 })
  })

  test('residuos de una solicitud ya en el recorrido se suman a su recolección (no se duplica la solicitud)', () => {
    const request = pending({
      items: [
        ...pending().items,
        { id: 3002, waste: { id: 10, name: 'Cortopunzantes', code: null }, estimated_quantity: 2, measurement_unit: { code: 'KG' }, estimated_weight_kg: 2, estimated_volume_m3: null },
      ],
    })
    const first = addPickupsFromPending([], [request], [3001])
    const second = addPickupsFromPending(first, [request], [3002])
    expect(second).toHaveLength(1)
    expect((second[0] as Extract<EditorStop, { stop_type: 'PICKUP' }>).items.map((item) => item.waste_service_request_item_id)).toEqual([3001, 3002])
  })

  test('agrega un descargue al final y quita paradas por clave', () => {
    const withUnload = addUnloadStop([pickup('a', 1)], { id: 55, name: 'Planta Mosquera', organization_id: OWN_ORG })
    expect(withUnload.map((stop) => stop.stop_type)).toEqual(['PICKUP', 'UNLOAD'])
    expect(removeStop(withUnload, 'a').map((stop) => stop.stop_type)).toEqual(['UNLOAD'])
  })
})

describe('assignUnloads (FR-004: primer descargue posterior compatible)', () => {
  test('cada recolección queda en el primer descargue que viene después', () => {
    const stops = [pickup('a', 1), unload('u1'), pickup('b', 1), unload('u2')]
    expect(assignUnloads(stops, OWN_ORG)).toEqual({ a: 'u1', b: 'u2' })
  })

  test('una recolección sin descargue posterior queda sin asignar', () => {
    expect(assignUnloads([unload('u1'), pickup('a', 1)], OWN_ORG)).toEqual({ a: null })
  })

  test('en el flujo directo se salta la planta de otra organización', () => {
    const stops = [pickup('a', 1), unload('ajena', 99), unload('propia')]
    expect(assignUnloads(stops, OWN_ORG)).toEqual({ a: 'propia' })
  })

  test('en la cadena sirve la planta del Gestor de la solicitud', () => {
    const chain = pickup('a', 1, 1, {
      service_request: { id: 1, request_code: 'SOL-1', flow_type: 'CHAIN', is_exclusive_service: false },
      gestor_organization_id: 99,
    } as Partial<EditorStop>)
    expect(assignUnloads([chain, unload('gestor', 99)], OWN_ORG)).toEqual({ a: 'gestor' })
  })
})

describe('computeLoads (FR-012: sube en recolección, baja en su descargue)', () => {
  test('suma valores ya convertidos y descarga lo asignado a cada planta', () => {
    const stops = [pickup('a', 600, 2), pickup('b', 500, 3), unload('u1'), pickup('c', 100, 1), unload('u2')]
    const loads = computeLoads(stops, OWN_ORG, { kg: 1000, m3: 10 })
    expect(loads.a).toMatchObject({ kg: 600, m3: 2, exceedsKg: false })
    expect(loads.b).toMatchObject({ kg: 1100, m3: 5, exceedsKg: true, exceedsM3: false })
    expect(loads.u1).toMatchObject({ kg: 0, m3: 0 })
    expect(loads.c).toMatchObject({ kg: 100 })
    expect(loads.u2).toMatchObject({ kg: 0 })
  })

  test('un residuo sin dato marca faltante y no suma en esa dimensión', () => {
    const loads = computeLoads([pickup('a', null, 2)], OWN_ORG, { kg: 1000, m3: 10 })
    expect(loads.a).toMatchObject({ kg: 0, m3: 2, missingWeight: true, missingVolume: false, stopMissingWeight: true })
  })

  test('sin capacidad registrada no hay exceso', () => {
    const loads = computeLoads([pickup('a', 5000, 50)], OWN_ORG, { kg: null, m3: null })
    expect(loads.a).toMatchObject({ exceedsKg: false, exceedsM3: false })
  })

  test('en ejecución usa lo real de lo recogido y lo No recogido no suma', () => {
    const collected = pickup('a', 600, 2, { execution_status: 'COLLECTED' } as Partial<EditorStop>)
    ;(collected as Extract<EditorStop, { stop_type: 'PICKUP' }>).items[0]!.actual_weight_kg = 550
    ;(collected as Extract<EditorStop, { stop_type: 'PICKUP' }>).items[0]!.actual_volume_m3 = 1.5
    const notCollected = pickup('b', 500, 3, { execution_status: 'NOT_COLLECTED' } as Partial<EditorStop>)
    const loads = computeLoads([collected, notCollected], OWN_ORG, { kg: 1000, m3: 10 })
    expect(loads.a).toMatchObject({ kg: 550, m3: 1.5 })
    expect(loads.b).toMatchObject({ kg: 550, m3: 1.5 })
  })
})

describe('computeKm (FR-032)', () => {
  test('acumulado por parada, total con regreso y parcial si falta un tramo', () => {
    const stops = [pickup('a', 1, 1, { leg_km: 12.5 } as Partial<EditorStop>), unload('u', OWN_ORG, { leg_km: 17.5 } as Partial<EditorStop>)]
    expect(computeKm(stops, 8)).toEqual({ cumulative: { a: 12.5, u: 30 }, total: 38, isPartial: false })
    const partial = computeKm([...stops, pickup('c', 1)], null)
    expect(partial.cumulative.c).toBeNull()
    expect(partial).toMatchObject({ total: 30, isPartial: true })
  })
})

describe('conversión desde y hacia la API', () => {
  const detail = {
    id: 51,
    version: 3,
    vehicle: { id: 4, plate_number: 'TSX123', capacity_kg: 1000, capacity_m3: 10, is_assignable: true },
    stops: [
      {
        id: 901,
        stop_sequence: 1,
        stop_type: 'PICKUP',
        execution_status: 'PENDING',
        leg_km: 12.5,
        cumulative_km: 12.5,
        load_after: null,
        executed_at: null,
        transport_schedule_id: 3301,
        schedule_number: 'PRG-1',
        service_request: { id: 812, request_code: 'SOL-2026-0812', flow_type: 'DIRECT', is_exclusive_service: false },
        generator: { id: 77, legal_name: 'Clínica Norte' },
        branch: { id: 140, name: 'Sede Calle 80', address: null, locality: null },
        pickup_window_start: '2026-11-12T13:00:00Z',
        pickup_window_end: null,
        unload_stop_id: 905,
        items: [
          { id: 7001, waste_service_request_item_id: 3001, waste: { id: 9, name: 'Biosanitarios', code: null }, scheduled_quantity: 120, container_quantity: null, measurement_unit: { code: 'KG' }, estimated_weight_kg: 120, estimated_volume_m3: null, actual_quantity: null, actual_weight_kg: null, actual_volume_m3: null },
        ],
        missing_weight: false,
        missing_volume: true,
        not_collected_reason: null,
      },
      {
        id: 905,
        stop_sequence: 2,
        stop_type: 'UNLOAD',
        execution_status: 'PENDING',
        leg_km: null,
        cumulative_km: null,
        load_after: null,
        executed_at: null,
        unload_branch: { id: 55, name: 'Planta Mosquera', organization_id: OWN_ORG },
        planned_arrival_at: null,
        unload_request: null,
      },
    ],
  } as unknown as CollectionRouteDetail

  test('las paradas existentes conservan su identificador y se envían en orden', () => {
    const stops = stopsFromDetail(detail)
    expect(stops.map((stop) => stop.key)).toEqual(['pickup-3301', 'unload-905'])
    expect(toStopPayloads(moveStop(stops, 1, 0))).toEqual([
      { stop_type: 'UNLOAD', id: 905, unload_branch_id: 55, planned_arrival_at: null, leg_km: null },
      {
        stop_type: 'PICKUP',
        transport_schedule_id: 3301,
        service_request_id: 812,
        items: [{ waste_service_request_item_id: 3001, scheduled_quantity: 120, container_quantity: null }],
        pickup_window_start: '2026-11-12T13:00:00Z',
        pickup_window_end: null,
        leg_km: 12.5,
      },
    ])
  })

  // Spec 015 (contracts §1): la recepción del descargue pasa del detalle al editor.
  test('el descargue conserva `reception` del detalle (null = sin abrir); sin la clave, no la agrega', () => {
    const withReception = {
      ...detail,
      stops: detail.stops.map((stop) =>
        stop.stop_type === 'UNLOAD' ? { ...stop, reception: { id: 5, status: 'DECLARED', mode: 'PLATFORM', requires_conciliation: true } } : stop
      ),
    } as CollectionRouteDetail
    const unload = stopsFromDetail(withReception)[1]
    expect(unload).toMatchObject({ stop_type: 'UNLOAD', reception: { id: 5, status: 'DECLARED', mode: 'PLATFORM', requires_conciliation: true } })
    const withNull = { ...detail, stops: detail.stops.map((stop) => (stop.stop_type === 'UNLOAD' ? { ...stop, reception: null } : stop)) } as CollectionRouteDetail
    expect(stopsFromDetail(withNull)[1]).toMatchObject({ reception: null })
    expect(stopsFromDetail(detail)[1]).not.toHaveProperty('reception')
  })

  // Spec 028 (Clarification 21): el backend dice por ítem quién corrige la cargada.
  test('spec 028 can_correct_loaded del ítem pasa al editor solo si es true', () => {
    const withFlag = {
      ...detail,
      stops: detail.stops.map((stop) =>
        stop.stop_type === 'PICKUP' ? { ...stop, items: stop.items.map((item) => ({ ...item, can_correct_loaded: true })) } : stop
      ),
    } as CollectionRouteDetail
    const pickup = stopsFromDetail(withFlag)[0]
    expect(pickup?.stop_type === 'PICKUP' && pickup.items[0]?.can_correct_loaded).toBe(true)
    const plain = stopsFromDetail(detail)[0]
    expect(plain?.stop_type === 'PICKUP' && plain.items[0]).not.toHaveProperty('can_correct_loaded')
  })
})

describe('useCollectionRouteEditor', () => {
  test('expone las operaciones sobre la lista y marca cambios sin guardar', () => {
    const { result } = renderHook(() => useCollectionRouteEditor({ stops: [pickup('a', 1), pickup('b', 1)], organizationId: OWN_ORG, capacity: { kg: null, m3: null } }))
    expect(result.current.isDirty).toBe(false)
    act(() => result.current.moveStop(1, 0))
    expect(result.current.stops.map((stop) => stop.key)).toEqual(['b', 'a'])
    expect(result.current.isDirty).toBe(true)
    act(() => result.current.removeStop('a'))
    expect(result.current.stops.map((stop) => stop.key)).toEqual(['b'])
    act(() => result.current.updateStop('b', { leg_km: 4 }))
    expect(result.current.km.total).toBe(4)
  })
})
