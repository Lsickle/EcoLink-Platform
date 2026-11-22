import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { downloadWasteBulkImportTemplate, fetchOrganizations, fetchServiceRequests, fetchTreatmentApprovals, fetchUnloadRequests } from './api'

// Respuesta mínima de `fetch` (el `Response` de Node no acepta el `Blob` de jsdom).
function fakeResponse(status: number, body: unknown = null) {
  return {
    ok: status >= 200 && status < 300,
    status,
    json: () => Promise.resolve(body),
    blob: () => Promise.resolve(new Blob(['xlsx'])),
  }
}

// Carga Masiva de Residuos con plantilla Excel (specs/003, US4, FR-019):
// GET /api/admin/wastes/bulk-import/template?on_behalf_of_organization_id=
describe('downloadWasteBulkImportTemplate', () => {
  const fetchMock = vi.fn()
  let clickSpy: ReturnType<typeof vi.spyOn>
  let downloadedAs: string[]

  beforeEach(() => {
    downloadedAs = []
    fetchMock.mockResolvedValue(fakeResponse(200))
    vi.stubGlobal('fetch', fetchMock)
    URL.createObjectURL = vi.fn().mockReturnValue('blob:mock-url')
    URL.revokeObjectURL = vi.fn()
    clickSpy = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(function (this: HTMLAnchorElement) {
      downloadedAs.push(this.download)
    })
  })

  afterEach(() => {
    clickSpy?.mockRestore()
    fetchMock.mockReset()
    vi.unstubAllGlobals()
  })

  test('pide la plantilla con la organización indicada y la guarda como .xlsx', async () => {
    await downloadWasteBulkImportTemplate({ onBehalfOfOrganizationId: 42 })

    expect(fetchMock).toHaveBeenCalledTimes(1)
    const [url, init] = fetchMock.mock.calls[0]
    const parsed = new URL(String(url))
    expect(parsed.pathname).toBe('/api/admin/wastes/bulk-import/template')
    expect(parsed.searchParams.get('on_behalf_of_organization_id')).toBe('42')
    expect(init).toMatchObject({ credentials: 'include' })
    expect(downloadedAs).toEqual(['plantilla-carga-masiva-residuos.xlsx'])
  })

  test('sin organización indicada no manda el parámetro (propio tenant)', async () => {
    await downloadWasteBulkImportTemplate()

    const parsed = new URL(String(fetchMock.mock.calls[0][0]))
    expect(parsed.pathname).toBe('/api/admin/wastes/bulk-import/template')
    expect(parsed.searchParams.has('on_behalf_of_organization_id')).toBe(false)
  })

  test('si el backend rechaza, propaga su mensaje y no descarga nada', async () => {
    fetchMock.mockResolvedValue(fakeResponse(403, { message: 'No tienes una relación activa con este Generador.' }))

    await expect(downloadWasteBulkImportTemplate({ onBehalfOfOrganizationId: 7 })).rejects.toThrow(
      'No tienes una relación activa con este Generador.'
    )
    expect(downloadedAs).toEqual([])
  })
})

// Spec 008 (contracts/api.md): acciones del Subgestor sobre la evaluación,
// bajo `/api/admin/treatment-approvals/{id}/intermediary/*`. La ruta
// `approve-final` se eliminó.
describe('acciones del Subgestor sobre una evaluación de tratamiento (spec 008)', () => {
  const fetchMock = vi.fn()

  beforeEach(() => {
    fetchMock.mockResolvedValue(fakeResponse(200, { treatment_approval: {} }))
    vi.stubGlobal('fetch', fetchMock)
  })

  afterEach(() => {
    fetchMock.mockReset()
    vi.unstubAllGlobals()
  })

  function lastCall() {
    const [url, init] = fetchMock.mock.calls[fetchMock.mock.calls.length - 1]
    return { path: new URL(String(url)).pathname, init: init as RequestInit }
  }

  test.each([
    ['approveTreatmentApprovalIntermediaryTechnical', 'approve-technical'],
    ['quoteTreatmentApprovalIntermediary', 'quote'],
    ['negotiateTreatmentApprovalIntermediary', 'negotiate'],
    ['approveTreatmentApprovalIntermediaryCommercial', 'approve-commercial'],
    ['cancelTreatmentApprovalIntermediary', 'cancel'],
  ] as const)('%s hace POST a …/intermediary/%s', async (fn, route) => {
    const api = await import('./api')
    await (api[fn] as (id: number) => Promise<unknown>)(5)

    const { path, init } = lastCall()
    expect(path).toBe(`/api/admin/treatment-approvals/5/intermediary/${route}`)
    expect(init.method).toBe('POST')
  })

  test.each([
    ['rejectTreatmentApprovalIntermediaryTechnical', 'reject-technical'],
    ['rejectTreatmentApprovalIntermediaryCommercial', 'reject-commercial'],
  ] as const)('%s envía el motivo como `notes`', async (fn, route) => {
    const api = await import('./api')
    await (api[fn] as (id: number, payload: { notes: string }) => Promise<unknown>)(5, { notes: 'Motivo' })

    const { path, init } = lastCall()
    expect(path).toBe(`/api/admin/treatment-approvals/5/intermediary/${route}`)
    expect(JSON.parse(String(init.body))).toEqual({ notes: 'Motivo' })
  })

  test('ya no existe el cliente de la aprobación final', async () => {
    const api = await import('./api')
    expect('approveTreatmentApprovalFinal' in api).toBe(false)
  })
})

