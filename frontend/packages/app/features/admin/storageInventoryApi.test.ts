import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { ApiValidationError, ConflictError, NotFoundError, RateLimitError } from '../../lib/api-client'
import {
  getSpaceContents,
  getStorageInventory,
  listLotStorageMovements,
  listLotStoragePlacements,
  listPlacementMovements,
  listSpaceMovements,
  listUnplaced,
  placeLot,
  searchStorageInventory,
  storageInventoryRejectionOf,
  transferPlacement,
  treatPlacement,
  withdrawPlacement,
} from './storageInventoryApi'

function fakeResponse(status: number, body: unknown = {}, headers: Record<string, string> = {}) {
  return { ok: status >= 200 && status < 300, status, json: () => Promise.resolve(body), headers: new Headers(headers) }
}

const fetchMock = vi.fn()

function endpointCall(index = -1) {
  const calls = fetchMock.mock.calls.filter(([url]) => !String(url).endsWith('/sanctum/csrf-cookie'))
  const [url, init] = calls.at(index) ?? []
  return { url: new URL(String(url)), init: (init ?? {}) as RequestInit }
}

const bodyOf = (init: RequestInit) => JSON.parse(String(init.body))

// Spec 027 (T017, contracts §1–§2 y "Detalles de la implementación"): cliente sin JSX del inventario.
describe('storageInventoryApi (spec 027 T017)', () => {
  beforeEach(() => vi.stubGlobal('fetch', fetchMock))
  afterEach(() => {
    fetchMock.mockReset()
    vi.unstubAllGlobals()
  })

  test('spec 027 FR-016 §1 getStorageInventory lee el mapa de la sede', async () => {
    const map = { branch: { id: 34, name: 'Planta' }, floors: [], spaces: [], permissions: { operate: true, manage: false } }
    fetchMock.mockResolvedValue(fakeResponse(200, { data: map }))
    expect(await getStorageInventory(34)).toEqual(map)
    expect(endpointCall().url.pathname).toBe('/api/admin/branches/34/storage-inventory')
    expect(endpointCall().init.credentials).toBe('include')

    fetchMock.mockResolvedValue(fakeResponse(404, { message: 'El recurso no existe.' }))
    await expect(getStorageInventory(99)).rejects.toBeInstanceOf(NotFoundError)
  })

  test('spec 027 FR-016 FR-017 FR-018 §1 contenido, por ubicar y búsqueda', async () => {
    fetchMock.mockResolvedValue(fakeResponse(200, { data: { space: { id: 5 }, used: '300.000', free: '700.000', items: [] } }))
    expect(await getSpaceContents(5)).toEqual({ space: { id: 5 }, used: '300.000', free: '700.000', items: [] })
    expect(endpointCall().url.pathname).toBe('/api/admin/storage-spaces/5/contents')

    fetchMock.mockResolvedValue(fakeResponse(200, { data: [{ unplaced_kg: '1245.000' }] }))
    expect(await listUnplaced(34)).toEqual([{ unplaced_kg: '1245.000' }])
    expect(endpointCall().url.pathname).toBe('/api/admin/branches/34/storage-inventory/unplaced')

    fetchMock.mockResolvedValue(fakeResponse(200, { data: [] }))
    await searchStorageInventory(34, '  Química del Valle ')
    expect(endpointCall().url.pathname).toBe('/api/admin/branches/34/storage-inventory/search')
    expect(endpointCall().url.searchParams.get('q')).toBe('Química del Valle')
  })

  test('spec 027 FR-002 §2 placeLot manda kg y litros solo si vienen', async () => {
    fetchMock.mockResolvedValue(fakeResponse(201, { data: { placement_uuid: 'p-1', unplaced_kg: '1245.000' } }))
    const placed = await placeLot({ lot_uuid: 'lot-1', space_id: 5, quantity_kg: 300 })
    expect(endpointCall().url.pathname).toBe('/api/admin/storage-placements')
    expect(endpointCall().init.method).toBe('POST')
    expect(bodyOf(endpointCall().init)).toEqual({ lot_uuid: 'lot-1', space_id: 5, quantity_kg: 300 })
    expect(placed).toEqual({ placement_uuid: 'p-1', unplaced_kg: '1245.000' })

    await placeLot({ lot_uuid: 'lot-1', space_id: 6, quantity_kg: 300, quantity_l: 280.5 })
    expect(bodyOf(endpointCall().init)).toEqual({ lot_uuid: 'lot-1', space_id: 6, quantity_kg: 300, quantity_l: 280.5 })
  })

  test('spec 027 FR-009 FR-012 FR-010 §2 trasladar, sacar y tratar', async () => {
    fetchMock.mockResolvedValue(fakeResponse(200, { data: { from: { placement_uuid: 'p-1' }, to: { placement_uuid: 'p-2' } } }))
    expect(await transferPlacement('p-1', { to_space_id: 7, quantity_kg: 100, quantity_l_in: 90 })).toEqual({
      from: { placement_uuid: 'p-1' },
      to: { placement_uuid: 'p-2' },
    })
    expect(endpointCall().url.pathname).toBe('/api/admin/storage-placements/p-1/transfer')
    expect(bodyOf(endpointCall().init)).toEqual({ to_space_id: 7, quantity_kg: 100, quantity_l_in: 90 })

    fetchMock.mockResolvedValue(fakeResponse(200, { data: { placement_uuid: 'p-1' } }))
    await withdrawPlacement('p-1', { type: 'SHRINKAGE', quantity_kg: 5, reason: 'Humedad' })
    expect(endpointCall().url.pathname).toBe('/api/admin/storage-placements/p-1/withdraw')
    expect(bodyOf(endpointCall().init)).toEqual({ type: 'SHRINKAGE', quantity_kg: 5, reason: 'Humedad' })

    fetchMock.mockResolvedValue(fakeResponse(200, { data: { execution_uuid: 'trt-9', execution_code: 'TRT-9' } }))
    expect(await treatPlacement('p-1', { quantity_kg: 200, new: { treatment_id: 3 } })).toEqual({ execution_uuid: 'trt-9', execution_code: 'TRT-9' })
    expect(endpointCall().url.pathname).toBe('/api/admin/storage-placements/p-1/treat')
    expect(bodyOf(endpointCall().init)).toEqual({ quantity_kg: 200, new: { treatment_id: 3 } })
    await treatPlacement('p-1', { quantity_kg: 50, quantity_l: 40, execution_uuid: 'trt-1' })
    expect(bodyOf(endpointCall().init)).toEqual({ quantity_kg: 50, quantity_l: 40, execution_uuid: 'trt-1' })
  })

  test('spec 027 FR-019 §2 historiales paginados de espacio, estancia y residuo recibido', async () => {
    const page = { data: [], meta: { current_page: 2, last_page: 3, per_page: 50, total: 120 } }
    fetchMock.mockResolvedValue(fakeResponse(200, page))
    expect(await listSpaceMovements(5, 2)).toEqual(page)
    expect(endpointCall().url.pathname).toBe('/api/admin/storage-spaces/5/movements')
    expect(endpointCall().url.searchParams.get('page')).toBe('2')
    await listPlacementMovements('p-1')
    expect(endpointCall().url.pathname).toBe('/api/admin/storage-placements/p-1/movements')
    expect(endpointCall().url.search).toBe('')
    await listLotStorageMovements('lot-1', 3)
    expect(endpointCall().url.pathname).toBe('/api/admin/received-lots/lot-1/storage-movements')
  })

  test('spec 027 FR-011 ubicaciones vigentes de un residuo recibido (para "¿De qué espacio sale?")', async () => {
    const rows = [{ placement_uuid: 'p-1', space: { id: 5, name: 'Bodega A' }, area: { id: 7, name: 'Bodega' }, floor: { id: 1, name: 'Piso 1' }, quantity_kg: '150.000', quantity_l: null }]
    fetchMock.mockResolvedValue(fakeResponse(200, { data: rows }))
    expect(await listLotStoragePlacements('lot-1')).toEqual(rows)
    expect(endpointCall().url.pathname).toBe('/api/admin/received-lots/lot-1/storage-placements')
  })

  test('spec 027 FR-005 FR-003 FR-013 storageInventoryRejectionOf da forma única a los rechazos con su extra', () => {
    const capacity = new ApiValidationError('x', { quantity_kg: ['Sin cupo.'] }, { code: 'CAPACITY_EXCEEDED', free: '100.000', unit: 'KG' })
    expect(storageInventoryRejectionOf(capacity)).toEqual({
      status: 422,
      code: 'CAPACITY_EXCEEDED',
      message: 'Sin cupo.',
      free: '100.000',
      unit: 'KG',
      field_errors: { quantity_kg: 'Sin cupo.' },
    })
    const unplaced = new ApiValidationError('x', { quantity_kg: ['No alcanza.'] }, { code: 'UNPLACED_EXCEEDED', unplaced_kg: '200.000' })
    expect(storageInventoryRejectionOf(unplaced)).toMatchObject({ code: 'UNPLACED_EXCEEDED', unplaced_kg: '200.000' })
    const stored = new ApiValidationError('x', { quantity_l: ['Más litros.'] }, { code: 'QUANTITY_EXCEEDS_STORED', stored_l: '90.000' })
    expect(storageInventoryRejectionOf(stored)).toMatchObject({ code: 'QUANTITY_EXCEEDS_STORED', stored_l: '90.000' })
    const balance = new ApiValidationError('x', { quantity_kg: ['Tope.'] }, { code: 'QUANTITY_EXCEEDS_BALANCE', available_kg: '150.000', lot_uuid: 'lot-1' })
    expect(storageInventoryRejectionOf(balance)).toMatchObject({ available_kg: '150.000', lot_uuid: 'lot-1' })
    expect(storageInventoryRejectionOf(new ConflictError('Cambió.', { code: 'EXECUTION_CHANGED' }))).toEqual({
      status: 409,
      code: 'EXECUTION_CHANGED',
      message: 'Cambió.',
    })
    expect(storageInventoryRejectionOf(new RateLimitError(30))).toBeNull()
    expect(storageInventoryRejectionOf(new Error('x'))).toBeNull()
  })
})
