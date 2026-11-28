import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { ConflictError, NotFoundError } from '../../lib/api-client'
import {
  createStorageArea,
  createStorageFloor,
  deleteStorageArea,
  deleteStorageFloor,
  getStorageLayout,
  storageRejectionOf,
  toNumberOr,
  updateStorageArea,
  updateStorageFloor,
} from './storageLayoutApi'

function fakeResponse(status: number, body: unknown = {}) {
  return {
    ok: status >= 200 && status < 300,
    status,
    json: () => Promise.resolve(body),
    headers: new Headers(),
  }
}

const fetchMock = vi.fn()

/** La llamada al endpoint (la primera de cada `apiFetch` es la cookie CSRF). */
function endpointCall(index = -1) {
  const calls = fetchMock.mock.calls.filter(([url]) => !String(url).endsWith('/sanctum/csrf-cookie'))
  const [url, init] = calls.at(index) ?? []
  return { url: new URL(String(url)), init: (init ?? {}) as RequestInit }
}

function bodyOf(init: RequestInit) {
  return JSON.parse(String(init.body))
}

const layout = {
  branch: { id: 4, name: 'Planta Mosquera' },
  floors: [{ id: 1, name: 'Piso 1', sort_order: 1, version: 1, areas: [] }],
  permissions: { manage: true },
}