// Spec 009 (contracts/api.md, T026): el Generador crea su propia solicitud de
// descargue. Endpoints de apoyo al formulario + editar/borrar el Borrador.
describe('Solicitudes de Descargue del Generador (spec 009)', () => {
  const fetchMock = vi.fn()

  beforeEach(() => {
    fetchMock.mockResolvedValue(fakeResponse(200, {}))
    vi.stubGlobal('fetch', fetchMock)
  })

  afterEach(() => {
    fetchMock.mockReset()
    vi.unstubAllGlobals()
  })

  function lastCall() {
    const [url, init] = fetchMock.mock.calls[fetchMock.mock.calls.length - 1]
    const parsed = new URL(String(url))
    return { path: parsed.pathname, search: parsed.searchParams, init: (init ?? {}) as RequestInit }
  }

  test('fetchUnloadRequestCounterparties hace GET a …/counterparties', async () => {
    const api = await import('./api')
    await api.fetchUnloadRequestCounterparties()

    const { path, search, init } = lastCall()
    expect(path).toBe('/api/admin/unload-requests/counterparties')
    expect(search.has('organization_id')).toBe(false)
    expect(init.method ?? 'GET').toBe('GET')
  })

  test('fetchUnloadRequestCounterparties pasa organization_id (personal de EcoLink)', async () => {
    const api = await import('./api')
    await api.fetchUnloadRequestCounterparties({ organizationId: 4 })

    expect(lastCall().search.get('organization_id')).toBe('4')
  })

  test('fetchUnloadRequestReceivingBranches manda target_organization_id', async () => {
    const api = await import('./api')
    await api.fetchUnloadRequestReceivingBranches(12)

    const { path, search } = lastCall()
    expect(path).toBe('/api/admin/unload-requests/receiving-branches')
    expect(search.get('target_organization_id')).toBe('12')
  })

  test('fetchUnloadRequestEligibleWastes manda destinatario, origen y receptora', async () => {
    const api = await import('./api')
    await api.fetchUnloadRequestEligibleWastes({ targetOrganizationId: 12, originBranchId: 3, receivingBranchId: 5 })

    const { path, search } = lastCall()
    expect(path).toBe('/api/admin/unload-requests/eligible-wastes')
    expect(search.get('target_organization_id')).toBe('12')
    expect(search.get('origin_branch_id')).toBe('3')
    expect(search.get('receiving_branch_id')).toBe('5')
  })

  test('fetchUnloadRequestEligibleWastes omite receiving_branch_id si no viene', async () => {
    const api = await import('./api')
    await api.fetchUnloadRequestEligibleWastes({ targetOrganizationId: 12, originBranchId: 3 })

    expect(lastCall().search.has('receiving_branch_id')).toBe(false)
  })

  test('fetchUnloadRequestReceivingBranches manda organization_id para el personal de EcoLink', async () => {
    const api = await import('./api')
    await api.fetchUnloadRequestReceivingBranches(12, { organizationId: 2 })

    expect(lastCall().search.get('organization_id')).toBe('2')
  })

  test('fetchUnloadRequestEligibleWastes manda organization_id para el personal de EcoLink', async () => {
    const api = await import('./api')
    await api.fetchUnloadRequestEligibleWastes({ targetOrganizationId: 12, originBranchId: 3, organizationId: 2 })

    expect(lastCall().search.get('organization_id')).toBe('2')
  })

  const payload = {
    target_organization_id: 12,
    receiving_branch_id: 5,
    origin_branch_id: 3,
    vehicle_id: null,
    transport_personnel_id: null,
    estimated_arrival_at: '2026-11-10T08:00:00-05:00',
    priority: 'NORMAL',
    items: [{ waste_id: 7, requested_quantity: 120.5, unit_of_measure: 'KG', packaging_type: 'Caneca' }],
  }

  test('createUnloadRequest envía target_organization_id en el cuerpo', async () => {
    const api = await import('./api')
    await api.createUnloadRequest(payload)

    const { path, init } = lastCall()
    expect(path).toBe('/api/admin/unload-requests')
    expect(init.method).toBe('POST')
    expect(JSON.parse(String(init.body))).toEqual(payload)
  })

  test('updateUnloadRequest hace PUT a …/{id} con el mismo cuerpo que store', async () => {
    const api = await import('./api')
    await api.updateUnloadRequest(9, payload)

    const { path, init } = lastCall()
    expect(path).toBe('/api/admin/unload-requests/9')
    expect(init.method).toBe('PUT')
    expect(JSON.parse(String(init.body))).toEqual(payload)
  })

  test('deleteUnloadRequest hace DELETE a …/{id} y acepta 204', async () => {
    fetchMock.mockResolvedValue(fakeResponse(204))
    const api = await import('./api')
    await api.deleteUnloadRequest(9)

    const { path, init } = lastCall()
    expect(path).toBe('/api/admin/unload-requests/9')
    expect(init.method).toBe('DELETE')
  })

  test('fetchUnloadRequests acepta el estado INTERMEDIARY_APPROVED', async () => {
    const api = await import('./api')
    await api.fetchUnloadRequests({ status: 'INTERMEDIARY_APPROVED' })

    expect(lastCall().search.get('status')).toBe('INTERMEDIARY_APPROVED')
  })
})

