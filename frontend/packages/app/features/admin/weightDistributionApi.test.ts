import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import {
  annulWeightDistribution,
  confirmWeightDistribution,
  distributionCellKey,
  downloadWeightDistributionTemplate,
  getWeightDistribution,
  importWeightDistribution,
  listWeightDistributions,
  requestWeightDistribution,
  weightDistributionImportRejectionOf,
  saveWeightDistributionDraft,
  weightDistributionCellErrorsOf,
  weightDistributionRejectionOf,
} from './weightDistributionApi'
import { ApiValidationError, ConflictError, NotFoundError, RateLimitError } from '../../lib/api-client'

function fakeResponse(status: number, body: unknown = {}) {
  return { ok: status >= 200 && status < 300, status, json: () => Promise.resolve(body), headers: new Headers() }
}

const detail = { uuid: 'wd-1', mode: 'SUBGESTOR', status: { code: 'DRAFT', name: 'Borrador' }, version: 3 }

// Spec 020 (T018, contracts/api.md §2–§4): rutas, métodos y cuerpos del
// cliente de la distribución de pesos de descargue.
describe('cliente de la distribución de pesos (spec 020)', () => {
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
    return { path: parsed.pathname, init: (init ?? {}) as RequestInit }
  }

  test('§2 detalle: GET por uuid y desempaqueta data', async () => {
    await expect(getWeightDistribution('wd-1')).resolves.toEqual(detail)
    expect(lastCall().path).toBe('/api/admin/weight-distributions/wd-1')
    expect(lastCall().init.method ?? 'GET').toBe('GET')
  })

  test('§3 guardar borrador: PUT con expected_version y todas las celdas', async () => {
    const saved = { ...detail, version: 4 }
    fetchMock.mockResolvedValue(fakeResponse(200, { data: saved }))
    const result = await saveWeightDistributionDraft('wd-1', {
      expected_version: 3,
      cells: { '10:55:31': '120.5', '10:56:31': '0' },
    })
    const { path, init } = lastCall()
    expect(path).toBe('/api/admin/weight-distributions/wd-1')
    expect(init.method).toBe('PUT')
    expect(JSON.parse(String(init.body))).toEqual({ expected_version: 3, cells: { '10:55:31': '120.5', '10:56:31': '0' } })
    expect(result).toEqual(saved)
  })

  test('§4 confirmar: POST confirm con expected_version', async () => {
    const confirmed = { ...detail, version: 5, status: { code: 'CONFIRMED', name: 'Confirmada' } }
    fetchMock.mockResolvedValue(fakeResponse(200, { data: confirmed }))
    await expect(confirmWeightDistribution('wd-1', { expected_version: 4 })).resolves.toEqual(confirmed)
    const { path, init } = lastCall()
    expect(path).toBe('/api/admin/weight-distributions/wd-1/confirm')
    expect(init.method).toBe('POST')
    expect(JSON.parse(String(init.body))).toEqual({ expected_version: 4 })
  })

  test('409 DISTRIBUTION_CHANGED llega como ConflictError con código', async () => {
    fetchMock.mockResolvedValue(fakeResponse(409, { message: 'La distribución cambió.', code: 'DISTRIBUTION_CHANGED' }))
    const error = await confirmWeightDistribution('wd-1', { expected_version: 4 }).catch((e: unknown) => e)
    expect(error).toBeInstanceOf(ConflictError)
    expect(weightDistributionRejectionOf(error)).toEqual({ status: 409, code: 'DISTRIBUTION_CHANGED', message: 'La distribución cambió.' })
  })

  test('422 GROUPS_UNBALANCED trae los grupos descuadrados', async () => {
    const groups = [{ id: 10, base_kg: '500.000', sum_kg: '499.000', difference_kg: '-1.000' }]
    fetchMock.mockResolvedValue(
      fakeResponse(422, {
        message: 'Hay grupos que no cuadran.',
        code: 'GROUPS_UNBALANCED',
        errors: { groups: ['Hay grupos que no cuadran.'] },
        groups,
      })
    )
    const error = await confirmWeightDistribution('wd-1', { expected_version: 4 }).catch((e: unknown) => e)
    expect(error).toBeInstanceOf(ApiValidationError)
    expect(weightDistributionRejectionOf(error)).toEqual({
      status: 422,
      code: 'GROUPS_UNBALANCED',
      message: 'Hay grupos que no cuadran.',
      groups,
    })
  })

  test('422 por celda: errores cells.<llave> se exponen por llave', async () => {
    fetchMock.mockResolvedValue(
      fakeResponse(422, {
        message: 'Datos inválidos.',
        errors: { 'cells.10:55:31': ['No puede ser negativo.'], 'cells.10:56:31': ['Máximo 3 decimales.', 'Otro'], expected_version: ['x'] },
      })
    )
    const error = await saveWeightDistributionDraft('wd-1', { expected_version: 3, cells: {} }).catch((e: unknown) => e)
    expect(weightDistributionCellErrorsOf(error)).toEqual({
      '10:55:31': 'No puede ser negativo.',
      '10:56:31': 'Máximo 3 decimales.',
    })
    // Sin `code` no es un rechazo con código.
    expect(weightDistributionRejectionOf(error)).toBeNull()
  })
})

