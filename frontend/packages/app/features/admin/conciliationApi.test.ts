import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import {
  acceptConciliation,
  conciliationRejectionOf,
  counterConciliation,
  getConciliation,
  getConciliationFilters,
  getConciliationGroup,
  listConciliations,
  openConciliation,
} from './conciliationApi'
import { ApiValidationError, ConflictError } from '../../lib/api-client'
import type { ConciliationDetail } from './conciliationTypes'

function fakeResponse(status: number, body: unknown = {}) {
  return { ok: status >= 200 && status < 300, status, json: () => Promise.resolve(body), headers: new Headers() }
}

const detail = { uuid: 'c-1', reference_number: 'CNC-2026-000001', status: 'OPEN', mode: 'BILATERAL' }

// Spec 019 (T017, contracts/api.md §1–§6): rutas, métodos y cuerpos del
// cliente de la conciliación de pesos de descargue.
describe('cliente de la conciliación de pesos (spec 019)', () => {
  const fetchMock = vi.fn()

  beforeEach(() => {
    fetchMock.mockResolvedValue(fakeResponse(200, { data: detail }))
    vi.stubGlobal('fetch', fetchMock)
  })

  afterEach(() => {
    fetchMock.mockReset()
    vi.unstubAllGlobals()
  })

  function lastCall() {
    const [url, init] = fetchMock.mock.calls.at(-1) ?? []
    const parsed = new URL(String(url))
    return { path: parsed.pathname, search: parsed.searchParams, init: (init ?? {}) as RequestInit }
  }

  test('§1 bandeja: pestaña y filtros en snake_case, sin vacíos', async () => {
    fetchMock.mockResolvedValue(fakeResponse(200, { data: [], meta: { current_page: 1, last_page: 1, per_page: 20, total: 0 } }))
    await listConciliations({
      tab: 'to_conciliate',
      counterpartOrganizationId: 20,
      receivingBranchId: 9,
      weighedFrom: '2026-11-01',
      weighedTo: '2026-11-22',
      page: 2,
      perPage: 50,
    })
    const { path, search } = lastCall()
    expect(path).toBe('/api/admin/conciliations')
    expect(Object.fromEntries(search)).toEqual({
      tab: 'to_conciliate',
      counterpart_organization_id: '20',
      receiving_branch_id: '9',
      weighed_from: '2026-11-01',
      weighed_to: '2026-11-22',
      page: '2',
      per_page: '50',
    })

    await listConciliations({ tab: 'open' })
    expect(Object.fromEntries(lastCall().search)).toEqual({ tab: 'open' })
  })

  test('§1 bandeja: devuelve data y meta tal cual', async () => {
    const page = { data: [{ group_id: 812, received_weight_kg: '470.000', can_open: true }], meta: { current_page: 1, last_page: 1, per_page: 20, total: 1 } }
    fetchMock.mockResolvedValue(fakeResponse(200, page))
    await expect(listConciliations({ tab: 'to_conciliate' })).resolves.toEqual(page)
  })

  test('§1b opciones de filtros: GET filters y desempaqueta data', async () => {
    const options = {
      counterpart_organizations: [{ id: 20, name: 'Veolia' }],
      receiving_branches: [{ id: 9, name: 'Planta Norte', organization_id: 20 }],
    }
    fetchMock.mockResolvedValue(fakeResponse(200, { data: options }))
    await expect(getConciliationFilters()).resolves.toEqual(options)
    expect(lastCall().path).toBe('/api/admin/conciliations/filters')
    expect(lastCall().init.method ?? 'GET').toBe('GET')
  })

  test('§2 comparativo del grupo: desempaqueta data', async () => {
    const group = { group_id: 812, received_weight_kg: '470.000', permissions: { can_open: true, can_register_single_party: false } }
    fetchMock.mockResolvedValue(fakeResponse(200, { data: group }))
    await expect(getConciliationGroup(812)).resolves.toEqual({ kind: 'group', group })
    expect(lastCall().path).toBe('/api/admin/conciliations/groups/812')
  })

  test('§2 comparativo del grupo: si ya hay conciliación devuelve su uuid', async () => {
    fetchMock.mockResolvedValue(fakeResponse(200, { conciliation_uuid: 'c-9' }))
    await expect(getConciliationGroup(812)).resolves.toEqual({ kind: 'existing', conciliationUuid: 'c-9' })

    fetchMock.mockResolvedValue(fakeResponse(200, { data: { conciliation_uuid: 'c-8' } }))
    await expect(getConciliationGroup(812)).resolves.toEqual({ kind: 'existing', conciliationUuid: 'c-8' })
  })

  test('§3 abrir: multipart con evidence[] y cantidad como string', async () => {
    fetchMock.mockResolvedValue(fakeResponse(201, { data: detail, warnings: ['ABOVE_LOADED'] }))
    const a = new File(['a'], 'acta.pdf', { type: 'application/pdf' })
    const b = new File(['b'], 'foto.jpg', { type: 'image/jpeg' })
    const result = await openConciliation({ groupId: 812, quantityKg: 470.5, reason: 'Báscula de planta', evidence: [a, b] })

    const { path, init } = lastCall()
    expect(path).toBe('/api/admin/conciliations')
    expect(init.method).toBe('POST')
    const body = init.body as FormData
    expect(body).toBeInstanceOf(FormData)
    expect(body.get('unload_reception_group_id')).toBe('812')
    expect(body.get('quantity_kg')).toBe('470.5')
    expect(body.get('reason')).toBe('Báscula de planta')
    expect(body.getAll('evidence[]').map((file) => (file as File).name)).toEqual(['acta.pdf', 'foto.jpg'])
    // `apiFetch` no fija Content-Type con FormData (el navegador pone el boundary).
    expect((init.headers as Record<string, string>)['Content-Type']).toBeUndefined()
    expect(result).toEqual({ conciliation: detail, warnings: ['ABOVE_LOADED'] })
  })

  test('§3 abrir: sin archivos no manda evidence[] y warnings vacío por defecto', async () => {
    fetchMock.mockResolvedValue(fakeResponse(201, { data: detail }))
    const result = await openConciliation({ groupId: 812, quantityKg: '470.000', reason: 'x' })
    expect((lastCall().init.body as FormData).getAll('evidence[]')).toEqual([])
    expect((lastCall().init.body as FormData).get('quantity_kg')).toBe('470.000')
    expect(result.warnings).toEqual([])
  })

  test('§3 abrir: warnings dentro de data también se leen', async () => {
    fetchMock.mockResolvedValue(fakeResponse(201, { data: { ...detail, warnings: ['ABOVE_LOADED'] } }))
    const result = await openConciliation({ groupId: 812, quantityKg: 600, reason: 'x' })
    expect(result.warnings).toEqual(['ABOVE_LOADED'])
  })

  test('§4 detalle: GET por uuid y desempaqueta data', async () => {
    await expect(getConciliation('c-1')).resolves.toEqual(detail)
    expect(lastCall().path).toBe('/api/admin/conciliations/c-1')
  })

  // Spec 020 (T043, contracts §7): el descargue de la conciliación trae su distribución.
  test('spec 020: weight_distribution del detalle llega tal cual', async () => {
    const weightDistribution: NonNullable<ConciliationDetail['weight_distribution']> = {
      status: 'CONFIRMED',
      mode: 'AUTOMATIC',
      uuid: 'wd-9',
      can_request: false,
    }
    fetchMock.mockResolvedValue(fakeResponse(200, { data: { ...detail, weight_distribution: weightDistribution } }))
    expect((await getConciliation('c-1')).weight_distribution).toEqual(weightDistribution)
  })

  test('§5 aceptar: POST con proposal_uuid', async () => {
    await expect(acceptConciliation('c-1', { proposalUuid: 'p-2' })).resolves.toEqual(detail)
    const { path, init } = lastCall()
    expect(path).toBe('/api/admin/conciliations/c-1/accept')
    expect(init.method).toBe('POST')
    expect(JSON.parse(String(init.body))).toEqual({ proposal_uuid: 'p-2' })
  })

  test('§6 contraproponer: multipart con proposal_uuid, cantidad, motivo y evidencias', async () => {
    fetchMock.mockResolvedValue(fakeResponse(200, { data: detail, warnings: [] }))
    const file = new File(['a'], 'ticket.png', { type: 'image/png' })
    const result = await counterConciliation('c-1', { proposalUuid: 'p-2', quantityKg: 480, reason: 'Ticket propio', evidence: [file] })
    const { path, init } = lastCall()
    expect(path).toBe('/api/admin/conciliations/c-1/counter')
    expect(init.method).toBe('POST')
    const body = init.body as FormData
    expect(body.get('proposal_uuid')).toBe('p-2')
    expect(body.get('quantity_kg')).toBe('480')
    expect(body.get('reason')).toBe('Ticket propio')
    expect(body.getAll('evidence[]')).toHaveLength(1)
    expect(result).toEqual({ conciliation: detail, warnings: [] })
  })

  test('409 CONCILIATION_EXISTS llega como ConflictError con conciliation_uuid', async () => {
    fetchMock.mockResolvedValue(fakeResponse(409, { message: 'Ya existe.', code: 'CONCILIATION_EXISTS', conciliation_uuid: 'c-9' }))
    const error = await openConciliation({ groupId: 812, quantityKg: 1, reason: 'x' }).catch((e: unknown) => e)
    expect(error).toBeInstanceOf(ConflictError)
    expect(conciliationRejectionOf(error)).toEqual({ status: 409, code: 'CONCILIATION_EXISTS', message: 'Ya existe.', conciliation_uuid: 'c-9' })
  })
})

describe('conciliationRejectionOf', () => {
  test('422 con code: primer mensaje del campo', () => {
    const error = new ApiValidationError('x', { quantity_kg: ['La cantidad es igual a la rechazada.'] }, { code: 'SAME_AS_REJECTED' })
    expect(conciliationRejectionOf(error)).toEqual({ status: 422, code: 'SAME_AS_REJECTED', message: 'La cantidad es igual a la rechazada.' })
  })

  test('409 CONCILIATION_CHANGED sin uuid', () => {
    const error = new ConflictError('Cambió.', { code: 'CONCILIATION_CHANGED' })
    expect(conciliationRejectionOf(error)).toEqual({ status: 409, code: 'CONCILIATION_CHANGED', message: 'Cambió.' })
  })

  test('sin code devuelve null', () => {
    expect(conciliationRejectionOf(new ApiValidationError('x', { a: ['b'] }, {}))).toBeNull()
    expect(conciliationRejectionOf(new ConflictError('x', null))).toBeNull()
    expect(conciliationRejectionOf(new Error('x'))).toBeNull()
  })
})