// Spec 009: 409 cuando la franja de la cita cambió mientras tanto. El panel
// lo distingue para avisar y recargar, en vez de mostrar un error genérico.
describe('409 en la cita de recepción (spec 009)', () => {
  afterEach(() => {
    vi.unstubAllGlobals()
  })

  test('se convierte en ConflictError, que sigue siendo un Error con el mensaje del servidor', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(fakeResponse(409, { message: 'La franja cambió mientras tanto.' })))
    const api = await import('./api')

    const error = await api.updateReceptionSchedule(77, {
      scheduled_date: '2026-11-10',
      scheduled_start_at: '2026-11-10T13:00:00.000Z',
      scheduled_end_at: '2026-11-10T14:00:00.000Z',
    }).catch((e: unknown) => e)

    expect(error).toBeInstanceOf(api.ConflictError)
    expect(error).toBeInstanceOf(Error)
    expect((error as Error).message).toBe('La franja cambió mientras tanto.')
  })

  test('fetchPlantReceptionSchedules manda start_from/start_to codificados', async () => {
    const fetchMock = vi.fn().mockResolvedValue(fakeResponse(200, { data: [] }))
    vi.stubGlobal('fetch', fetchMock)
    const api = await import('./api')

    await api.fetchPlantReceptionSchedules({
      receivingBranchId: 3,
      startFrom: '2026-07-20T00:00:00+05:00',
      startTo: '2026-07-26T23:59:59.999Z',
    })

    const url = String(fetchMock.mock.calls[fetchMock.mock.calls.length - 1][0])
    expect(url).toContain('start_from=2026-07-20T00%3A00%3A00%2B05%3A00')
    const parsed = new URL(url)
    expect(parsed.searchParams.get('start_from')).toBe('2026-07-20T00:00:00+05:00')
    expect(parsed.searchParams.get('start_to')).toBe('2026-07-26T23:59:59.999Z')
  })
})

