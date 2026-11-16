import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { collectionRouteView, isChainReadOnlyView, reassignCollectionRoute, transferCollectionRouteStops } from './api'
import type { CollectionRouteAny } from './collectionRouteTypes'

function fakeResponse(status: number, body: unknown = {}) {
  return { ok: status >= 200 && status < 300, status, json: () => Promise.resolve(body) }
}

// Spec 016 (T021, contracts/api.md): rutas, métodos y cuerpos del cliente.
describe('cliente de la reasignación (spec 016)', () => {
  const fetchMock = vi.fn()

  beforeEach(() => {
    fetchMock.mockResolvedValue(fakeResponse(200, { collection_route: { id: 51 }, warnings: [] }))
    vi.stubGlobal('fetch', fetchMock)
  })

  afterEach(() => {
    fetchMock.mockReset()
    vi.unstubAllGlobals()
  })

  function lastCall() {
    const [url, init] = fetchMock.mock.calls.at(-1) ?? []
    const parsed = new URL(String(url))
    return { path: parsed.pathname, init: init as RequestInit, body: JSON.parse(String((init as RequestInit).body)) }
  }

  test('reassign manda solo los recursos indicados; `null` quita el auxiliar', async () => {
    await reassignCollectionRoute(51, { expectedVersion: 7, transportPersonnelId: 9, assistantPersonnelId: null, reason: 'Conductor ausente' })
    const call = lastCall()
    expect(call.path).toBe('/api/admin/collection-routes/51/reassign')
    expect(call.init.method).toBe('POST')
    expect(call.body).toEqual({ expected_version: 7, transport_personnel_id: 9, assistant_personnel_id: null, reason: 'Conductor ausente' })
  })

  test('reassign omite el motivo vacío y los campos que no cambian', async () => {
    await reassignCollectionRoute(51, { expectedVersion: 3, vehicleId: 12 })
    expect(lastCall().body).toEqual({ expected_version: 3, vehicle_id: 12 })
  })

  test('transfer-stops manda origen, destino, versiones, paradas y motivo', async () => {
    await transferCollectionRouteStops(51, { expectedVersion: 7, targetRouteId: 15, targetExpectedVersion: 3, stopIds: [41, 42], reason: 'Vehículo sin cupo' })
    const call = lastCall()
    expect(call.path).toBe('/api/admin/collection-routes/51/transfer-stops')
    expect(call.init.method).toBe('POST')
    expect(call.body).toEqual({ expected_version: 7, target_route_id: 15, target_expected_version: 3, stop_ids: [41, 42], reason: 'Vehículo sin cupo' })
  })
})

// Spec 016 (aclaraciones 7 y 20, contracts/api.md): el backend marca la vista
// con `view: "full" | "chain" | "past_crew"`; ya no se deduce de `version`.
describe('collectionRouteView / isChainReadOnlyView', () => {
  test('usa el campo `view` cuando viene', () => {
    expect(collectionRouteView({ id: 1, view: 'chain', read_only: true, stops: [] } as unknown as CollectionRouteAny)).toBe('chain')
    expect(collectionRouteView({ id: 1, view: 'past_crew', read_only: true, version: 4, stops: [] } as unknown as CollectionRouteAny)).toBe('past_crew')
    expect(collectionRouteView({ id: 1, view: 'full', read_only: false, version: 4, stops: [] } as unknown as CollectionRouteAny)).toBe('full')
    // `view` manda aunque la forma sugiera otra cosa.
    expect(collectionRouteView({ id: 1, view: 'past_crew', read_only: true, stops: [] } as unknown as CollectionRouteAny)).toBe('past_crew')
    expect(isChainReadOnlyView({ id: 1, view: 'chain', read_only: true, stops: [] } as unknown as CollectionRouteAny)).toBe(true)
    expect(isChainReadOnlyView({ id: 1, view: 'past_crew', read_only: true, version: 4, stops: [] } as unknown as CollectionRouteAny)).toBe(false)
  })

  test('respaldo sin `view`: `full`, salvo `read_only: true` sin `version` (cadena)', () => {
    expect(collectionRouteView({ id: 1, read_only: true, stops: [] } as unknown as CollectionRouteAny)).toBe('chain')
    expect(collectionRouteView({ id: 1, read_only: true, version: 4, stops: [] } as unknown as CollectionRouteAny)).toBe('full')
    expect(collectionRouteView({ id: 1, read_only: false, version: 4, stops: [] } as unknown as CollectionRouteAny)).toBe('full')
  })
})
