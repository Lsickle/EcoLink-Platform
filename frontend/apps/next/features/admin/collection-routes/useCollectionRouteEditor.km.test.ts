import { act, renderHook } from '@testing-library/react'
import { describe, expect, test } from 'vitest'
import type { CollectionRouteDetail, CollectionRouteKmStatus } from 'app/features/admin/api'
import {
  computeKm,
  mergeKm,
  recalculateLeg,
  setLegKm,
  stopsFromDetail,
  toStopPayloads,
  useCollectionRouteEditor,
  type EditorStop,
} from './useCollectionRouteEditor'

// Spec 012b (US2, FR-010, FR-011, R4, R5, T075): origen del km por tramo,
// "Recalcular este tramo", envío de `leg_km_source` y fusión del polling.

function detail(overrides: Partial<CollectionRouteDetail> = {}): CollectionRouteDetail {
  return {
    id: 51,
    version: 5,
    stops: [
      {
        id: 901,
        stop_sequence: 1,
        stop_type: 'PICKUP',
        execution_status: 'PENDING',
        leg_km: 12.5,
        leg_km_source: 'CALCULATED',
        leg_duration_seconds: 1500,
        leg_geometry: 'a~l~Fjk~uOwHJy@P',
        cumulative_km: 12.5,
        load_after: null,
        executed_at: null,
        transport_schedule_id: 3301,
        schedule_number: 'PRG-1',
        service_request: { id: 812, request_code: 'SOL-2026-0812', flow_type: 'DIRECT', is_exclusive_service: false },
        generator: { id: 77, legal_name: 'Clínica Norte' },
        branch: { id: 140, name: 'Sede Calle 80', address: null, locality: null, location: { status: 'CONFIRMED', latitude: 4.6915, longitude: -74.0819 } },
        pickup_window_start: null,
        pickup_window_end: null,
        unload_stop_id: 905,
        items: [],
        missing_weight: false,
        missing_volume: false,
        not_collected_reason: null,
      },
      {
        id: 905,
        stop_sequence: 2,
        stop_type: 'UNLOAD',
        execution_status: 'PENDING',
        leg_km: 8,
        leg_km_source: 'MANUAL',
        leg_duration_seconds: null,
        leg_geometry: null,
        cumulative_km: 20.5,
        load_after: null,
        executed_at: null,
        unload_branch: { id: 55, name: 'Planta Mosquera', organization_id: 31, location: { status: 'NONE', latitude: null, longitude: null } },
        planned_arrival_at: null,
        unload_request: null,
      },
    ],
    ...overrides,
  } as unknown as CollectionRouteDetail
}

function kmStatus(overrides: Partial<CollectionRouteKmStatus> = {}): CollectionRouteKmStatus {
  return {
    version: 5,
    km_calculation: { status: 'DONE', finished_at: '2026-11-12T12:00:00Z', message: null },
    total_km: 22,
    km_is_partial: false,
    total_duration_seconds: 2000,
    return_leg: { km: null, source: null, duration_seconds: null, geometry: null },
    legs: [
      { stop_id: 901, km: 14, source: 'CALCULATED', duration_seconds: 1600, geometry: 'xyz' },
      { stop_id: 905, km: 8, source: 'MANUAL', duration_seconds: null, geometry: null },
    ],
    missing_locations: [],
    ...overrides,
  }
}

describe('stopsFromDetail con datos de la 012b', () => {
  test('conserva origen, duración, geometría, ubicación y el tramo de origen', () => {
    const stops = stopsFromDetail(detail())
    const [first, second] = stops as [Extract<EditorStop, { stop_type: 'PICKUP' }>, Extract<EditorStop, { stop_type: 'UNLOAD' }>]
    expect(first.leg_km_source).toBe('CALCULATED')
    expect(first.leg_geometry).toBe('a~l~Fjk~uOwHJy@P')
    expect(first.leg_from_key).toBe('START')
    expect(first.branch?.location).toEqual({ status: 'CONFIRMED', latitude: 4.6915, longitude: -74.0819 })
    expect(second.leg_from_key).toBe(first.key)
    expect(second.unload_branch?.location?.status).toBe('NONE')
  })
})