// Spec 010 (contracts/api.md, T013): la planta programa la cita (Borrador),
// la mueve, la notifica por correo y la quita o la cancela y notifica.
describe('Cita de recepción en planta (spec 010)', () => {
  const fetchMock = vi.fn()

  beforeEach(() => {
    fetchMock.mockResolvedValue(fakeResponse(200, {}))
    vi.stubGlobal('fetch', fetchMock)
  })

  afterEach(() => {
    fetchMock.mockReset()
    vi.unstubAllGlobals()
  })

  function lastCall() {
    const [url, init] = fetchMock.mock.calls[fetchMock.mock.calls.length - 1]
    const parsed = new URL(String(url))
    return { path: parsed.pathname, search: parsed.searchParams, init: (init ?? {}) as RequestInit }
  }

  const slot = {
    scheduled_date: '2026-11-10',
    scheduled_start_at: '2026-11-10T13:00:00.000Z',
    scheduled_end_at: '2026-11-10T14:00:00.000Z',
  }

  test('fetchUnloadRequests manda los filtros del panel de pendientes', async () => {
    const api = await import('./api')
    await api.fetchUnloadRequests({
      receivingBranchId: 27,
      status: 'APPROVED',
      serviceModality: 'SELF_TRANSPORT',
      withoutReceptionSchedule: true,
    })

    const { search } = lastCall()
    expect(search.get('receiving_branch_id')).toBe('27')
    expect(search.get('status')).toBe('APPROVED')
    expect(search.get('service_modality')).toBe('SELF_TRANSPORT')
    expect(search.get('without_reception_schedule')).toBe('1')
  })

  test('fetchUnloadRequests no manda without_reception_schedule si no se pide', async () => {
    const api = await import('./api')
    await api.fetchUnloadRequests({ status: 'APPROVED' })

    expect(lastCall().search.has('without_reception_schedule')).toBe(false)
    expect(lastCall().search.has('service_modality')).toBe(false)
  })

  test('fetchPlantReceptionSchedules acepta los estados nuevos (DRAFT/SCHEDULED/CANCELLED)', async () => {
    fetchMock.mockResolvedValue(fakeResponse(200, { data: [] }))
    const api = await import('./api')
    await api.fetchPlantReceptionSchedules({ receivingBranchId: 27, status: 'SCHEDULED' })

    const { path, search } = lastCall()
    expect(path).toBe('/api/admin/plant-reception-schedules')
    expect(search.get('status')).toBe('SCHEDULED')
  })

  test('createReceptionSchedule hace POST a …/unload-requests/{id}/reception-schedule con los 3 campos', async () => {
    const api = await import('./api')
    await api.createReceptionSchedule(7, slot)

    const { path, init } = lastCall()
    expect(path).toBe('/api/admin/unload-requests/7/reception-schedule')
    expect(init.method).toBe('POST')
    expect(JSON.parse(String(init.body))).toEqual(slot)
  })

  // /code-review: concurrencia optimista con el `updated_at` de la cita vista.
  test('updateReceptionSchedule hace PATCH a …/plant-reception-schedules/{id} con expected_updated_at', async () => {
    const api = await import('./api')
    await api.updateReceptionSchedule(12, { ...slot, expected_updated_at: '2030-11-10T17:00:00Z' })

    const { path, init } = lastCall()
    expect(path).toBe('/api/admin/plant-reception-schedules/12')
    expect(init.method).toBe('PATCH')
    expect(JSON.parse(String(init.body))).toEqual({ ...slot, expected_updated_at: '2030-11-10T17:00:00Z' })
  })

  test('updateReceptionSchedule convierte el 409 en ConflictError', async () => {
    fetchMock.mockResolvedValue(fakeResponse(409, { message: 'La cita cambió mientras tanto.' }))
    const api = await import('./api')

    const error = await api
      .updateReceptionSchedule(12, { ...slot, expected_updated_at: '2030-11-10T17:00:00Z' })
      .catch((e: unknown) => e)

    expect(error).toBeInstanceOf(api.ConflictError)
  })

  test('notifyReceptionSchedule hace POST a …/notify y devuelve la cita y la notificación', async () => {
    const response = {
      plant_reception_schedule: { id: 12, status: 'SCHEDULED' },
      notification: { id: 3, kind: 'SCHEDULED', recipients: [{ email: 'a***@immetal.com', source: 'LOGISTICS', status: 'QUEUED' }] },
    }
    fetchMock.mockResolvedValue(fakeResponse(200, response))
    const api = await import('./api')

    const result = await api.notifyReceptionSchedule(12, { expectedUpdatedAt: '2030-11-10T17:00:00Z' })

    const { path, init } = lastCall()
    expect(path).toBe('/api/admin/plant-reception-schedules/12/notify')
    expect(init.method).toBe('POST')
    expect(JSON.parse(String(init.body))).toEqual({ expected_updated_at: '2030-11-10T17:00:00Z' })
    expect(result).toEqual(response)
  })

  test('notifyReceptionSchedule sin destinatarios es un ApiValidationError con la clave recipients', async () => {
    fetchMock.mockResolvedValue(
      fakeResponse(422, {
        message: 'No hay destinatarios con correo para notificar este agendamiento.',
        errors: { recipients: ['No hay destinatarios con correo para notificar este agendamiento.'] },
      })
    )
    const api = await import('./api')

    const error = await api
      .notifyReceptionSchedule(12, { expectedUpdatedAt: '2030-11-10T17:00:00Z' })
      .catch((e: unknown) => e)

    expect(error).toBeInstanceOf(api.ApiValidationError)
    expect((error as InstanceType<typeof api.ApiValidationError>).firstError('recipients')).toBe(
      'No hay destinatarios con correo para notificar este agendamiento.'
    )
  })

  test('removeReceptionSchedule hace DELETE y devuelve null con 204 (Borrador)', async () => {
    fetchMock.mockResolvedValue(fakeResponse(204))
    const api = await import('./api')

    const result = await api.removeReceptionSchedule(12, { expectedUpdatedAt: '2030-11-10T17:00:00Z' })

    const { path, init } = lastCall()
    expect(path).toBe('/api/admin/plant-reception-schedules/12')
    expect(init.method).toBe('DELETE')
    expect(JSON.parse(String(init.body))).toEqual({ expected_updated_at: '2030-11-10T17:00:00Z' })
    expect(result).toBeNull()
  })

  test('removeReceptionSchedule devuelve la cita cancelada y la notificación con 200 (Programada)', async () => {
    const response = {
      plant_reception_schedule: { id: 12, status: 'CANCELLED' },
      notification: { id: 4, kind: 'CANCELLED', recipients: [] },
    }
    fetchMock.mockResolvedValue(fakeResponse(200, response))
    const api = await import('./api')

    expect(await api.removeReceptionSchedule(12, { expectedUpdatedAt: '2030-11-10T17:00:00Z' })).toEqual(response)
  })

  // /code-review: sedes receptoras visibles para el actor, sin recorrer las solicitudes.
  test('fetchReceptionBranches hace GET a …/plant-reception-schedules/branches', async () => {
    const api = await import('./api')
    await api.fetchReceptionBranches()

    const { path, search, init } = lastCall()
    expect(path).toBe('/api/admin/plant-reception-schedules/branches')
    expect(search.has('organization_id')).toBe(false)
    expect(init.method ?? 'GET').toBe('GET')
  })

  test('fetchReceptionBranches pasa organization_id para el personal de EcoLink', async () => {
    const api = await import('./api')
    await api.fetchReceptionBranches({ organizationId: 5 })

    expect(lastCall().search.get('organization_id')).toBe('5')
  })

  test('fetchReceptionScheduleNotifications hace GET a …/notifications', async () => {
    const api = await import('./api')
    await api.fetchReceptionScheduleNotifications(12)

    const { path, init } = lastCall()
    expect(path).toBe('/api/admin/plant-reception-schedules/12/notifications')
    expect(init.method ?? 'GET').toBe('GET')
  })
})