describe('weightDistributionRejectionOf', () => {
  test('422 CONFIRMED_IMMUTABLE: primer mensaje', () => {
    const error = new ApiValidationError('x', { distribution: ['Ya está confirmada.'] }, { code: 'CONFIRMED_IMMUTABLE' })
    expect(weightDistributionRejectionOf(error)).toEqual({ status: 422, code: 'CONFIRMED_IMMUTABLE', message: 'Ya está confirmada.' })
  })

  test('422 con código y errores por celda los incluye', () => {
    const error = new ApiValidationError('x', { 'cells.1:2:3': ['Celda bloqueada.'] }, { code: 'UNKNOWN_CELL' })
    expect(weightDistributionRejectionOf(error)).toEqual({
      status: 422,
      code: 'UNKNOWN_CELL',
      message: 'Celda bloqueada.',
      cell_errors: { '1:2:3': 'Celda bloqueada.' },
    })
  })

  test('sin code devuelve null; errores por celda vacíos fuera de 422', () => {
    expect(weightDistributionRejectionOf(new ConflictError('x', null))).toBeNull()
    expect(weightDistributionRejectionOf(new Error('x'))).toBeNull()
    expect(weightDistributionCellErrorsOf(new Error('x'))).toEqual({})
  })
})

describe('distributionCellKey', () => {
  test('{group_id}:{waste_id}:{branch_id}', () => {
    expect(distributionCellKey(10, 55, 31)).toBe('10:55:31')
  })
})