describe('origen del km por tramo (FR-010)', () => {
  test('escribir un km marca el tramo MANUAL', () => {
    const stops = setLegKm(stopsFromDetail(detail()), 'pickup-3301', 15)
    expect(stops[0]).toMatchObject({ leg_km: 15, leg_km_source: 'MANUAL' })
  })

  test('"Recalcular este tramo" lo vuelve CALCULATED y vacía el km', () => {
    const stops = recalculateLeg(stopsFromDetail(detail()), 'unload-905')
    expect(stops[1]).toMatchObject({ leg_km: null, leg_km_source: 'CALCULATED', leg_geometry: null })
  })

  test('toStopPayloads envía leg_km_source cuando se conoce', () => {
    const payloads = toStopPayloads(setLegKm(stopsFromDetail(detail()), 'pickup-3301', 15))
    expect(payloads[0]).toMatchObject({ leg_km: 15, leg_km_source: 'MANUAL' })
    expect(payloads[1]).toMatchObject({ leg_km: 8, leg_km_source: 'MANUAL' })
    const fresh = toStopPayloads([{ ...stopsFromDetail(detail())[0]!, leg_km: null, leg_km_source: null } as EditorStop])
    expect(fresh[0]).not.toHaveProperty('leg_km_source')
  })
})

describe('computeKm con el regreso (FR-011)', () => {
  test('con la base confirmada, el regreso vacío vuelve el total parcial', () => {
    const stops = stopsFromDetail(detail())
    expect(computeKm(stops, null).isPartial).toBe(false)
    expect(computeKm(stops, null, { returnLegRequired: true }).isPartial).toBe(true)
    expect(computeKm(stops, 4, { returnLegRequired: true }).isPartial).toBe(false)
  })
})

describe('mergeKm (polling, research R4)', () => {
  test('aplica los tramos si la versión y el orden coinciden', () => {
    const result = mergeKm(stopsFromDetail(detail()), kmStatus(), 5)
    expect(result.status).toBe('applied')
    expect(result.stops[0]).toMatchObject({ leg_km: 14, leg_km_source: 'CALCULATED', leg_geometry: 'xyz', leg_duration_seconds: 1600 })
  })

  test('no pisa un km escrito a mano en el editor', () => {
    const local = setLegKm(stopsFromDetail(detail()), 'pickup-3301', 30)
    const result = mergeKm(local, kmStatus(), 5)
    expect(result.stops[0]).toMatchObject({ leg_km: 30, leg_km_source: 'MANUAL' })
  })

  // Bug 012b: el tramo ya era MANUAL en el servidor y el usuario lo edita sin
  // guardar; el polling (MANUAL con el valor viejo) no debe pisarlo.
  test('no pisa un tramo MANUAL editado sin guardar aunque el servidor también lo traiga MANUAL', () => {
    const local = setLegKm(stopsFromDetail(detail()), 'unload-905', 15)
    const result = mergeKm(local, kmStatus(), 5)
    expect(result.status).toBe('applied')
    expect(result.stops[1]).toMatchObject({ leg_km: 15, leg_km_source: 'MANUAL' })
  })

  test('no pisa "Recalcular este tramo" sin guardar con el MANUAL del servidor', () => {
    const local = recalculateLeg(stopsFromDetail(detail()), 'unload-905')
    const result = mergeKm(local, kmStatus(), 5)
    expect(result.stops[1]).toMatchObject({ leg_km: null, leg_km_source: 'CALCULATED' })
  })

  test('un tramo MANUAL sin cambios locales sí toma el valor del servidor', () => {
    const result = mergeKm(stopsFromDetail(detail()), kmStatus({ legs: [
      { stop_id: 901, km: 14, source: 'CALCULATED', duration_seconds: 1600, geometry: 'xyz' },
      { stop_id: 905, km: 9, source: 'MANUAL', duration_seconds: null, geometry: null },
    ] }), 5)
    expect(result.stops[1]).toMatchObject({ leg_km: 9, leg_km_source: 'MANUAL' })
  })

  test('con otra versión no aplica nada: "el recorrido cambió, recargue"', () => {
    const stops = stopsFromDetail(detail())
    const result = mergeKm(stops, kmStatus({ version: 6 }), 5)
    expect(result.status).toBe('version_mismatch')
    expect(result.stops).toBe(stops)
  })

  test('con el orden cambiado localmente no aplica', () => {
    const stops = stopsFromDetail(detail())
    const result = mergeKm([stops[1]!, stops[0]!], kmStatus(), 5)
    expect(result.status).toBe('order_changed')
  })
})

