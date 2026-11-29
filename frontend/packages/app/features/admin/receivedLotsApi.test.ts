import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { ApiValidationError, ConflictError, ForbiddenError, NotFoundError } from '../../lib/api-client'
import {
  correctLoadedQuantity,
  correctWasteQuantity,
  listLoadedQuantityHistory,
  listItemQuantityHistory,
  listLotQuantityHistory,
  receivedLotRejectionOf,
  updateReceptionGroupHandling,
} from './receivedLotsApi'
import { QUANTITY_SOURCE_LABEL, QUANTITY_STAGE_LABEL, quantitySourceLabel, visibleQuantityStages } from './receivedLotsTypes'

function fakeResponse(status: number, body: unknown = {}) {
  return { ok: status >= 200 && status < 300, status, json: () => Promise.resolve(body), headers: new Headers() }
}

const fetchMock = vi.fn()

/** La llamada al endpoint (la primera de cada `apiFetch` mutante es la cookie CSRF). */
function endpointCall(index = -1) {
  const calls = fetchMock.mock.calls.filter(([url]) => !String(url).endsWith('/sanctum/csrf-cookie'))
  const [url, init] = calls.at(index) ?? []
  return { url: new URL(String(url)), init: (init ?? {}) as RequestInit }
}

function bodyOf(init: RequestInit) {
  return JSON.parse(String(init.body))
}

const handling = {
  id: 9,
  mode: 'GROUPED',
  suggested_mode: 'GROUPED',
  grouped_name: 'Agrupado Incineración · MDE-2026-000001',
  proposed_name: 'Agrupado Incineración · MDE-2026-000001',
  version: 2,
  can_change: true,
  locked_reason: null,
  lots: [],
}