// Spec 020 (T034, US2, contracts §5–§6): plantilla de Excel.
describe('plantilla de la distribución (spec 020, T034)', () => {
  const fetchMock = vi.fn()

  beforeEach(() => vi.stubGlobal('fetch', fetchMock))

  afterEach(() => {
    fetchMock.mockReset()
    vi.unstubAllGlobals()
  })

  function endpointCall() {
    const call = fetchMock.mock.calls.find(([url]) => !String(url).includes('/sanctum/csrf-cookie'))
    const [url, init] = call ?? []
    const parsed = new URL(String(url))
    return { path: parsed.pathname, search: parsed.search, init: (init ?? {}) as RequestInit }
  }

  test('§5 descargar: GET template con la cookie y devuelve el blob con el nombre de Content-Disposition', async () => {
    const blob = new Blob(['xlsx'])
    fetchMock.mockResolvedValue({
      ok: true,
      status: 200,
      blob: () => Promise.resolve(blob),
      json: () => Promise.reject(new Error('binario')),
      headers: new Headers({ 'Content-Disposition': 'attachment; filename="distribucion-REC-2026-0007-2026-11-15.xlsx"' }),
    })
    const result = await downloadWeightDistributionTemplate('wd-1')
    const { path, init } = endpointCall()
    expect(path).toBe('/api/admin/weight-distributions/wd-1/template')
    expect(init.credentials).toBe('include')
    expect(result).toEqual({ blob, filename: 'distribucion-REC-2026-0007-2026-11-15.xlsx' })
  })

  test('§5 nombre con filename* (RFC 5987) y respaldo sin cabecera', async () => {
    const blob = new Blob(['xlsx'])
    fetchMock.mockResolvedValueOnce({
      ok: true,
      status: 200,
      blob: () => Promise.resolve(blob),
      headers: new Headers({ 'Content-Disposition': "attachment; filename=x.xlsx; filename*=UTF-8''distribuci%C3%B3n-1.xlsx" }),
    })
    expect((await downloadWeightDistributionTemplate('wd-1')).filename).toBe('distribución-1.xlsx')
    fetchMock.mockResolvedValueOnce({ ok: true, status: 200, blob: () => Promise.resolve(blob), headers: new Headers() })
    expect((await downloadWeightDistributionTemplate('wd-1')).filename).toBe('distribucion-wd-1.xlsx')
  })

  test('§5 errores: 404 NotFoundError y 422 con código como ApiValidationError', async () => {
    fetchMock.mockResolvedValueOnce({ ok: false, status: 404, json: () => Promise.resolve({ message: 'No encontrado.' }), headers: new Headers() })
    await expect(downloadWeightDistributionTemplate('wd-1')).rejects.toBeInstanceOf(NotFoundError)
    fetchMock.mockResolvedValueOnce({
      ok: false,
      status: 422,
      json: () => Promise.resolve({ message: 'Ya está confirmada.', code: 'CONFIRMED_IMMUTABLE', errors: { distribution: ['Ya está confirmada.'] } }),
      headers: new Headers(),
    })
    const error = await downloadWeightDistributionTemplate('wd-1').catch((e: unknown) => e)
    expect(error).toBeInstanceOf(ApiValidationError)
    expect(weightDistributionRejectionOf(error)?.code).toBe('CONFIRMED_IMMUTABLE')
  })

  test('§6 cargar: POST import multipart con `file` y devuelve import + distribución', async () => {
    const distribution = { ...detail, version: 4 }
    fetchMock.mockResolvedValue(fakeResponse(200, { data: { import: { uuid: 'imp-1', status: 'ACCEPTED' }, distribution } }))
    const file = new File(['x'], 'plantilla.xlsx')
    const result = await importWeightDistribution('wd-1', file)
    const { path, init } = endpointCall()
    expect(path).toBe('/api/admin/weight-distributions/wd-1/import')
    expect(init.method).toBe('POST')
    expect(init.body).toBeInstanceOf(FormData)
    expect((init.body as FormData).get('file')).toBe(file)
    expect(new Headers(init.headers).has('Content-Type')).toBe(false)
    expect(result).toEqual({ import: { uuid: 'imp-1', status: 'ACCEPTED' }, distribution })
  })

  test('§6 422 IMPORT_REJECTED: import y errores ubicados', async () => {
    const errors = [{ row: 7, column: 'E', header: 'Incineración · X / Aceite usado', code: 'NEGATIVE', message: 'No puede ser negativo.' }]
    fetchMock.mockResolvedValue(
      fakeResponse(422, {
        message: 'La plantilla tiene errores.',
        code: 'IMPORT_REJECTED',
        import: { uuid: 'imp-2', status: 'REJECTED', error_count: 1 },
        errors,
      })
    )
    const error = await importWeightDistribution('wd-1', new File(['x'], 'p.xlsx')).catch((e: unknown) => e)
    expect(weightDistributionImportRejectionOf(error)).toEqual({
      code: 'IMPORT_REJECTED',
      message: 'La plantilla tiene errores.',
      import: { uuid: 'imp-2', status: 'REJECTED', error_count: 1 },
      errors,
    })
  })

  test.each(['TEMPLATE_OUTDATED', 'TEMPLATE_OTHER_DISTRIBUTION', 'INVALID_FILE', 'CONFIRMED_IMMUTABLE'])('§6 422 %s: código sin errores ubicados', async (code) => {
    fetchMock.mockResolvedValue(fakeResponse(422, { message: 'Mensaje del servidor.', code, errors: { file: ['Mensaje del servidor.'] } }))
    const error = await importWeightDistribution('wd-1', new File(['x'], 'p.xlsx')).catch((e: unknown) => e)
    expect(weightDistributionImportRejectionOf(error)).toEqual({ code, message: 'Mensaje del servidor.', errors: [] })
  })

  test('weightDistributionImportRejectionOf: null fuera de un 422 con código', () => {
    expect(weightDistributionImportRejectionOf(new Error('x'))).toBeNull()
    expect(weightDistributionImportRejectionOf(new ApiValidationError('x', { file: ['y'] }))).toBeNull()
  })
})