// Spec 011 (T028, contracts/api.md): la decisión es sobre la solicitud
// completa; las rutas por ítem se retiraron.
describe('Decisión de la Solicitud de Cargue (spec 011)', () => {
  const fetchMock = vi.fn()

  beforeEach(() => {
    fetchMock.mockResolvedValue(fakeResponse(200, { service_request: { id: 7 } }))
    vi.stubGlobal('fetch', fetchMock)
  })

  afterEach(() => {
    fetchMock.mockReset()
    vi.unstubAllGlobals()
  })

  function lastCall() {
    const [url, init] = fetchMock.mock.calls[fetchMock.mock.calls.length - 1]
    const parsed = new URL(String(url))
    return { path: parsed.pathname, init: (init ?? {}) as RequestInit }
  }

  test('approveServiceRequest hace POST a …/{id}/approve con expected_status', async () => {
    const api = await import('./api')
    await api.approveServiceRequest(7, { expectedStatus: 'UNDER_REVIEW' })

    const { path, init } = lastCall()
    expect(path).toBe('/api/admin/service-requests/7/approve')
    expect(init.method).toBe('POST')
    expect(JSON.parse(String(init.body))).toEqual({ expected_status: 'UNDER_REVIEW' })
  })

  test('rejectServiceRequest hace POST a …/{id}/reject con expected_status y reason', async () => {
    const api = await import('./api')
    await api.rejectServiceRequest(7, { expectedStatus: 'INTERMEDIARY_APPROVED', reason: 'Cantidades erradas.' })

    const { path, init } = lastCall()
    expect(path).toBe('/api/admin/service-requests/7/reject')
    expect(init.method).toBe('POST')
    expect(JSON.parse(String(init.body))).toEqual({ expected_status: 'INTERMEDIARY_APPROVED', reason: 'Cantidades erradas.' })
  })

  test('un 409 se convierte en ConflictError', async () => {
    fetchMock.mockResolvedValue(fakeResponse(409, { message: 'La solicitud cambió.', service_request: { id: 7 } }))
    const api = await import('./api')

    await expect(api.approveServiceRequest(7, { expectedStatus: 'UNDER_REVIEW' })).rejects.toBeInstanceOf(api.ConflictError)
  })

  test('ya no existen las decisiones por ítem', async () => {
    const api = await import('./api')
    expect('approveServiceRequestItem' in api).toBe(false)
    expect('rejectServiceRequestItem' in api).toBe(false)
  })
})