describe('useCollectionRouteEditor (km)', () => {
  test('setLegKm y recalculateLeg marcan cambios; applyKm no', () => {
    const { result } = renderHook(() =>
      useCollectionRouteEditor({ stops: stopsFromDetail(detail()), organizationId: 31, capacity: { kg: null, m3: null } })
    )
    act(() => {
      expect(result.current.applyKm(kmStatus(), 5)).toBe('applied')
    })
    expect(result.current.isDirty).toBe(false)
    expect(result.current.stops[0]!.leg_km).toBe(14)

    act(() => result.current.setLegKm('pickup-3301', 9))
    expect(result.current.isDirty).toBe(true)
    expect(result.current.stops[0]).toMatchObject({ leg_km: 9, leg_km_source: 'MANUAL' })

    act(() => result.current.recalculateLeg('pickup-3301'))
    expect(result.current.stops[0]).toMatchObject({ leg_km: null, leg_km_source: 'CALCULATED' })
  })

  // Spec 013 (prueba en navegador): la tarjeta seguía en "Generado" tras firmar.
  // Un km del polling que llega en el mismo ciclo que la recarga no debe
  // reescribir las paradas con la versión vieja (cierre obsoleto de `stops`).
  test('applyKm justo después de reset no pisa las paradas recargadas (manifiesto firmado)', () => {
    const { result } = renderHook(() =>
      useCollectionRouteEditor({ stops: stopsFromDetail(detail()), organizationId: 31, capacity: { kg: null, m3: null } })
    )
    const signedManifest = { id: 77, manifest_number: 'MAN-2026-000123', status: { code: 'SIGNED', name: 'Firmado' }, signatures_done: 2 }
    const reloaded = detail({
      stops: detail().stops.map((stop) => (stop.stop_type === 'PICKUP' ? { ...stop, execution_status: 'COLLECTED', manifest_load: signedManifest } : stop)),
    } as Partial<CollectionRouteDetail>)
    act(() => {
      const staleApplyKm = result.current.applyKm
      result.current.reset(stopsFromDetail(reloaded))
      staleApplyKm(kmStatus(), 5)
    })
    expect(result.current.stops[0]).toMatchObject({ execution_status: 'COLLECTED', manifest_load: signedManifest, leg_km: 14 })
  })

  test('tras reset (guardado/recarga) el tramo deja de estar sucio y el polling vuelve a aplicar', () => {
    const { result } = renderHook(() =>
      useCollectionRouteEditor({ stops: stopsFromDetail(detail()), organizationId: 31, capacity: { kg: null, m3: null } })
    )
    act(() => result.current.setLegKm('unload-905', 15))
    act(() => {
      result.current.applyKm(kmStatus(), 5)
    })
    expect(result.current.stops[1]!.leg_km).toBe(15)

    act(() => result.current.reset(stopsFromDetail(detail())))
    act(() => {
      result.current.applyKm(kmStatus({ legs: [
        { stop_id: 901, km: 14, source: 'CALCULATED', duration_seconds: 1600, geometry: 'xyz' },
        { stop_id: 905, km: 9, source: 'MANUAL', duration_seconds: null, geometry: null },
      ] }), 5)
    })
    expect(result.current.stops[1]!.leg_km).toBe(9)
  })
})