// Spec 026 (T010, contracts/api.md §1–§5): cliente sin JSX del diseño de áreas.
describe('storageLayoutApi (spec 026 T010)', () => {
  beforeEach(() => {
    vi.stubGlobal('fetch', fetchMock)
  })

  afterEach(() => {
    fetchMock.mockReset()
    vi.unstubAllGlobals()
  })

  test('spec 026 FR-001 §1 getStorageLayout lee el diseño de la sede con la cookie de sesión', async () => {
    fetchMock.mockResolvedValue(fakeResponse(200, { data: layout }))

    const result = await getStorageLayout(4)

    const { url, init } = endpointCall()
    expect(url.pathname).toBe('/api/admin/branches/4/storage-layout')
    expect(init.credentials).toBe('include')
    expect(result).toEqual(layout)
  })

  test('spec 026 FR-012 §1 un 404 (otra organización) sale como NotFoundError', async () => {
    fetchMock.mockResolvedValue(fakeResponse(404, { message: 'No encontrado.' }))
    await expect(getStorageLayout(99)).rejects.toBeInstanceOf(NotFoundError)
  })

  test('spec 026 FR-001 §2 crea, renombra y elimina pisos', async () => {
    fetchMock.mockResolvedValue(fakeResponse(201, { data: { id: 2, name: 'Piso 2', sort_order: 2, version: 1 } }))
    const created = await createStorageFloor(4, { name: 'Piso 2' })
    expect(endpointCall().url.pathname).toBe('/api/admin/branches/4/storage-floors')
    expect(endpointCall().init.method).toBe('POST')
    expect(bodyOf(endpointCall().init)).toEqual({ name: 'Piso 2' })
    // Sin `areas` en la respuesta: el piso nuevo arranca vacío.
    expect(created).toEqual({ id: 2, name: 'Piso 2', sort_order: 2, version: 1, areas: [] })

    fetchMock.mockResolvedValue(fakeResponse(200, { data: { id: 2, name: 'Mezzanine', sort_order: 2, version: 2, areas: [] } }))
    await updateStorageFloor(2, { name: 'Mezzanine', sort_order: 2, expected_version: 1 })
    expect(endpointCall().url.pathname).toBe('/api/admin/storage-floors/2')
    expect(endpointCall().init.method).toBe('PUT')
    expect(bodyOf(endpointCall().init)).toEqual({ name: 'Mezzanine', sort_order: 2, expected_version: 1 })

    fetchMock.mockResolvedValue(fakeResponse(204, null))
    await deleteStorageFloor(2, 3)
    expect(endpointCall().url.pathname).toBe('/api/admin/storage-floors/2')
    expect(endpointCall().init.method).toBe('DELETE')
    // Revisión de seguridad: los DELETE llevan siempre `expected_version` (409 si no coincide).
    expect(bodyOf(endpointCall().init)).toEqual({ expected_version: 3 })
  })

  test('spec 026 FR-010 un PUT de piso con versión vieja sale como 409 FLOOR_CHANGED con current_version', async () => {
    fetchMock.mockResolvedValue(fakeResponse(409, { message: 'El piso cambió.', code: 'FLOOR_CHANGED', current_version: 4, errors: {} }))
    const error = await updateStorageFloor(2, { name: 'X', sort_order: 1, expected_version: 1 }).catch((err: unknown) => err)
    expect(storageRejectionOf(error)).toEqual({ status: 409, code: 'FLOOR_CHANGED', message: 'El piso cambió.', current_version: 4 })
  })

  test('spec 026 FR-002 FR-004 §3 createStorageArea manda solo los campos de su forma', async () => {
    fetchMock.mockResolvedValue(fakeResponse(201, { data: { id: 7 } }))
    const common = { height_m: 5, max_capacity: 20000, capacity_unit: 'KG' as const, warn_pct: 70, crit_pct: 90 }

    await createStorageArea(1, { name: 'Bodega RESPEL', shape: 'RECT', x: 1, y: 1, length: 20, width: 12, ...common })
    expect(endpointCall().url.pathname).toBe('/api/admin/storage-floors/1/areas')
    expect(bodyOf(endpointCall().init)).toEqual({ name: 'Bodega RESPEL', shape: 'RECT', x: 1, y: 1, length: 20, width: 12, ...common })

    await createStorageArea(1, { name: 'Piscina', shape: 'ELLIPSE', x: 1, y: 5, radius_x: 6, radius_y: 4, ...common })
    expect(bodyOf(endpointCall().init)).toEqual({ name: 'Piscina', shape: 'ELLIPSE', x: 1, y: 5, radius_x: 6, radius_y: 4, ...common })

    await createStorageArea(1, { name: 'Patio', shape: 'POLYGON', x: 1, y: 20, points: [[0, 0], [4, 0], [0, 3]], ...common })
    expect(bodyOf(endpointCall().init)).toEqual({ name: 'Patio', shape: 'POLYGON', x: 1, y: 20, points: [[0, 0], [4, 0], [0, 3]], ...common })
  })

  test('spec 026 FR-010 §4 updateStorageArea hace PUT del documento completo con expected_version', async () => {
    fetchMock.mockResolvedValue(fakeResponse(200, { data: { id: 7, version: 4 } }))
    const payload = {
      expected_version: 3,
      name: 'Bodega',
      x: 1,
      y: 1,
      length: 20,
      width: 12,
      radius_x: null,
      radius_y: null,
      points: null,
      layout: { dir: 'V' as const, at: 8, a: { space_id: 12 }, b: { key: 'tmp-1' } },
      spaces: [],
    }

    const result = await updateStorageArea(7, payload)

    expect(endpointCall().url.pathname).toBe('/api/admin/storage-areas/7')
    expect(endpointCall().init.method).toBe('PUT')
    expect(bodyOf(endpointCall().init)).toEqual(payload)
    expect(result).toEqual({ id: 7, version: 4 })

    fetchMock.mockResolvedValue(fakeResponse(204, null))
    await deleteStorageArea(7, 4)
    expect(endpointCall().init.method).toBe('DELETE')
    expect(endpointCall().url.pathname).toBe('/api/admin/storage-areas/7')
    expect(bodyOf(endpointCall().init)).toEqual({ expected_version: 4 })
  })

  test('spec 026 FR-010 FR-009 storageRejectionOf da forma única a 409 AREA_CHANGED y 422 con código', async () => {
    fetchMock.mockResolvedValue(fakeResponse(409, { message: 'Cambió.', code: 'AREA_CHANGED', current_version: 5 }))
    const conflict = await updateStorageArea(7, { expected_version: 3 } as never).catch((error: unknown) => error)
    expect(conflict).toBeInstanceOf(ConflictError)
    expect(storageRejectionOf(conflict)).toEqual({ status: 409, code: 'AREA_CHANGED', message: 'Cambió.', current_version: 5 })

    fetchMock.mockResolvedValue(
      fakeResponse(422, { message: 'Tiene residuos.', code: 'SPACE_HAS_STOCK', space_ids: [12, 13], errors: { layout: ['El espacio tiene residuos.'] } })
    )
    const stock = await updateStorageArea(7, { expected_version: 3 } as never).catch((error: unknown) => error)
    expect(storageRejectionOf(stock)).toEqual({
      status: 422,
      code: 'SPACE_HAS_STOCK',
      message: 'El espacio tiene residuos.',
      space_ids: [12, 13],
      field_errors: { layout: 'El espacio tiene residuos.' },
    })

    fetchMock.mockResolvedValue(fakeResponse(422, { message: 'Geometría.', code: 'INVALID_GEOMETRY', errors: { 'layout.at': ['La línea cae fuera.'] } }))
    const geometry = await updateStorageArea(7, { expected_version: 3 } as never).catch((error: unknown) => error)
    expect(storageRejectionOf(geometry)).toMatchObject({ status: 422, code: 'INVALID_GEOMETRY', field_errors: { 'layout.at': 'La línea cae fuera.' } })

    expect(storageRejectionOf(new Error('x'))).toBeNull()
  })

  test('spec 026 FR-004 toNumberOr convierte decimales del servidor ("20000.000")', () => {
    expect(toNumberOr('20000.000', 0)).toBe(20000)
    expect(toNumberOr(15, 0)).toBe(15)
    expect(toNumberOr(null, 0)).toBe(0)
    expect(toNumberOr('abc', 1)).toBe(1)
  })
})