// Spec 017 (T031, contracts/api.md): `active=0` en el listado de organizaciones
// (organizaciones por revisar: Prospecto sin activar, aclaración 4).
describe('fetchOrganizations con active (spec 017 T031)', () => {
  const fetchMock = vi.fn()

  beforeEach(() => {
    fetchMock.mockResolvedValue(fakeResponse(200, { data: [], kpis: [] }))
    vi.stubGlobal('fetch', fetchMock)
  })

  afterEach(() => {
    fetchMock.mockReset()
    vi.unstubAllGlobals()
  })

  const lastSearch = () => new URL(String(fetchMock.mock.calls.at(-1)?.[0])).searchParams

  test('active: false manda active=0 junto con el estado', async () => {
    await fetchOrganizations({ status: 'PRO', active: false })
    expect(lastSearch().get('status')).toBe('PRO')
    expect(lastSearch().get('active')).toBe('0')
  })

  test('sin active no manda el parámetro', async () => {
    await fetchOrganizations({ status: 'PRO' })
    expect(lastSearch().has('active')).toBe(false)
  })
})

// Spec 017 (T022, contracts/api.md, aclaración 6): `awaiting=me` en los tres
// listados de "por aprobar / por responder".
describe('awaiting=me en los listados (spec 017 T022)', () => {
  const fetchMock = vi.fn()

  beforeEach(() => {
    fetchMock.mockResolvedValue(fakeResponse(200, { data: [] }))
    vi.stubGlobal('fetch', fetchMock)
  })

  afterEach(() => {
    fetchMock.mockReset()
    vi.unstubAllGlobals()
  })

  const lastUrl = () => new URL(String(fetchMock.mock.calls.at(-1)?.[0]))

  test.each([
    ['service-requests', () => fetchServiceRequests({ awaiting: 'me' }), () => fetchServiceRequests({})],
    ['unload-requests', () => fetchUnloadRequests({ awaiting: 'me' }), () => fetchUnloadRequests({})],
    ['treatment-approvals', () => fetchTreatmentApprovals({ awaiting: 'me' }), () => fetchTreatmentApprovals({})],
  ] as const)('%s manda awaiting=me solo si se pide', async (path, withAwaiting, without) => {
    await withAwaiting()
    expect(lastUrl().pathname).toBe(`/api/admin/${path}`)
    expect(lastUrl().searchParams.get('awaiting')).toBe('me')

    await without()
    expect(lastUrl().searchParams.has('awaiting')).toBe(false)
  })
})

// Spec 017 (aclaraciones 14–15): `own=1` en Cargue y Descargue, y
// `perspective=owner` + `technical_status` libre en Evaluaciones.
describe('own y perspective en los listados (spec 017)', () => {
  const fetchMock = vi.fn()

  beforeEach(() => {
    fetchMock.mockResolvedValue(fakeResponse(200, { data: [] }))
    vi.stubGlobal('fetch', fetchMock)
  })

  afterEach(() => {
    fetchMock.mockReset()
    vi.unstubAllGlobals()
  })

  const lastSearch = () => new URL(String(fetchMock.mock.calls.at(-1)?.[0])).searchParams

  test.each([
    ['service-requests', () => fetchServiceRequests({ status: 'in_progress', own: true }), () => fetchServiceRequests({})],
    ['unload-requests', () => fetchUnloadRequests({ status: 'in_progress', own: true }), () => fetchUnloadRequests({})],
  ] as const)('%s manda own=1 solo si se pide', async (_path, withOwn, without) => {
    await withOwn()
    expect(lastSearch().get('own')).toBe('1')
    expect(lastSearch().get('status')).toBe('in_progress')

    await without()
    expect(lastSearch().has('own')).toBe(false)
  })

  test('treatment-approvals manda perspective=owner y el estado técnico tal cual', async () => {
    await fetchTreatmentApprovals({ technicalStatus: 'PENDING', perspective: 'owner' })
    expect(lastSearch().get('perspective')).toBe('owner')
    expect(lastSearch().get('technical_status')).toBe('PENDING')

    await fetchTreatmentApprovals({})
    expect(lastSearch().has('perspective')).toBe(false)
  })
})

