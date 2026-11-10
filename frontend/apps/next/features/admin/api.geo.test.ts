import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'

// Spec 012b (T043, T055, T074, T095, T102, T112): cliente de ubicación de
// sedes, km, "Sugerir orden", pendientes en el mapa y lote de sugerencias.
// Hermano de `api.test.ts`, con el mismo patrón (csrf + endpoint).

function jsonResponse(body: unknown, status = 200, headers: Record<string, string> = {}) {
  return new Response(body === null ? null : JSON.stringify(body), {
    status,
    headers: body === null ? headers : { 'Content-Type': 'application/json', ...headers },
  })
}

describe('geo api client (spec 012b)', () => {
  const fetchMock = vi.fn()

  beforeEach(() => {
    vi.stubGlobal('fetch', fetchMock)
    document.cookie = 'XSRF-TOKEN=test-token'
  })

  afterEach(() => {
    fetchMock.mockReset()
    vi.unstubAllGlobals()
    document.cookie = 'XSRF-TOKEN=; expires=Thu, 01 Jan 1970 00:00:00 UTC'
  })

  function respond(body: unknown, status = 200, headers: Record<string, string> = {}) {
    fetchMock.mockResolvedValueOnce(jsonResponse({})).mockResolvedValueOnce(jsonResponse(body, status, headers))
  }

  function lastCall(): [string, RequestInit] {
    return fetchMock.mock.calls.at(-1) as [string, RequestInit]
  }

  function bodyOf(): unknown {
    return JSON.parse(lastCall()[1].body as string)
  }

  test('T043: un 503 con code se convierte en GeoServiceError, distinto del 429 de Laravel', async () => {
    const api = await import('app/features/admin/api')
    respond({ message: 'El cálculo de km y Sugerir orden no están disponibles (servicio sin configurar).', code: 'ROUTING_NOT_CONFIGURED' }, 503)
    const error = await api.fetchCollectionRouteKm(51).catch((caught: unknown) => caught)
    expect(error).toBeInstanceOf(api.GeoServiceError)
    expect((error as InstanceType<typeof api.GeoServiceError>).code).toBe('ROUTING_NOT_CONFIGURED')

    respond({ message: 'Se agotó la cuota.', code: 'GEOCODER_QUOTA_EXCEEDED', retry_after: 600 }, 503, { 'Retry-After': '600' })
    const quota = await api.fetchBranchGeolocation(140).catch((caught: unknown) => caught)
    expect((quota as InstanceType<typeof api.GeoServiceError>).retryAfterSeconds).toBe(600)

    respond({ message: 'Too Many Attempts.' }, 429, { 'Retry-After': '30' })
    const limited = await api.fetchBranchGeolocation(140).catch((caught: unknown) => caught)
    expect(limited).toBeInstanceOf(api.RateLimitError)
    expect(limited).not.toBeInstanceOf(api.GeoServiceError)

    respond({ message: 'Mantenimiento.' }, 503)
    const plain = await api.fetchBranchGeolocation(140).catch((caught: unknown) => caught)
    expect(plain).not.toBeInstanceOf(api.GeoServiceError)
    expect((plain as Error).message).toBe('Mantenimiento.')
  })

  test('T055: ubicación de la sede (ver, sugerir, confirmar) y búsqueda sin sede', async () => {
    const api = await import('app/features/admin/api')
    respond({ data: { branch_id: 140 } })
    await api.fetchBranchGeolocation(140)
    expect(lastCall()[0]).toBe('http://localhost/api/admin/branches/140/location')

    respond({ data: { candidates: [] } })
    await api.suggestBranchGeolocation(140, { expectedLocationVersion: 3 })
    expect(lastCall()[0]).toBe('http://localhost/api/admin/branches/140/location/suggest')
    expect(lastCall()[1].method).toBe('POST')
    expect(bodyOf()).toEqual({ expected_location_version: 3 })

    respond({ data: { branch_id: 140 } })
    await api.confirmBranchGeolocation(140, { expectedLocationVersion: 4, latitude: 4.6915, longitude: -74.0819, acknowledgeWarnings: true })
    expect(lastCall()[0]).toBe('http://localhost/api/admin/branches/140/location/confirm')
    expect(bodyOf()).toEqual({ expected_location_version: 4, latitude: 4.6915, longitude: -74.0819, acknowledge_warnings: true })

    respond({ data: { candidates: [], municipality_center: null, warnings: [] } })
    await api.searchGeocoding({ address: 'Cl 80 # 70-15', municipalityId: 1, departmentId: 11 })
    expect(lastCall()[0]).toBe('http://localhost/api/admin/geocoding/search')
    expect(bodyOf()).toEqual({ address: 'Cl 80 # 70-15', municipality_id: 1, department_id: 11 })
  })

  test('T055: el 422 de advertencias trae location.warnings y el 409 del dueño su code', async () => {
    const api = await import('app/features/admin/api')
    respond(
      {
        message: 'Revise las advertencias de la ubicación antes de confirmarla.',
        errors: { location: ['El punto está a 63 km de Bogotá D.C.'] },
        location: { warnings: [{ code: 'FAR_FROM_MUNICIPALITY', distance_km: 63.2, message: 'El punto está a 63 km de Bogotá D.C.' }] },
      },
      422
    )
    const error = await api.confirmBranchGeolocation(140, { expectedLocationVersion: 4, latitude: 4, longitude: -74 }).catch((caught: unknown) => caught)
    expect(error).toBeInstanceOf(api.ApiValidationError)
    expect(api.locationWarningsOf(error)).toEqual([{ code: 'FAR_FROM_MUNICIPALITY', distance_km: 63.2, message: 'El punto está a 63 km de Bogotá D.C.' }])
    expect(api.locationWarningsOf(new Error('x'))).toEqual([])

    respond({ message: 'La ubicación la confirmó la organización dueña.', code: 'LOCATION_CONFIRMED_BY_OWNER', location_version: 5 }, 409)
    const conflict = await api.suggestBranchGeolocation(140, { expectedLocationVersion: 4 }).catch((caught: unknown) => caught)
    expect(conflict).toBeInstanceOf(api.ConflictError)
    expect((conflict as InstanceType<typeof api.ConflictError>).code).toBe('LOCATION_CONFIRMED_BY_OWNER')
  })

  test('T074: Calcular km y estado liviano para el polling', async () => {
    const api = await import('app/features/admin/api')
    respond({ collection_route: { id: 51 } }, 202)
    await api.calculateCollectionRouteKm(51, { expectedVersion: 5, resetManualStopIds: [903], resetManualReturnLeg: true })
    expect(lastCall()[0]).toBe('http://localhost/api/admin/collection-routes/51/km')
    expect(lastCall()[1].method).toBe('POST')
    expect(bodyOf()).toEqual({ expected_version: 5, reset_manual_stop_ids: [903], reset_manual_return_leg: true })

    respond({ collection_route: { id: 51 } })
    await api.calculateCollectionRouteKm(51, { expectedVersion: 5 })
    expect(bodyOf()).toEqual({ expected_version: 5 })

    respond({ data: { version: 5, legs: [] } })
    await api.fetchCollectionRouteKm(51)
    expect(lastCall()[0]).toBe('http://localhost/api/admin/collection-routes/51/km')
  })

  test('T095: Sugerir orden y causa del 422 (el límite lo informa el servidor)', async () => {
    const api = await import('app/features/admin/api')
    respond({ proposal: { based_on_version: 5, stops: [] } })
    await api.suggestCollectionRouteOrder(51, { expectedVersion: 5 })
    expect(lastCall()[0]).toBe('http://localhost/api/admin/collection-routes/51/suggest-order')
    expect(bodyOf()).toEqual({ expected_version: 5, exclude_missing_locations: true })

    const message = 'Sugerir orden admite hasta 34 recolecciones con ubicación (este recorrido tiene 40).'
    respond({ message, code: 'TOO_MANY_STOPS', errors: { stops: [message] } }, 422)
    const error = await api.suggestCollectionRouteOrder(51, { expectedVersion: 5 }).catch((caught: unknown) => caught)
    expect(api.suggestOrderRejectionOf(error)).toEqual({ code: 'TOO_MANY_STOPS', message })
    expect(api.suggestOrderRejectionOf(new Error('x'))).toBeNull()
  })

  test('T102: pendientes en el mapa y detalle por service_request_ids[]', async () => {
    const api = await import('app/features/admin/api')
    respond({ data: { points: [], without_location: [], truncated: false, limit: 1000 } })
    await api.fetchCollectionRoutePendingMap({ departmentId: 11, municipalityId: 1, localityId: 11, search: 'SOL', organizationId: 7 })
    expect(lastCall()[0]).toBe(
      'http://localhost/api/admin/collection-routes/pending-items/map?department_id=11&municipality_id=1&locality_id=11&search=SOL&organization_id=7'
    )

    respond({ data: [], meta: { current_page: 1, last_page: 1, total: 0 } })
    await api.fetchCollectionRoutePendingItems({ serviceRequestIds: [812, 830], perPage: 50 })
    expect(decodeURIComponent(lastCall()[0])).toBe(
      'http://localhost/api/admin/collection-routes/pending-items?per_page=50&service_request_ids[]=812&service_request_ids[]=830'
    )
  })

  test('T112: listado de sedes por confirmar y lote de sugerencias', async () => {
    const api = await import('app/features/admin/api')
    respond({ data: [], meta: { current_page: 1, last_page: 1, total: 0 }, counts: { NONE: 0, PENDING: 0, CONFIRMED: 0 } })
    await api.fetchBranchLocationReview({ scope: 'schedulable', status: ['NONE', 'PENDING'], municipalityId: 1, search: 'Sede', page: 2, perPage: 25 })
    expect(decodeURIComponent(lastCall()[0])).toBe(
      'http://localhost/api/admin/branches/location-review?scope=schedulable&municipality_id=1&search=Sede&page=2&per_page=25&status[]=NONE&status[]=PENDING'
    )

    respond({ data: { id: 5, status: 'QUEUED' } }, 202)
    await api.createBranchGeolocationBatch({ organizationId: null, includeNotFound: false })
    expect(lastCall()[0]).toBe('http://localhost/api/admin/branches/location-suggestions/batches')
    expect(bodyOf()).toEqual({ organization_id: null, include_not_found: false })

    respond({ data: { id: 5, status: 'RUNNING' } })
    await api.fetchBranchGeolocationBatch(5)
    expect(lastCall()[0]).toBe('http://localhost/api/admin/branches/location-suggestions/batches/5')

    respond({ data: { id: 5, status: 'CANCELLED' } })
    await api.cancelBranchGeolocationBatch(5)
    expect(lastCall()[0]).toBe('http://localhost/api/admin/branches/location-suggestions/batches/5/cancel')
    expect(lastCall()[1].method).toBe('POST')

    respond({ message: 'Ya hay un lote de sugerencias en curso para este alcance.', data: { id: 4, status: 'RUNNING' } }, 409)
    const conflict = await api.createBranchGeolocationBatch({}).catch((caught: unknown) => caught)
    expect(conflict).toBeInstanceOf(api.ConflictError)
    expect((conflict as InstanceType<typeof api.ConflictError>).body?.data).toEqual({ id: 4, status: 'RUNNING' })
  })

  // Hallazgo web 2026-11-10: el lote activo del alcance, para retomar el polling al recargar.
  test('lote activo: GET batches/active, con organization_id solo si se pide; {data:null} sin lote', async () => {
    const api = await import('app/features/admin/api')
    respond({ data: { id: 7, status: 'RUNNING' } })
    const active = await api.fetchActiveBranchGeolocationBatch()
    expect(lastCall()[0]).toBe('http://localhost/api/admin/branches/location-suggestions/batches/active')
    expect(active.data).toEqual({ id: 7, status: 'RUNNING' })

    respond({ data: null })
    const none = await api.fetchActiveBranchGeolocationBatch({ organizationId: 31 })
    expect(lastCall()[0]).toBe('http://localhost/api/admin/branches/location-suggestions/batches/active?organization_id=31')
    expect(none.data).toBeNull()
  })
})
