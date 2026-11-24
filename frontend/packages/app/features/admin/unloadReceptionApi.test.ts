import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import {
  declareUnloadReception,
  externalCloseUnloadReception,
  fetchPendingUnloadGroups,
  fetchMyUnloadTolerances,
  fetchPlantUnloadReception,
  fetchStopUnloadReception,
  fetchUnloadReceptions,
  receptionRejectionOf,
  reweighUnloadReception,
  setOrganizationUnloadTolerance,
  signRouteManifestUnload,
  weighUnloadReception,
} from './api'
import { ApiValidationError } from '../../lib/api-client'
import type { PlantUnloadReception } from './unloadReceptionTypes'

function fakeResponse(status: number, body: unknown = {}) {
  return { ok: status >= 200 && status < 300, status, json: () => Promise.resolve(body) }
}

// Spec 015 (T030, contracts §1–§4): rutas, métodos y cuerpos del cliente.
describe('cliente de la recepción por totales (spec 015)', () => {
  const fetchMock = vi.fn()

  beforeEach(() => {
    fetchMock.mockResolvedValue(fakeResponse(200, { reception: { id: 5 } }))
    vi.stubGlobal('fetch', fetchMock)
  })

  afterEach(() => {
    fetchMock.mockReset()
    vi.unstubAllGlobals()
  })

  function lastCall() {
    const [url, init] = fetchMock.mock.calls.at(-1) ?? []
    const parsed = new URL(String(url))
    return { path: parsed.pathname, search: parsed.searchParams, init: init as RequestInit }
  }

  // Spec 020 (T043, contracts §7): la recepción trae el estado de su distribución.
  test('spec 020: weight_distribution de la recepción llega tal cual', async () => {
    const weightDistribution: NonNullable<PlantUnloadReception['weight_distribution']> = {
      status: 'NOT_PREPARED',
      mode: 'SUBGESTOR',
      uuid: null,
      can_request: true,
    }
    fetchMock.mockResolvedValue(fakeResponse(200, { reception: { id: 5, weight_distribution: weightDistribution } }))
    const { reception } = await fetchPlantUnloadReception(5)
    expect(reception.weight_distribution).toEqual(weightDistribution)
  })

  test('GET de la recepción del punto', async () => {
    await fetchStopUnloadReception(9, 31)
    expect(lastCall().path).toBe('/api/admin/collection-routes/9/stops/31/reception')
  })

  test('declare manda versión y grupos con motivo solo en el parcial', async () => {
    await declareUnloadReception(9, 31, {
      expectedVersion: 1,
      groups: [{ id: 11, declared_unload_kg: 340 }, { id: 12, declared_unload_kg: 60, partial_reason: 'Tambor con fuga' }],
    })
    const { path, init } = lastCall()
    expect(path).toBe('/api/admin/collection-routes/9/stops/31/reception/declare')
    expect(init.method).toBe('POST')
    expect(JSON.parse(String(init.body))).toEqual({
      expected_version: 1,
      groups: [{ id: 11, declared_unload_kg: 340 }, { id: 12, declared_unload_kg: 60, partial_reason: 'Tambor con fuga' }],
    })
  })

  test('external-close manda los pesos recibidos', async () => {
    await externalCloseUnloadReception(9, 31, { expectedVersion: 2, groups: [{ id: 11, received_weight_kg: 204 }] })
    const { path, init } = lastCall()
    expect(path).toBe('/api/admin/collection-routes/9/stops/31/reception/external-close')
    expect(JSON.parse(String(init.body))).toEqual({ expected_version: 2, groups: [{ id: 11, received_weight_kg: 204 }] })
  })

  test('listado con side y conciliación', async () => {
    fetchMock.mockResolvedValue(fakeResponse(200, { data: [], meta: {} }))
    await fetchUnloadReceptions({ side: 'carrier', requiresConciliation: true, status: 'CLOSED', page: 2 })
    const { path, search } = lastCall()
    expect(path).toBe('/api/admin/unload-receptions')
    expect(search.get('side')).toBe('carrier')
    expect(search.get('requires_conciliation')).toBe('1')
    expect(search.get('status')).toBe('CLOSED')
    expect(search.get('page')).toBe('2')
  })

  // Spec 017 (T016, aclaración 8): ventana de 30 días de la conciliación.
  test('spec 017: since=30d viaja solo si se pide', async () => {
    fetchMock.mockResolvedValue(fakeResponse(200, { data: [], meta: {} }))
    await fetchUnloadReceptions({ side: 'carrier', requiresConciliation: true, since: '30d' })
    expect(lastCall().search.get('since')).toBe('30d')

    await fetchUnloadReceptions({ side: 'carrier', requiresConciliation: true })
    expect(lastCall().search.has('since')).toBe(false)
  })

  test('pendientes de descargue', async () => {
    fetchMock.mockResolvedValue(fakeResponse(200, { data: [], meta: {} }))
    await fetchPendingUnloadGroups()
    expect(lastCall().path).toBe('/api/admin/unload-receptions/pending-unload')
  })

  test('weigh y reweigh (con motivo)', async () => {
    await weighUnloadReception(5, { expectedVersion: 2, groups: [{ id: 11, received_weight_kg: 343.2 }] })
    expect(lastCall().path).toBe('/api/admin/unload-receptions/5/weigh')
    await reweighUnloadReception(5, { expectedVersion: 3, reason: 'Báscula descalibrada', groups: [{ id: 11, received_weight_kg: 341 }] })
    const { path, init } = lastCall()
    expect(path).toBe('/api/admin/unload-receptions/5/reweigh')
    expect(JSON.parse(String(init.body))).toEqual({ expected_version: 3, reason: 'Báscula descalibrada', groups: [{ id: 11, received_weight_kg: 341 }] })
  })

  test('firma del MDE de recorrido con signature_png', async () => {
    await signRouteManifestUnload(3, { role: 'RECEIVER', signaturePng: 'data:image/png;base64,AAA', expectedVersion: 1 })
    const { path, init } = lastCall()
    expect(path).toBe('/api/admin/manifest-unloads/3/signatures')
    expect(JSON.parse(String(init.body))).toEqual({ role: 'RECEIVER', signature_png: 'data:image/png;base64,AAA', expected_version: 1 })
  })

  test('tolerancia: PUT con el porcentaje o null', async () => {
    fetchMock.mockResolvedValue(fakeResponse(200, { unload_tolerance_percent: '2.50' }))
    await setOrganizationUnloadTolerance(7, 4, 2.5)
    const { path, init } = lastCall()
    expect(path).toBe('/api/admin/organizations/7/business-roles/4/unload-tolerance')
    expect(init.method).toBe('PUT')
    expect(JSON.parse(String(init.body))).toEqual({ unload_tolerance_percent: 2.5 })
    await setOrganizationUnloadTolerance(7, 4, null)
    expect(JSON.parse(String(lastCall().init.body))).toEqual({ unload_tolerance_percent: null })
  })

  test('tolerancia propia: GET my-organization/unload-tolerances y devuelve `data`', async () => {
    const rows = [{ business_role_id: 4, code: 'GESTOR', name: 'Gestor', unload_tolerance_percent: '2.50', can_edit: true }]
    fetchMock.mockResolvedValue(fakeResponse(200, { data: rows }))
    await expect(fetchMyUnloadTolerances()).resolves.toEqual(rows)
    const { path, init } = lastCall()
    expect(path).toBe('/api/admin/my-organization/unload-tolerances')
    expect(init.method ?? 'GET').toBe('GET')
  })
})

describe('receptionRejectionOf', () => {
  test('lee code, missing y el primer mensaje', () => {
    const error = new ApiValidationError('x', { stop: ['No puede salir de este punto todavía: falta el peso de la planta.'] }, {
      code: 'RECEPTION_NOT_CLOSED',
      reception_status: 'DECLARED',
      missing: ['PLANT_WEIGHT'],
    })
    expect(receptionRejectionOf(error)).toEqual({
      code: 'RECEPTION_NOT_CLOSED',
      message: 'No puede salir de este punto todavía: falta el peso de la planta.',
      reception_status: 'DECLARED',
      missing: ['PLANT_WEIGHT'],
      missing_group_ids: undefined,
    })
  })

  test('sin code devuelve null', () => {
    expect(receptionRejectionOf(new ApiValidationError('x', { a: ['b'] }, {}))).toBeNull()
    expect(receptionRejectionOf(new Error('x'))).toBeNull()
  })
})