// Spec 001 (contracts/api.md, T034): la carga masiva de Generadores va en
// cola. POST devuelve 202 con la carga; historial, detalle y corrección del
// correo del administrador invitado (FR-009, FR-020, FR-023).
describe('Carga masiva de Generadores en segundo plano (spec 001)', () => {
  const fetchMock = vi.fn()

  const queued = {
    uuid: '6f1c2b9e-0000-4000-8000-000000000001',
    status: 'QUEUED',
    acting_organization: { id: 12, legal_name: 'Subgestor S.A.S.' },
    link_as: null,
    original_filename: 'clientes.xlsx',
    file_available: true,
    total_rows: 0,
    processed_rows: 0,
    created: 0,
    linked_existing: 0,
    error_count: 0,
    failed_at_row: null,
    failure_reason: null,
    created_at: '2026-11-19T15:04:05Z',
    started_at: null,
    finished_at: null,
    errors: [],
    items: null,
  }

  beforeEach(() => {
    vi.stubGlobal('fetch', fetchMock)
  })

  afterEach(() => {
    fetchMock.mockReset()
    vi.unstubAllGlobals()
  })

  function lastCall() {
    const [url, init] = fetchMock.mock.calls[fetchMock.mock.calls.length - 1]
    const parsed = new URL(String(url))
    return { path: parsed.pathname, search: parsed.searchParams, init: (init ?? {}) as RequestInit }
  }

  test('importGeneratorsBulk hace POST multipart y devuelve la carga del 202', async () => {
    fetchMock.mockResolvedValue(fakeResponse(202, { data: queued }))
    const api = await import('./api')
    const file = new File(['xlsx'], 'clientes.xlsx')

    const result = await api.importGeneratorsBulk(file, { onBehalfOfOrganizationId: 12, linkAs: 'gestor' })

    const { path, init } = lastCall()
    expect(path).toBe('/api/admin/generators/bulk-import')
    expect(init.method).toBe('POST')
    const body = init.body as FormData
    expect(body.get('file')).toBeInstanceOf(File)
    expect(body.get('on_behalf_of_organization_id')).toBe('12')
    expect(body.get('link_as')).toBe('gestor')
    expect(result).toEqual(queued)
  })

  test('fetchGeneratorBulkImports pide el historial paginado', async () => {
    const list = { data: [queued], meta: { current_page: 2, per_page: 10, total: 11, last_page: 2 } }
    fetchMock.mockResolvedValue(fakeResponse(200, list))
    const api = await import('./api')

    const result = await api.fetchGeneratorBulkImports({ page: 2, per_page: 10 })

    const { path, search, init } = lastCall()
    expect(path).toBe('/api/admin/generators/bulk-imports')
    expect(init.method ?? 'GET').toBe('GET')
    expect(search.get('page')).toBe('2')
    expect(search.get('per_page')).toBe('10')
    expect(search.has('on_behalf_of_organization_id')).toBe(false)
    expect(result).toEqual(list)
  })

  test('fetchGeneratorBulkImports manda on_behalf_of_organization_id (staff)', async () => {
    fetchMock.mockResolvedValue(fakeResponse(200, { data: [], meta: { current_page: 1, per_page: 20, total: 0, last_page: 1 } }))
    const api = await import('./api')

    await api.fetchGeneratorBulkImports({ page: 1, per_page: 20, on_behalf_of_organization_id: 12 })

    expect(lastCall().search.get('on_behalf_of_organization_id')).toBe('12')
  })

  test('fetchGeneratorBulkImport pide la carga por uuid y la desenvuelve de data', async () => {
    fetchMock.mockResolvedValue(fakeResponse(200, { data: { ...queued, status: 'PROCESSING' } }))
    const api = await import('./api')

    const result = await api.fetchGeneratorBulkImport(queued.uuid)

    expect(lastCall().path).toBe(`/api/admin/generators/bulk-imports/${queued.uuid}`)
    expect(result.status).toBe('PROCESSING')
  })

  test('correctGeneratorBulkImportInvitedEmail hace PUT con el correo y devuelve el ítem', async () => {
    const item = {
      row: 2,
      outcome: 'CREATED',
      legal_name: 'Generador X',
      tax_id: '900111222',
      organization_id: 5,
      branches_created: 1,
      invited_username: 'generador.x',
      invited_email: 'nu***@empresa.com',
      invitation_status: 'PENDING',
      can_correct_email: true,
    }
    fetchMock.mockResolvedValue(fakeResponse(200, { data: item }))
    const api = await import('./api')

    const result = await api.correctGeneratorBulkImportInvitedEmail(queued.uuid, 2, 'nuevo@empresa.com')

    const { path, init } = lastCall()
    expect(path).toBe(`/api/admin/generators/bulk-imports/${queued.uuid}/items/2/invited-email`)
    expect(init.method).toBe('PUT')
    expect(JSON.parse(String(init.body))).toEqual({ email: 'nuevo@empresa.com' })
    expect(result).toEqual(item)
  })

  test('correctGeneratorBulkImportInvitedEmail convierte el 422 en ApiValidationError con la clave email', async () => {
    fetchMock.mockResolvedValue(
      fakeResponse(422, {
        message: 'Este administrador ya activó su cuenta; ya no se puede corregir el correo.',
        errors: { email: ['Este administrador ya activó su cuenta; ya no se puede corregir el correo.'] },
      })
    )
    const api = await import('./api')

    const error = await api.correctGeneratorBulkImportInvitedEmail(queued.uuid, 2, 'nuevo@empresa.com').catch((e: unknown) => e)

    expect(error).toBeInstanceOf(api.ApiValidationError)
    expect((error as InstanceType<typeof api.ApiValidationError>).firstError('email')).toBe(
      'Este administrador ya activó su cuenta; ya no se puede corregir el correo.'
    )
  })
})

