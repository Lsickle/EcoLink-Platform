import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { fetchCollectionRoutePendingItems, fetchCollectionRouteResources, fetchServiceRequests } from './api'

// Spec 012 (contracts/api.md): recursos de la cabecera en una sola llamada,
// filtro de departamento en pendientes y `schedulable=1` en solicitudes.
describe('endpoints nuevos del planificador (spec 012)', () => {
  const fetchMock = vi.fn()

  beforeEach(() => {
    fetchMock.mockResolvedValue({ ok: true, status: 200, json: () => Promise.resolve({ data: [] }) })
    vi.stubGlobal('fetch', fetchMock)
  })

  afterEach(() => {
    fetchMock.mockReset()
    vi.unstubAllGlobals()
  })

  function endpointUrl(pathname: string): URL {
    const urls = fetchMock.mock.calls.map(([url]) => new URL(String(url)))
    const found = urls.find((url) => url.pathname === pathname)
    if (!found) throw new Error(`No se llamó a ${pathname}.`)
    return found
  }

  test('resources: sin organización no manda parámetros (tenant)', async () => {
    await fetchCollectionRouteResources()
    expect(endpointUrl('/api/admin/collection-routes/resources').search).toBe('')
  })

  test('resources: el staff manda organization_id', async () => {
    await fetchCollectionRouteResources({ organizationId: 31 })
    expect(endpointUrl('/api/admin/collection-routes/resources').searchParams.get('organization_id')).toBe('31')
  })

  test('pending-items acepta department_id', async () => {
    await fetchCollectionRoutePendingItems({ departmentId: 11 })
    expect(endpointUrl('/api/admin/collection-routes/pending-items').searchParams.get('department_id')).toBe('11')
  })

  test('service-requests manda schedulable=1 solo si se pide', async () => {
    await fetchServiceRequests({ schedulable: true })
    expect(endpointUrl('/api/admin/service-requests').searchParams.get('schedulable')).toBe('1')
    fetchMock.mockClear()
    await fetchServiceRequests({})
    expect(endpointUrl('/api/admin/service-requests').searchParams.has('schedulable')).toBe(false)
  })
})