// Spec 020 (T043, US4, contracts §1 y §1b): bandeja y "Solicitar distribución".
describe('bandeja y solicitud de la distribución (spec 020, T043)', () => {
  const fetchMock = vi.fn()

  beforeEach(() => vi.stubGlobal('fetch', fetchMock))

  afterEach(() => {
    fetchMock.mockReset()
    vi.unstubAllGlobals()
  })

  function endpointCall() {
    const call = fetchMock.mock.calls.find(([url]) => !String(url).includes('/sanctum/csrf-cookie'))
    const [url, init] = call ?? []
    const parsed = new URL(String(url))
    return { path: parsed.pathname, params: parsed.searchParams, init: (init ?? {}) as RequestInit }
  }

  test('§1 listar: GET con tab y page, devuelve data y meta.counts', async () => {
    const body = {
      data: [],
      meta: { current_page: 2, last_page: 2, per_page: 25, total: 26, counts: { pending: 3, draft: 1, confirmed: 12, awaiting_conciliation: 2 } },
    }
    fetchMock.mockResolvedValue(fakeResponse(200, body))
    await expect(listWeightDistributions({ tab: 'draft', page: 2 })).resolves.toEqual(body)
    const { path, params } = endpointCall()
    expect(path).toBe('/api/admin/weight-distributions')
    expect(params.get('tab')).toBe('draft')
    expect(params.get('page')).toBe('2')
  })

  test('§1 listar sin página no manda page', async () => {
    fetchMock.mockResolvedValue(fakeResponse(200, { data: [], meta: {} }))
    await listWeightDistributions({ tab: 'pending' })
    expect(endpointCall().params.has('page')).toBe(false)
  })

  test('§1b solicitar: POST al descargue y devuelve el detalle (201 o 200)', async () => {
    fetchMock.mockResolvedValue(fakeResponse(201, { data: detail }))
    await expect(requestWeightDistribution('r-1')).resolves.toEqual(detail)
    const { path, init } = endpointCall()
    expect(path).toBe('/api/admin/unload-receptions/r-1/weight-distribution')
    expect(init.method).toBe('POST')
  })

  test('§1b 422 NOT_READY llega con su código', async () => {
    fetchMock.mockResolvedValue(fakeResponse(422, { message: 'Aún no.', code: 'NOT_READY', errors: { reception: ['Aún no.'] } }))
    const error = await requestWeightDistribution('r-1').catch((e: unknown) => e)
    expect(weightDistributionRejectionOf(error)).toEqual({ status: 422, code: 'NOT_READY', message: 'Aún no.' })
  })

  // T056 (US5, FR-025, contracts §4b): anulación de una confirmada.
  test('§4b anular: POST annul con expected_version y motivo, devuelve la anulada', async () => {
    const annulled = { ...detail, version: 6, status: { code: 'ANNULLED', name: 'Anulada' }, annulment_reason: 'Error de digitación' }
    fetchMock.mockResolvedValue(fakeResponse(200, { data: annulled }))
    await expect(annulWeightDistribution('wd-1', { expected_version: 5, reason: 'Error de digitación' })).resolves.toEqual(annulled)
    const { path, init } = endpointCall()
    expect(path).toBe('/api/admin/weight-distributions/wd-1/annul')
    expect(init.method).toBe('POST')
    expect(JSON.parse(String(init.body))).toEqual({ expected_version: 5, reason: 'Error de digitación' })
  })

  test.each(['NOT_CONFIRMED', 'ALREADY_ANNULLED', 'CERTIFIED'])('§4b 422 %s llega con su código', async (code) => {
    fetchMock.mockResolvedValue(fakeResponse(422, { message: 'No se puede anular.', code, errors: { distribution: ['No se puede anular.'] } }))
    const error = await annulWeightDistribution('wd-1', { expected_version: 5, reason: 'x' }).catch((e: unknown) => e)
    expect(weightDistributionRejectionOf(error)).toEqual({ status: 422, code, message: 'No se puede anular.' })
  })

  test('§4b 409 DISTRIBUTION_CHANGED y 429', async () => {
    fetchMock.mockResolvedValue(fakeResponse(409, { message: 'Cambió.', code: 'DISTRIBUTION_CHANGED' }))
    const conflict = await annulWeightDistribution('wd-1', { expected_version: 5, reason: 'x' }).catch((e: unknown) => e)
    expect(weightDistributionRejectionOf(conflict)).toEqual({ status: 409, code: 'DISTRIBUTION_CHANGED', message: 'Cambió.' })
    fetchMock.mockReset()
    fetchMock.mockResolvedValue(fakeResponse(429, { message: 'Too Many Attempts.' }))
    await expect(annulWeightDistribution('wd-1', { expected_version: 5, reason: 'x' })).rejects.toBeInstanceOf(RateLimitError)
  })
})