// Spec 018 (contracts/api.md, T019): la carga masiva de Residuos va en cola.
// POST devuelve 202 con la carga; historial y detalle por uuid (FR-014, FR-015).
describe('Carga masiva de Residuos en segundo plano (spec 018)', () => {
  const fetchMock = vi.fn()

  const queued = {
    uuid: '7a2d3c0f-0000-4000-8000-000000000018',
    status: 'QUEUED',
    acting_organization: { id: 31, legal_name: 'Generador S.A.S.' },
    original_filename: 'residuos-noviembre.xlsx',
    file_available: true,
    total_rows: null,
    processed_rows: 0,
    created: 0,
    error_count: 0,
    failed_at_row: null,
    failure_reason: null,
    created_at: '2026-11-21T15:04:05Z',
    started_at: null,
    finished_at: null,
    items: null,
  }

  beforeEach(() => {
    vi.stubGlobal('fetch', fetchMock)
  })

  afterEach(() => {
    fetchMock.mockReset()
    vi.unstubAllGlobals()
  })

  function lastCall() {
    const [url, init] = fetchMock.mock.calls[fetchMock.mock.calls.length - 1]
    const parsed = new URL(String(url))
    return { path: parsed.pathname, search: parsed.searchParams, init: (init ?? {}) as RequestInit }
  }

  test('importWastesBulk hace POST multipart y devuelve la carga del 202', async () => {
    fetchMock.mockResolvedValue(fakeResponse(202, { data: queued }))
    const api = await import('./api')

    const result = await api.importWastesBulk(new File(['xlsx'], 'residuos.xlsx'), { onBehalfOfOrganizationId: 31 })

    const { path, init } = lastCall()
    expect(path).toBe('/api/admin/wastes/bulk-import')
    expect(init.method).toBe('POST')
    const body = init.body as FormData
    expect(body.get('file')).toBeInstanceOf(File)
    expect(body.get('on_behalf_of_organization_id')).toBe('31')
    expect(result).toEqual(queued)
  })

  test('importWastesBulk sin organización no manda on_behalf_of_organization_id', async () => {
    fetchMock.mockResolvedValue(fakeResponse(202, { data: queued }))
    const api = await import('./api')

    await api.importWastesBulk(new File(['xlsx'], 'residuos.xlsx'))

    expect((lastCall().init.body as FormData).has('on_behalf_of_organization_id')).toBe(false)
  })

  test('fetchWasteBulkImports pide el historial paginado', async () => {
    const list = { data: [queued], meta: { current_page: 2, per_page: 10, total: 11, last_page: 2 } }
    fetchMock.mockResolvedValue(fakeResponse(200, list))
    const api = await import('./api')

    const result = await api.fetchWasteBulkImports({ page: 2, per_page: 10 })

    const { path, search, init } = lastCall()
    expect(path).toBe('/api/admin/wastes/bulk-imports')
    expect(init.method ?? 'GET').toBe('GET')
    expect(search.get('page')).toBe('2')
    expect(search.get('per_page')).toBe('10')
    expect(search.has('on_behalf_of_organization_id')).toBe(false)
    expect(result).toEqual(list)
  })

  test('fetchWasteBulkImports manda on_behalf_of_organization_id (staff)', async () => {
    fetchMock.mockResolvedValue(fakeResponse(200, { data: [], meta: { current_page: 1, per_page: 20, total: 0, last_page: 1 } }))
    const api = await import('./api')

    await api.fetchWasteBulkImports({ page: 1, per_page: 20, on_behalf_of_organization_id: 31 })

    expect(lastCall().search.get('on_behalf_of_organization_id')).toBe('31')
  })

  test('fetchWasteBulkImport pide la carga por uuid y la desenvuelve de data', async () => {
    fetchMock.mockResolvedValue(fakeResponse(200, { data: { ...queued, status: 'PROCESSING', total_rows: 1000 } }))
    const api = await import('./api')

    const result = await api.fetchWasteBulkImport(queued.uuid)

    expect(lastCall().path).toBe(`/api/admin/wastes/bulk-imports/${queued.uuid}`)
    expect(result.status).toBe('PROCESSING')
    expect(result.total_rows).toBe(1000)
  })

  test('fetchWasteBulkImport convierte el 404 en NotFoundError', async () => {
    fetchMock.mockResolvedValue(fakeResponse(404, { message: 'No se encontró la carga masiva.' }))
    const api = await import('./api')

    const error = await api.fetchWasteBulkImport('no-existe').catch((e: unknown) => e)

    expect(error).toBeInstanceOf(api.NotFoundError)
    expect((error as Error).message).toBe('No se encontró la carga masiva.')
  })
})
