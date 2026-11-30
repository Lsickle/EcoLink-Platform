import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import {
  answerCertificateCorrection,
  certificateItemErrorsOf,
  certificateRejectionOf,
  downloadCertificatePdf,
  downloadThirdPartyCertificate,
  enableCertificate,
  getCertificate,
  getCertificateFilters,
  issueCertificate,
  listCertificates,
  listThirdPartyCertificates,
  requestCertificateCorrection,
  retainCertificate,
  revokeCertificate,
  saveCertificateDraft,
  uploadThirdPartyCertificate,
} from './certificateApi'
import { ApiValidationError, ConflictError, ForbiddenError, NotFoundError, RateLimitError } from '../../lib/api-client'

function fakeResponse(status: number, body: unknown = {}, headers: Record<string, string> = {}) {
  return { ok: status >= 200 && status < 300, status, json: () => Promise.resolve(body), headers: new Headers(headers) }
}

function binaryResponse(blob: Blob, headers: Record<string, string> = {}) {
  return {
    ok: true,
    status: 200,
    blob: () => Promise.resolve(blob),
    json: () => Promise.reject(new Error('binario')),
    headers: new Headers(headers),
  }
}

const detail = { uuid: 'cer-1', certificate_code: null, status: { code: 'DRAFT', name: 'Borrador' }, version: 2 }

