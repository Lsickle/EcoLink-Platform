import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { fetchCollectionRouteUnloadBranches } from './api'

// Spec 012: GET /api/admin/collection-routes/unload-branches (contracts/api.md).
describe('fetchCollectionRouteUnloadBranches', () => {
  const fetchMock = vi.fn()

  beforeEach(() => {
    fetchMock.mockResolvedValue({ ok: true, status: 200, json: () => Promise.resolve({ data: [] }) })
    vi.stubGlobal('fetch', fetchMock)
  })

  // `apiFetch` puede pedir antes `/sanctum/csrf-cookie`: se toma la llamada al endpoint.
  function endpointUrl(): URL {
    const urls = fetchMock.mock.calls.map(([url]) => new URL(String(url)))
    const found = urls.find((url) => url.pathname === '/api/admin/collection-routes/unload-branches')
    if (!found) throw new Error('No se llamó al endpoint de sedes de descargue.')
    return found
  }

  afterEach(() => {
    fetchMock.mockReset()
    vi.unstubAllGlobals()
  })

  test('manda cada service_request_id como service_request_ids[] y el organization_id', async () => {
    await fetchCollectionRouteUnloadBranches({ serviceRequestIds: [812, 830], organizationId: 31 })

    const parsed = endpointUrl()
    expect(parsed.searchParams.getAll('service_request_ids[]')).toEqual(['812', '830'])
    expect(parsed.searchParams.get('organization_id')).toBe('31')
  })

  test('sin ids ni organización no manda parámetros (solo sedes propias)', async () => {
    await fetchCollectionRouteUnloadBranches({ serviceRequestIds: [] })

    const parsed = endpointUrl()
    expect(parsed.search).toBe('')
  })
})