// Spec 028 (T017, contracts §1 y §5 + "Detalles de la implementación"):
// manejo de grupos, resumen de cantidades, historiales y corrección.
describe('receivedLotsApi (spec 028 T017)', () => {
  beforeEach(() => {
    fetchMock.mockImplementation((url: string) =>
      Promise.resolve(String(url).includes('/sanctum/csrf-cookie') ? fakeResponse(204) : fakeResponse(200, { data: handling }))
    )
    vi.stubGlobal('fetch', fetchMock)
  })

  afterEach(() => {
    fetchMock.mockReset()
    vi.unstubAllGlobals()
  })

  test('spec 028 FR-001/FR-002 §1 PUT reception-group-handlings/{id} con versión, modo y nombre; responde el handling', async () => {
    const result = await updateReceptionGroupHandling(9, { expected_version: 2, mode: 'GROUPED', grouped_name: 'Agrupado hospitalario' })

    const { url, init } = endpointCall()
    expect(url.pathname).toBe('/api/admin/reception-group-handlings/9')
    expect(init.method).toBe('PUT')
    expect(init.credentials).toBe('include')
    expect(bodyOf(init)).toEqual({ expected_version: 2, mode: 'GROUPED', grouped_name: 'Agrupado hospitalario' })
    expect(result).toEqual(handling)

    // Por residuo: el nombre no viaja.
    await updateReceptionGroupHandling(9, { expected_version: 3, mode: 'PER_WASTE' })
    expect(bodyOf(endpointCall().init)).toEqual({ expected_version: 3, mode: 'PER_WASTE' })
  })

  test('spec 028 FR-003 §1 409 HANDLING_CHANGED, 422 HANDLING_LOCKED y 422 NAME_REQUIRED (con proposed_name) se normalizan', async () => {
    fetchMock.mockImplementation((url: string) =>
      Promise.resolve(
        String(url).includes('/sanctum/csrf-cookie')
          ? fakeResponse(204)
          : fakeResponse(409, { message: 'El manejo cambió.', code: 'HANDLING_CHANGED', errors: { expected_version: ['El manejo cambió.'] } })
      )
    )
    const conflict = await updateReceptionGroupHandling(9, { expected_version: 1, mode: 'PER_WASTE' }).catch((caught) => caught)
    expect(conflict).toBeInstanceOf(ConflictError)
    expect(receivedLotRejectionOf(conflict)).toEqual({ status: 409, code: 'HANDLING_CHANGED', message: 'El manejo cambió.' })

    const locked = new ApiValidationError('x', { mode: ['El grupo ya tiene tratamientos registrados.'] }, { code: 'HANDLING_LOCKED' })
    expect(receivedLotRejectionOf(locked)).toEqual({ status: 422, code: 'HANDLING_LOCKED', message: 'El grupo ya tiene tratamientos registrados.' })

    const noName = new ApiValidationError(
      'x',
      { grouped_name: ['Escriba el nombre del residuo agrupado.'] },
      { code: 'NAME_REQUIRED', proposed_name: 'Agrupado Incineración · MDE-1' }
    )
    expect(receivedLotRejectionOf(noName)).toEqual({
      status: 422,
      code: 'NAME_REQUIRED',
      message: 'Escriba el nombre del residuo agrupado.',
      proposed_name: 'Agrupado Incineración · MDE-1',
    })

    expect(receivedLotRejectionOf(new ApiValidationError('x', { value_kg: ['Inválido.'] }))).toBeNull()
    expect(receivedLotRejectionOf(new Error('x'))).toBeNull()
  })

  test('spec 028 FR-023/FR-025 §5 historial del residuo de la solicitud: GET con la cookie, desenvuelve `data`', async () => {
    const events = [
      { stage: 'INITIAL', old_kg: null, new_kg: '50.000', source: 'SERVICE_REQUEST', reason: null, user: { name: 'Ana' }, created_at: '2026-11-28T13:00:00Z' },
      { stage: 'LOADED', old_kg: '48.000', new_kg: '47.500', source: 'MANUAL', reason: 'Báscula descalibrada', user: null, created_at: '2026-11-28T15:00:00Z' },
    ]
    fetchMock.mockResolvedValue(fakeResponse(200, { data: events }))

    expect(await listItemQuantityHistory(40)).toEqual(events)
    const { url, init } = endpointCall()
    expect(url.pathname).toBe('/api/admin/service-request-items/40/quantity-history')
    expect(init.credentials).toBe('include')

    fetchMock.mockResolvedValue(fakeResponse(404, { message: 'El residuo no existe.' }))
    await expect(listItemQuantityHistory(41)).rejects.toBeInstanceOf(NotFoundError)
  })

  test('spec 028 FR-020 §5 historial del lote recibido por uuid codificado', async () => {
    fetchMock.mockResolvedValue(fakeResponse(200, { data: [] }))
    expect(await listLotQuantityHistory('a/b')).toEqual([])
    expect(endpointCall().url.pathname).toBe('/api/admin/received-lots/a%2Fb/quantity-history')

    fetchMock.mockResolvedValue(fakeResponse(403, { message: 'Sin permiso.' }))
    await expect(listLotQuantityHistory('x')).rejects.toBeInstanceOf(ForbiddenError)
  })

  test('spec 028 FR-024 §5 corrección: POST con etapa, valor y motivo; responde {id, quantities, can_correct}', async () => {
    const updated = { id: 40, quantities: { initial_kg: '50.000', loaded_kg: '47.500' }, can_correct: ['LOADED'] }
    fetchMock.mockImplementation((url: string) =>
      Promise.resolve(String(url).includes('/sanctum/csrf-cookie') ? fakeResponse(204) : fakeResponse(200, { data: updated }))
    )

    expect(await correctWasteQuantity(40, { stage: 'LOADED', value_kg: 47.5, reason: 'Báscula descalibrada' })).toEqual(updated)
    const { url, init } = endpointCall()
    expect(url.pathname).toBe('/api/admin/service-request-items/40/quantity-corrections')
    expect(init.method).toBe('POST')
    expect(bodyOf(init)).toEqual({ stage: 'LOADED', value_kg: 47.5, reason: 'Báscula descalibrada' })
  })

  test('spec 028 FR-024 §5 422 STAGE_NOT_CORRECTABLE trae el proceso; REASON_REQUIRED se normaliza', () => {
    const notCorrectable = new ApiValidationError(
      'x',
      { stage: ['Esta cantidad no se corrige a mano: la cambia el tratamiento.'] },
      { code: 'STAGE_NOT_CORRECTABLE', process: 'TREATED' }
    )
    expect(receivedLotRejectionOf(notCorrectable)).toEqual({
      status: 422,
      code: 'STAGE_NOT_CORRECTABLE',
      message: 'Esta cantidad no se corrige a mano: la cambia el tratamiento.',
      process: 'TREATED',
    })
    const noReason = new ApiValidationError('x', { reason: ['Escriba el motivo de la corrección.'] }, { code: 'REASON_REQUIRED' })
    expect(receivedLotRejectionOf(noReason)?.code).toBe('REASON_REQUIRED')
  })

  test('spec 028 FR-019 etiquetas en español y solo las etapas que vienen, en el orden del proceso', () => {
    expect(QUANTITY_STAGE_LABEL.INITIAL).toBe('Inicial')
    expect(QUANTITY_STAGE_LABEL.CERTIFIED).toBe('Certificada')
    expect(QUANTITY_SOURCE_LABEL.MANUAL).toBe('Corrección manual')
    // Un origen nuevo del backend no rompe la pantalla.
    expect(quantitySourceLabel('BACKFILL')).toBe('Carga inicial')
    expect(quantitySourceLabel('ALGO_NUEVO')).toBe('ALGO_NUEVO')

    // Gestor: solo desde descargada.
    expect(visibleQuantityStages({ certified_kg: null, unloaded_kg: '66.000', conciliated_kg: '66.000', distributed_kg: null, treated_kg: null })).toEqual([
      'UNLOADED',
      'CONCILIATED',
      'DISTRIBUTED',
      'TREATED',
      'CERTIFIED',
    ])
    expect(visibleQuantityStages({})).toEqual([])
    expect(visibleQuantityStages(undefined)).toEqual([])
  })

  test('spec 028 Clarification 21 corrección de la cargada desde la parada: POST con valor y motivo; historial LOADED por GET', async () => {
    const corrected = { transport_schedule_item_id: 77, loaded_kg: '47.500' }
    fetchMock.mockImplementation((url: string) =>
      Promise.resolve(String(url).includes('/sanctum/csrf-cookie') ? fakeResponse(204) : fakeResponse(200, { data: corrected }))
    )
    expect(await correctLoadedQuantity(9, 31, 77, { value_kg: 47.5, reason: 'Báscula descalibrada' })).toEqual(corrected)
    const { url, init } = endpointCall()
    expect(url.pathname).toBe('/api/admin/collection-routes/9/stops/31/items/77/loaded-correction')
    expect(init.method).toBe('POST')
    expect(bodyOf(init)).toEqual({ value_kg: 47.5, reason: 'Báscula descalibrada' })

    fetchMock.mockResolvedValue(fakeResponse(200, { data: [] }))
    expect(await listLoadedQuantityHistory(9, 31, 77)).toEqual([])
    expect(endpointCall().url.pathname).toBe('/api/admin/collection-routes/9/stops/31/items/77/loaded-history')

    fetchMock.mockResolvedValue(fakeResponse(403, { message: 'No tiene acceso a este recorrido.' }))
    await expect(listLoadedQuantityHistory(9, 31, 77)).rejects.toBeInstanceOf(ForbiddenError)
  })
})