// Spec 021 (T019 y T028, contracts/api.md §1–§8): rutas, métodos, cuerpos y
// normalización de rechazos del cliente de certificados.
describe('cliente de certificados (spec 021)', () => {
  const fetchMock = vi.fn()
  // `apiFetch` pide `/sanctum/csrf-cookie` antes del endpoint: las respuestas
  // encoladas con `respondOnce` son solo para el endpoint.
  let queue: unknown[] = []
  let fallback: unknown = null

  function respond(response: unknown) {
    fallback = response
  }

  function respondOnce(response: unknown) {
    queue.push(response)
  }

  beforeEach(() => {
    queue = []
    fallback = fakeResponse(200, { data: detail })
    fetchMock.mockImplementation((url: string) =>
      Promise.resolve(String(url).includes('/sanctum/csrf-cookie') ? fakeResponse(204) : queue.length > 0 ? queue.shift() : fallback)
    )
    vi.stubGlobal('fetch', fetchMock)
  })

  afterEach(() => {
    fetchMock.mockReset()
    vi.unstubAllGlobals()
  })

  function endpointCall() {
    const call = fetchMock.mock.calls.filter(([url]) => !String(url).includes('/sanctum/csrf-cookie')).at(-1)
    const [url, init] = call ?? []
    const parsed = new URL(String(url))
    return { path: parsed.pathname, params: parsed.searchParams, init: (init ?? {}) as RequestInit }
  }

  // ---- T019 (US1) -----------------------------------------------------------

  test('§2 detalle: GET por uuid y desempaqueta data', async () => {
    await expect(getCertificate('cer-1')).resolves.toEqual(detail)
    const { path, init } = endpointCall()
    expect(path).toBe('/api/admin/certificates/cer-1')
    expect(init.method ?? 'GET').toBe('GET')
  })

  test('§3 guardar borrador: PUT con expected_version e ítems', async () => {
    const saved = { ...detail, version: 3 }
    respond(fakeResponse(200, { data: saved }))
    const items = [{ id: 1, disposal_method: 'Celda de seguridad', treated_from: '2026-11-21', treated_until: '2026-11-22' }]
    await expect(saveCertificateDraft('cer-1', { expected_version: 2, items })).resolves.toEqual(saved)
    const { path, init } = endpointCall()
    expect(path).toBe('/api/admin/certificates/cer-1')
    expect(init.method).toBe('PUT')
    expect(JSON.parse(String(init.body))).toEqual({ expected_version: 2, items })
  })

  test('spec 029 FR-001 §1 firmar una casilla: POST issue con la casilla, la firma y los datos del firmante', async () => {
    const issued = { ...detail, version: 4, status: { code: 'ISSUED', name: 'Emitido' }, certificate_code: 'CER-2026-000001' }
    respond(fakeResponse(200, { data: issued }))
    // Clarification 15: sin nombre ni documento (salen de la persona en el servidor).
    const params = { expected_version: 3, slot: 'PLANT_DIRECTION' as const, signature: 'data:image/png;base64,AAAA', content_hash: 'abc123' }
    await expect(issueCertificate('cer-1', params)).resolves.toEqual(issued)
    const { path, init } = endpointCall()
    expect(path).toBe('/api/admin/certificates/cer-1/issue')
    expect(init.method).toBe('POST')
    expect(JSON.parse(String(init.body))).toEqual(params)

    // Sin `content_hash` (aún no documentado en el detalle) no viaja.
    await issueCertificate('cer-1', { expected_version: 3, slot: 'OPERATIONS', signature: 'data:image/png;base64,AAAA' })
    expect(JSON.parse(String(endpointCall().init.body))).toEqual({ expected_version: 3, slot: 'OPERATIONS', signature: 'data:image/png;base64,AAAA' })
  })

  test('spec 029 409 SIGNED_CONTENT_CHANGED y 422 SIGNATURE_TRACE_INVALID traen las casillas (`slots`)', async () => {
    respondOnce(fakeResponse(409, { message: 'Cambió el contenido.', code: 'SIGNED_CONTENT_CHANGED', slots: ['OPERATIONS', 'LOGISTICS'], errors: {} }))
    const changed = await issueCertificate('cer-1', { expected_version: 3, slot: 'PLANT_DIRECTION', signature: 'x' }).catch((e: unknown) => e)
    expect(certificateRejectionOf(changed)).toEqual({ status: 409, code: 'SIGNED_CONTENT_CHANGED', message: 'Cambió el contenido.', slots: ['OPERATIONS', 'LOGISTICS'] })

    respondOnce(fakeResponse(422, { message: 'x', code: 'SIGNATURE_TRACE_INVALID', slots: ['LOGISTICS'], errors: { signature: ['Trazo inválido.'] } }))
    const trace = await issueCertificate('cer-1', { expected_version: 3, slot: 'PLANT_DIRECTION', signature: 'x' }).catch((e: unknown) => e)
    expect(certificateRejectionOf(trace)).toMatchObject({ status: 422, code: 'SIGNATURE_TRACE_INVALID', slots: ['LOGISTICS'] })
  })

  test('409 CERTIFICATE_CHANGED -> ConflictError normalizado', async () => {
    respond(fakeResponse(409, { message: 'El certificado cambió.', code: 'CERTIFICATE_CHANGED', errors: {} }))
    const error = await saveCertificateDraft('cer-1', { expected_version: 2, items: [] }).catch((e: unknown) => e)
    expect(error).toBeInstanceOf(ConflictError)
    expect(certificateRejectionOf(error)).toEqual({ status: 409, code: 'CERTIFICATE_CHANGED', message: 'El certificado cambió.' })
  })

  test('422 INCOMPLETE_DATES trae la lista de ítems (ids o {id})', async () => {
    respondOnce(
      fakeResponse(422, {
        message: 'Faltan fechas.',
        code: 'INCOMPLETE_DATES',
        errors: { items: ['Faltan las fechas de tratamiento de 2 residuos.'] },
        items: [1, 3],
      })
    )
    const error = await issueCertificate('cer-1', { expected_version: 3, slot: 'OPERATIONS', signature: 'data:image/png;base64,AAAA' }).catch((e: unknown) => e)
    expect(error).toBeInstanceOf(ApiValidationError)
    expect(certificateRejectionOf(error)).toEqual({
      status: 422,
      code: 'INCOMPLETE_DATES',
      message: 'Faltan las fechas de tratamiento de 2 residuos.',
      incomplete_items: [1, 3],
    })

    const withObjects = new ApiValidationError('Faltan fechas.', { items: ['x'] }, {
      code: 'INCOMPLETE_DATES',
      items: [{ id: 7, waste: 'Aceite' }, { id: 9 }],
    })
    expect(certificateRejectionOf(withObjects)?.incomplete_items).toEqual([7, 9])
  })

  // Spec 025 (T016, FR-011) + spec 028 (FR-008, contracts §3): emitir sin disponible suficiente.
  test('spec 028 FR-008 422 TREATMENT_PENDING trae `missing` por lote y conserva `pending` por residuo', () => {
    const pending = [
      { waste: { id: 5, name: 'Aceite usado' }, generator: { id: 10, name: 'Generador Andes' }, balance_kg: '200.000' },
      { waste: 'Trapos', generator: 'Generador Caribe', balance_kg: 30 },
    ]
    const missing = [{ lot_uuid: 'lot-a', kind: 'GROUPED', name: 'Agrupado Incineración · MDE-1', needed_kg: '700.000', available_kg: '500.000', missing_kg: '200.000' }]
    const error = new ApiValidationError('Faltan tratamientos.', { items: ['Hay residuos sin tratar.'] }, { code: 'TREATMENT_PENDING', pending, missing })
    expect(certificateRejectionOf(error)).toEqual({ status: 422, code: 'TREATMENT_PENDING', message: 'Hay residuos sin tratar.', pending, missing })

    const withoutList = new ApiValidationError('x', { items: ['Hay residuos sin tratar.'] }, { code: 'TREATMENT_PENDING' })
    expect(certificateRejectionOf(withoutList)).toEqual({ status: 422, code: 'TREATMENT_PENDING', message: 'Hay residuos sin tratar.', pending: [], missing: [] })
  })

  test('spec 028 FR-012 §1 "Listos para emitir": ready_to_issue viaja como 1 y solo si es true', async () => {
    respond(fakeResponse(200, { data: [], meta: { current_page: 1, last_page: 1, per_page: 25, total: 0, counts: { drafts: 0 } } }))
    await listCertificates({ tab: 'drafts', ready_to_issue: true })
    expect(Object.fromEntries(endpointCall().params)).toEqual({ tab: 'drafts', ready_to_issue: '1' })

    await listCertificates({ tab: 'drafts', ready_to_issue: false })
    expect(Object.fromEntries(endpointCall().params)).toEqual({ tab: 'drafts' })
  })

  test('422 NOT_DRAFT, UNKNOWN_ITEM e INVALID_SIGNATURE conservan su código', async () => {
    for (const code of ['NOT_DRAFT', 'UNKNOWN_ITEM', 'INVALID_SIGNATURE']) {
      const error = new ApiValidationError('x', { certificate: [`Mensaje ${code}`] }, { code })
      expect(certificateRejectionOf(error)).toEqual({ status: 422, code, message: `Mensaje ${code}` })
    }
  })

  test('errores por ítem items.N.campo -> {N: {campo: mensaje}}', async () => {
    const error = new ApiValidationError('Validación.', {
      'items.0.treated_from': ['No puede ser anterior a la recepción.', 'otro'],
      'items.0.treated_until': ['No puede ser futura.'],
      'items.2.treated_from': ['Desde no puede ser mayor que hasta.'],
      expected_version: ['Requerido.'],
    })
    expect(certificateItemErrorsOf(error)).toEqual({
      0: { treated_from: 'No puede ser anterior a la recepción.', treated_until: 'No puede ser futura.' },
      2: { treated_from: 'Desde no puede ser mayor que hasta.' },
    })
    // Sin `code` no es un rechazo con código.
    expect(certificateRejectionOf(error)).toBeNull()
    expect(certificateItemErrorsOf(new Error('x'))).toEqual({})

    const coded = new ApiValidationError('x', { 'items.1.disposal_method': ['Muy largo.'] }, { code: 'UNKNOWN_ITEM' })
    expect(certificateRejectionOf(coded)?.item_errors).toEqual({ 1: { disposal_method: 'Muy largo.' } })
  })

  test('rechazos sin código o de otro tipo -> null', () => {
    expect(certificateRejectionOf(new ConflictError('x'))).toBeNull()
    expect(certificateRejectionOf(new ForbiddenError('x'))).toBeNull()
    expect(certificateRejectionOf(new Error('x'))).toBeNull()
    expect(certificateRejectionOf(null)).toBeNull()
  })

  test('403, 404 y 429 conservan su clase', async () => {
    respondOnce(fakeResponse(403, { message: 'Sin permiso.' }))
    await expect(getCertificate('cer-1')).rejects.toBeInstanceOf(ForbiddenError)
    respondOnce(fakeResponse(404, { message: 'No encontrado.' }))
    await expect(getCertificate('cer-1')).rejects.toBeInstanceOf(NotFoundError)
    respondOnce(fakeResponse(429, { message: 'Too Many Attempts.' }, { 'Retry-After': '30' }))
    const error = await getCertificate('cer-1').catch((e: unknown) => e)
    expect(error).toBeInstanceOf(RateLimitError)
    expect((error as RateLimitError).retryAfterSeconds).toBe(30)
  })

  test('codifica el uuid en la ruta', async () => {
    await getCertificate('a/b')
    expect(endpointCall().path).toBe('/api/admin/certificates/a%2Fb')
  })

  // ---- T028 (US2): bandeja, entrega, revocación y PDF ------------------------

  test('§1 bandeja: GET con pestaña, página y filtros; omite los vacíos', async () => {
    const page = { data: [], meta: { current_page: 2, last_page: 2, per_page: 50, total: 51, counts: { drafts: 1 } } }
    respond(fakeResponse(200, page))
    await expect(
      listCertificates({ tab: 'drafts', page: 2, generator_id: 5, branch_id: 6, waste_id: 7, from: '2026-11-01', to: '' })
    ).resolves.toEqual(page)
    const { path, params } = endpointCall()
    expect(path).toBe('/api/admin/certificates')
    expect(Object.fromEntries(params)).toEqual({
      tab: 'drafts',
      page: '2',
      generator_id: '5',
      branch_id: '6',
      waste_id: '7',
      from: '2026-11-01',
    })
  })

  test('§1 bandeja: sin pestaña (la primera de la perspectiva) y meta.perspective', async () => {
    const page = { data: [], meta: { current_page: 1, last_page: 1, per_page: 50, total: 0, counts: { available: 0 }, perspective: 'GENERATOR' } }
    respond(fakeResponse(200, page))
    await expect(listCertificates({ page: 1 })).resolves.toEqual(page)
    expect(Object.fromEntries(endpointCall().params)).toEqual({ page: '1' })
  })

  test('§1b opciones de filtros: GET certificates/filters y desempaqueta data', async () => {
    const options = {
      generators: [{ id: 10, name: 'Generador Andes' }],
      branches: [{ id: 11, name: 'Sede Norte', generator_id: 10 }],
      wastes: [{ id: 5, name: 'Aceite usado' }],
    }
    respond(fakeResponse(200, { data: options }))
    await expect(getCertificateFilters()).resolves.toEqual(options)
    expect(endpointCall().path).toBe('/api/admin/certificates/filters')
  })

  test('§1 bandeja: pestaña inválida -> 422 ApiValidationError', async () => {
    respond(fakeResponse(422, { message: 'Pestaña inválida.', errors: { tab: ['Pestaña inválida.'] } }))
    await expect(listCertificates({ tab: 'third_party' })).rejects.toBeInstanceOf(ApiValidationError)
  })

  test.each([
    ['enable', () => enableCertificate('cer-1', { expected_version: 4 }), { expected_version: 4 }],
    ['retain', () => retainCertificate('cer-1', { expected_version: 4, note: 'Falta soporte' }), { expected_version: 4, note: 'Falta soporte' }],
    [
      'request-correction',
      () => requestCertificateCorrection('cer-1', { expected_version: 4, note: 'Revisar fechas' }),
      { expected_version: 4, note: 'Revisar fechas' },
    ],
    [
      'answer-correction',
      () => answerCertificateCorrection('cer-1', { expected_version: 5, note: 'Corregido' }),
      { expected_version: 5, note: 'Corregido' },
    ],
    ['revoke', () => revokeCertificate('cer-1', { expected_version: 6, reason: 'Error en cantidades' }), { expected_version: 6, reason: 'Error en cantidades' }],
  ])('§6/§7 %s: POST con su cuerpo y desempaqueta data', async (action, call, body) => {
    await expect(call()).resolves.toEqual(detail)
    const { path, init } = endpointCall()
    expect(path).toBe(`/api/admin/certificates/cer-1/${action}`)
    expect(init.method).toBe('POST')
    expect(JSON.parse(String(init.body))).toEqual(body)
  })

  test('§6 INVALID_DELIVERY_STATE y §7 NOT_ISSUED normalizados (spec 029: ya no existe EXPIRED)', async () => {
    respondOnce(
      fakeResponse(422, { message: 'x', code: 'INVALID_DELIVERY_STATE', errors: { delivery_status: ['Ya está disponible.'] } })
    )
    const delivery = await enableCertificate('cer-1', { expected_version: 4 }).catch((e: unknown) => e)
    expect(certificateRejectionOf(delivery)).toEqual({ status: 422, code: 'INVALID_DELIVERY_STATE', message: 'Ya está disponible.' })

    for (const code of ['NOT_ISSUED', 'SLOT_ALREADY_SIGNED', 'SOURCES_NOT_CONFIRMED']) {
      respondOnce(fakeResponse(422, { message: 'x', code, errors: { certificate: [code] } }))
      const error = await revokeCertificate('cer-1', { expected_version: 6, reason: 'r' }).catch((e: unknown) => e)
      expect(certificateRejectionOf(error)?.code).toBe(code)
    }
  })

  test('§5 PDF: GET con la cookie, sin CSRF, blob y nombre de Content-Disposition', async () => {
    const blob = new Blob(['%PDF'])
    respond(binaryResponse(blob, { 'Content-Disposition': 'attachment; filename="CER-2026-000001.pdf"' }))
    await expect(downloadCertificatePdf('cer-1')).resolves.toEqual({ blob, filename: 'CER-2026-000001.pdf' })
    expect(fetchMock).toHaveBeenCalledTimes(1)
    const { path, init } = endpointCall()
    expect(path).toBe('/api/admin/certificates/cer-1/pdf')
    expect(init.credentials).toBe('include')
    expect(new Headers(init.headers).get('Accept')).toBe('application/json')
  })

  test('§5 PDF: filename* y respaldo sin cabecera', async () => {
    const blob = new Blob(['%PDF'])
    respondOnce(binaryResponse(blob, { 'Content-Disposition': "attachment; filename=x.pdf; filename*=UTF-8''CER-2026-%C3%B1.pdf" }))
    expect((await downloadCertificatePdf('cer-1')).filename).toBe('CER-2026-ñ.pdf')
    respondOnce(binaryResponse(blob))
    expect((await downloadCertificatePdf('cer-1')).filename).toBe('certificado-cer-1.pdf')
  })

  test('§5 PDF: 404 NotFoundError, 403 ForbiddenError y 429 RateLimitError', async () => {
    respondOnce(fakeResponse(404, { message: 'No encontrado.' }))
    await expect(downloadCertificatePdf('cer-1')).rejects.toBeInstanceOf(NotFoundError)
    respondOnce(fakeResponse(403, { message: 'Sin permiso.' }))
    await expect(downloadCertificatePdf('cer-1')).rejects.toBeInstanceOf(ForbiddenError)
    respondOnce(fakeResponse(429, {}, { 'Retry-After': '12' }))
    const error = await downloadCertificatePdf('cer-1').catch((e: unknown) => e)
    expect(error).toBeInstanceOf(RateLimitError)
    expect((error as RateLimitError).retryAfterSeconds).toBe(12)
  })

  // ---- T028 (US5, §8): certificado del tercero -------------------------------

  test('§8 listar del tercero: GET por solicitud y desempaqueta data', async () => {
    const versions = [{ uuid: 'tp-1', is_current: true }]
    respond(fakeResponse(200, { data: versions }))
    await expect(listThirdPartyCertificates('sr-1')).resolves.toEqual(versions)
    expect(endpointCall().path).toBe('/api/admin/service-requests/sr-1/third-party-certificates')
  })

  test('§8 subir del tercero: POST multipart con todos los campos; motivo solo si viene', async () => {
    const created = { uuid: 'tp-2', is_current: true }
    respond(fakeResponse(201, { data: created }))
    const file = new File(['%PDF'], 'tercero.pdf', { type: 'application/pdf' })
    await expect(
      uploadThirdPartyCertificate('sr-1', {
        external_gestor_organization_id: 9,
        file,
        external_certificate_number: 'EXT-77',
        external_issued_on: '2026-11-20',
        external_gestor_name: 'Gestor Externo SAS',
      })
    ).resolves.toEqual(created)
    const { path, init } = endpointCall()
    expect(path).toBe('/api/admin/service-requests/sr-1/third-party-certificates')
    expect(init.method).toBe('POST')
    const form = init.body as FormData
    expect(form).toBeInstanceOf(FormData)
    expect(form.get('external_gestor_organization_id')).toBe('9')
    expect((form.get('file') as File).name).toBe('tercero.pdf')
    expect(form.get('external_certificate_number')).toBe('EXT-77')
    expect(form.get('external_issued_on')).toBe('2026-11-20')
    expect(form.get('external_gestor_name')).toBe('Gestor Externo SAS')
    expect(form.has('replacement_reason')).toBe(false)
    expect(new Headers(init.headers).get('Content-Type')).toBeNull()

    await uploadThirdPartyCertificate('sr-1', {
      external_gestor_organization_id: 9,
      file,
      external_certificate_number: 'EXT-78',
      external_issued_on: '2026-11-21',
      external_gestor_name: 'Gestor Externo SAS',
      replacement_reason: 'Número corregido',
    })
    expect((endpointCall().init.body as FormData).get('replacement_reason')).toBe('Número corregido')
  })

  test('§8 subir del tercero: 422 NOT_READY / REASON_REQUIRED normalizados', async () => {
    respondOnce(fakeResponse(422, { message: 'x', code: 'REASON_REQUIRED', errors: { replacement_reason: ['Indique el motivo.'] } }))
    const error = await uploadThirdPartyCertificate('sr-1', {
      external_gestor_organization_id: 9,
      file: new File(['x'], 'a.pdf'),
      external_certificate_number: 'E',
      external_issued_on: '2026-11-20',
      external_gestor_name: 'G',
    }).catch((e: unknown) => e)
    expect(certificateRejectionOf(error)).toEqual({ status: 422, code: 'REASON_REQUIRED', message: 'Indique el motivo.' })
  })

  test('§8 descargar del tercero: GET file con la cookie y nombre', async () => {
    const blob = new Blob(['%PDF'])
    respondOnce(binaryResponse(blob, { 'Content-Disposition': 'attachment; filename="EXT-77.pdf"' }))
    await expect(downloadThirdPartyCertificate('tp-1')).resolves.toEqual({ blob, filename: 'EXT-77.pdf' })
    const { path, init } = endpointCall()
    expect(path).toBe('/api/admin/third-party-certificates/tp-1/file')
    expect(init.credentials).toBe('include')
    respondOnce(binaryResponse(blob))
    expect((await downloadThirdPartyCertificate('tp-1')).filename).toBe('certificado-tercero-tp-1.pdf')
  })
})
