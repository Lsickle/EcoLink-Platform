import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { ApiValidationError, ConflictError, NotFoundError } from '../../lib/api-client'
import {
  cancelTreatmentExecution,
  closeTreatmentBalance,
  createTreatmentExecution,
  deleteTreatmentEvidence,
  downloadTreatmentEvidence,
  finalizeTreatmentExecution,
  getTreatmentExecution,
  listTreatmentExecutions,
  listTreatmentPending,
  treatmentExecutionsQuery,
  treatmentFieldErrorsOf,
  treatmentPendingQuery,
  treatmentRejectionOf,
  treatmentStatusCodeOf,
  updateTreatmentExecution,
  uploadTreatmentEvidence,
} from './treatmentExecutionsApi'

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

// Spec 025 (T011, contracts/api.md §1–§9): cliente sin JSX de tratamientos.
describe('treatmentExecutionsApi (spec 025 T011)', () => {
  beforeEach(() => {
    vi.stubGlobal('fetch', fetchMock)
  })

  afterEach(() => {
    fetchMock.mockReset()
    vi.unstubAllGlobals()
  })

  test('spec 025 FR-002 §1 treatmentPendingQuery manda solo los filtros con valor, en el orden del contrato', () => {
    expect(
      treatmentPendingQuery({ received_to: '2026-11-30', branch_id: 4, treatment_id: 7, generator_organization_id: 9, received_from: '2026-11-01' }).toString()
    ).toBe('branch_id=4&treatment_id=7&generator_organization_id=9&received_from=2026-11-01&received_to=2026-11-30')
    expect(treatmentPendingQuery({ received_from: '' }).toString()).toBe('')
    // Clarification 10: el staff filtra por gestor (va primero).
    expect(treatmentPendingQuery({ branch_id: 4, gestor_organization_id: 20 }).toString()).toBe('gestor_organization_id=20&branch_id=4')
    // Hallazgo del code review: agregar residuos al tratamiento busca por sede elegible, solo con disponible, de a 100.
    expect(treatmentPendingQuery({ treatment_id: 7, eligible_branch_id: 5, available_only: true, per_page: 100 }).toString()).toBe(
      'treatment_id=7&eligible_branch_id=5&available_only=1&per_page=100'
    )
    expect(treatmentPendingQuery({ available_only: false }).toString()).toBe('')
  })

  test('spec 025 FR-001 §1 listTreatmentPending pide la página con los filtros y la cookie de sesión', async () => {
    const page = { data: [], meta: { current_page: 2, last_page: 2, per_page: 25, total: 30 } }
    fetchMock.mockResolvedValue(fakeResponse(200, page))

    const result = await listTreatmentPending({ branch_id: 4, page: 2 })

    const { url, init } = endpointCall()
    expect(url.pathname).toBe('/api/admin/treatment-executions/pending')
    expect(Object.fromEntries(url.searchParams)).toEqual({ branch_id: '4', page: '2' })
    expect(init.credentials).toBe('include')
    expect(result).toEqual(page)

    await listTreatmentPending({ page: 1 })
    expect(endpointCall().url.search).toBe('')
  })

  test('spec 025 FR-015 §2 listTreatmentExecutions filtra por estado, sede, tratamiento y fechas', async () => {
    fetchMock.mockResolvedValue(fakeResponse(200, { data: [], meta: { current_page: 1, last_page: 1, per_page: 25, total: 0 } }))

    await listTreatmentExecutions({ status: 'FINALIZED', branch_id: 4, treatment_id: 7, from: '2026-11-01', to: '2026-11-30' })

    const { url } = endpointCall()
    expect(url.pathname).toBe('/api/admin/treatment-executions')
    expect(url.search).toBe('?status=FINALIZED&branch_id=4&treatment_id=7&from=2026-11-01&to=2026-11-30')
    expect(treatmentExecutionsQuery({}).toString()).toBe('')
    expect(treatmentExecutionsQuery({ gestor_organization_id: 20, status: 'PENDING' }).toString()).toBe('gestor_organization_id=20&status=PENDING')
  })

  test('spec 025 FR-003 §3 createTreatmentExecution hace POST con sede, tratamiento, líneas y fecha opcional', async () => {
    fetchMock.mockResolvedValue(fakeResponse(201, { data: { uuid: 'trt-1' } }))

    const created = await createTreatmentExecution({ branch_id: 4, treatment_id: 7, line_ids: [11, 12], started_on: '2026-11-26' })

    const { url, init } = endpointCall()
    expect(url.pathname).toBe('/api/admin/treatment-executions')
    expect(init.method).toBe('POST')
    expect(bodyOf(init)).toEqual({ branch_id: 4, treatment_id: 7, line_ids: [11, 12], started_on: '2026-11-26' })
    expect(created).toEqual({ uuid: 'trt-1' })

    await createTreatmentExecution({ branch_id: 4, treatment_id: 7, line_ids: [11] })
    expect(bodyOf(endpointCall().init)).toEqual({ branch_id: 4, treatment_id: 7, line_ids: [11] })
  })

  test('spec 025 FR-015 §4 getTreatmentExecution codifica el uuid; 404 sale como NotFoundError', async () => {
    fetchMock.mockResolvedValue(fakeResponse(200, { data: { uuid: 'a/b' } }))
    await getTreatmentExecution('a/b')
    expect(endpointCall().url.pathname).toBe('/api/admin/treatment-executions/a%2Fb')

    fetchMock.mockResolvedValue(fakeResponse(404, { message: 'No encontrado.' }))
    await expect(getTreatmentExecution('x')).rejects.toBeInstanceOf(NotFoundError)
  })

  test('spec 025 FR-004 §5 updateTreatmentExecution hace PUT solo con los campos dados', async () => {
    fetchMock.mockResolvedValue(fakeResponse(200, { data: { uuid: 'trt-1', version: 3 } }))

    await updateTreatmentExecution('trt-1', { expected_version: 2, method_applied: 'Incineración', inputs: [{ line_id: 11, quantity_kg: 800 }] })

    const { url, init } = endpointCall()
    expect(url.pathname).toBe('/api/admin/treatment-executions/trt-1')
    expect(init.method).toBe('PUT')
    expect(bodyOf(init)).toEqual({ expected_version: 2, method_applied: 'Incineración', inputs: [{ line_id: 11, quantity_kg: 800 }] })
  })

  test('spec 025 FR-007 §6 sube la evidencia en multipart (`file`) y la borra con DELETE', async () => {
    fetchMock.mockResolvedValue(fakeResponse(201, { data: { uuid: 'trt-1' } }))
    const file = new File(['%PDF'], 'acta.pdf', { type: 'application/pdf' })

    await uploadTreatmentEvidence('trt-1', file)

    const upload = endpointCall()
    expect(upload.url.pathname).toBe('/api/admin/treatment-executions/trt-1/evidences')
    expect(upload.init.method).toBe('POST')
    expect(upload.init.body).toBeInstanceOf(FormData)
    expect((upload.init.body as FormData).get('file')).toBe(file)

    fetchMock.mockResolvedValue(fakeResponse(200, { data: { uuid: 'trt-1' } }))
    await deleteTreatmentEvidence('trt-1', 'f-1')
    const removal = endpointCall()
    expect(removal.url.pathname).toBe('/api/admin/treatment-executions/trt-1/evidences/f-1')
    expect(removal.init.method).toBe('DELETE')
  })

  test('spec 025 FR-008/FR-009 §7–§8 finaliza con fecha de fin y anula con motivo', async () => {
    fetchMock.mockResolvedValue(fakeResponse(200, { data: { uuid: 'trt-1' } }))

    await finalizeTreatmentExecution('trt-1', { expected_version: 3, finished_on: '2026-11-27' })
    let call = endpointCall()
    expect(call.url.pathname).toBe('/api/admin/treatment-executions/trt-1/finalize')
    expect(call.init.method).toBe('POST')
    expect(bodyOf(call.init)).toEqual({ expected_version: 3, finished_on: '2026-11-27' })

    await cancelTreatmentExecution('trt-1', { expected_version: 3, reason: 'Registro duplicado' })
    call = endpointCall()
    expect(call.url.pathname).toBe('/api/admin/treatment-executions/trt-1/cancel')
    expect(bodyOf(call.init)).toEqual({ expected_version: 3, reason: 'Registro duplicado' })
  })

  test('spec 025 FR-010 §9 cierra el saldo de una línea con la justificación', async () => {
    const line = { line_id: 11, distributed_kg: '1000.000', treated_kg: '800.000', committed_kg: '0.000', closed_kg: '200.000', balance_kg: '0.000', available_kg: '0.000' }
    fetchMock.mockResolvedValue(fakeResponse(200, { data: line }))

    expect(await closeTreatmentBalance(11, { justification: 'Merma por humedad' })).toEqual(line)

    const { url, init } = endpointCall()
    expect(url.pathname).toBe('/api/admin/treatment-executions/lines/11/close-balance')
    expect(init.method).toBe('POST')
    expect(bodyOf(init)).toEqual({ justification: 'Merma por humedad' })
  })

  test('spec 025 §5 422 QUANTITY_EXCEEDS_BALANCE se normaliza con line_id y balance_kg', async () => {
    fetchMock.mockResolvedValue(
      fakeResponse(422, {
        message: 'Supera el saldo.',
        code: 'QUANTITY_EXCEEDS_BALANCE',
        errors: { 'inputs.0.quantity_kg': ['La cantidad supera el saldo (200 kg).'] },
        line_id: 11,
        balance_kg: '200.000',
      })
    )

    const error = await updateTreatmentExecution('trt-1', { expected_version: 2 }).catch((caught) => caught)

    expect(error).toBeInstanceOf(ApiValidationError)
    expect(treatmentRejectionOf(error)).toEqual({
      status: 422,
      code: 'QUANTITY_EXCEEDS_BALANCE',
      message: 'La cantidad supera el saldo (200 kg).',
      line_id: 11,
      balance_kg: '200.000',
      field_errors: { 'inputs.0.quantity_kg': 'La cantidad supera el saldo (200 kg).' },
    })
  })

  test('spec 025 §5 409 EXECUTION_CHANGED se normaliza; un 422 sin código da null y errores por campo', async () => {
    fetchMock.mockResolvedValue(fakeResponse(409, { message: 'Cambió.', code: 'EXECUTION_CHANGED', errors: { execution: ['Cambió.'] } }))
    const conflict = await updateTreatmentExecution('trt-1', { expected_version: 2 }).catch((caught) => caught)
    expect(conflict).toBeInstanceOf(ConflictError)
    expect(treatmentRejectionOf(conflict)).toEqual({ status: 409, code: 'EXECUTION_CHANGED', message: 'Cambió.' })

    const plain = new ApiValidationError('Inválido', { started_on: ['No puede ser futura.'], 'outputs.1.description': ['Obligatoria.'] })
    expect(treatmentRejectionOf(plain)).toBeNull()
    expect(treatmentFieldErrorsOf(plain)).toEqual({ started_on: 'No puede ser futura.', 'outputs.1.description': 'Obligatoria.' })
    expect(treatmentFieldErrorsOf(new Error('x'))).toEqual({})
  })

  test('treatmentStatusCodeOf acepta el código o el objeto {code, name}', () => {
    expect(treatmentStatusCodeOf('IN_PROGRESS')).toBe('IN_PROGRESS')
    expect(treatmentStatusCodeOf({ code: 'FINALIZED', name: 'Finalizado' })).toBe('FINALIZED')
  })

  test('spec 025 FR-007 §6 descarga la evidencia con la cookie de sesión y el nombre del servidor; 404 como NotFoundError', async () => {
    const blob = new Blob(['%PDF'], { type: 'application/pdf' })
    fetchMock.mockResolvedValue({
      ok: true,
      status: 200,
      blob: () => Promise.resolve(blob),
      headers: new Headers({ 'Content-Disposition': "attachment; filename*=UTF-8''acta%20de%20quema.pdf" }),
    })

    const file = await downloadTreatmentEvidence('trt-1', { uuid: 'f-1', name: 'acta.pdf' })

    const [url, init] = fetchMock.mock.calls.at(-1) ?? []
    expect(new URL(String(url)).pathname).toBe('/api/admin/treatment-executions/trt-1/evidences/f-1')
    expect((init as RequestInit).credentials).toBe('include')
    expect(file).toEqual({ blob, filename: 'acta de quema.pdf' })

    fetchMock.mockResolvedValue({ ok: true, status: 200, blob: () => Promise.resolve(blob), headers: new Headers() })
    expect((await downloadTreatmentEvidence('trt-1', { uuid: 'f-1', name: 'acta.pdf' })).filename).toBe('acta.pdf')

    fetchMock.mockResolvedValue(fakeResponse(404, { message: 'El tratamiento no existe.' }))
    await expect(downloadTreatmentEvidence('trt-1', { uuid: 'f-1', name: 'acta.pdf' })).rejects.toBeInstanceOf(NotFoundError)
  })
})
