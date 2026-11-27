import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { ApiValidationError, ConflictError, NotFoundError, RateLimitError } from '../../lib/api-client'
import {
  getNotificationEvent,
  listNotificationEvents,
  listNotificationEventVersions,
  notificationEventRejectionOf,
  previewNotificationEvent,
  restoreNotificationEventVersion,
  sendNotificationEventTest,
  updateNotificationEvent,
} from './notificationEventsApi'
import { forbiddenTextReason, templateTextIssues, type NotificationEventDetail } from './notificationEventsTypes'

function fakeResponse(status: number, body: unknown = {}, headers: Record<string, string> = {}) {
  return { ok: status >= 200 && status < 300, status, json: () => Promise.resolve(body), headers: new Headers(headers) }
}

const fetchMock = vi.fn()

function lastCall() {
  const [url, init] = fetchMock.mock.calls.at(-1) ?? []
  return { url: new URL(String(url)), init: (init ?? {}) as RequestInit }
}

const DETAIL: NotificationEventDetail = {
  code: 'certificate.available',
  name: 'Certificado disponible',
  category: 'certificates',
  permission_code: 'certificates.read',
  recipient_mode: 'ORGANIZATION_PERMISSION',
  is_active: true,
  criticality: 'CRITICAL',
  template: { title: 'Certificado disponible', body: '{certificate_code} de {gestor_name}', version: 3, invalid_variables: [] },
  defaults: { title: 'Certificado disponible', body: '{certificate_code} de {gestor_name}' },
  variables: [{ name: 'certificate_code', description: 'Número del certificado', example: 'CER-2026-000004' }],
  roles: [],
  available_roles: [{ id: 1, code: 'ADMINISTRADOR', name: 'Administrador' }],
  limits: { title: 200, body: 500 },
  permissions: { manage: true },
}

// Spec 023 (T010, contracts/api.md §1–§7): cliente sin JSX de la administración de la bandeja.
describe('notificationEventsApi (spec 023 T010)', () => {
  beforeEach(() => {
    vi.stubGlobal('fetch', fetchMock)
  })

  afterEach(() => {
    fetchMock.mockReset()
    vi.unstubAllGlobals()
  })

  test('spec 023 FR-001 §1 listNotificationEvents manda solo los filtros con valor; active como 1/0', async () => {
    const body = { data: [], meta: { categories: ['certificates'] } }
    fetchMock.mockResolvedValue(fakeResponse(200, body))

    const result = await listNotificationEvents({ category: 'certificates', active: false, criticality: undefined })

    const { url, init } = lastCall()
    expect(url.pathname).toBe('/api/admin/notification-events')
    expect(Object.fromEntries(url.searchParams)).toEqual({ category: 'certificates', active: '0' })
    expect(init.credentials).toBe('include')
    expect(result).toEqual(body)

    await listNotificationEvents({ active: true, criticality: 'CRITICAL' })
    expect(Object.fromEntries(lastCall().url.searchParams)).toEqual({ active: '1', criticality: 'CRITICAL' })

    await listNotificationEvents()
    expect(lastCall().url.search).toBe('')
  })

  test('§2 getNotificationEvent codifica el código y devuelve `data`', async () => {
    fetchMock.mockResolvedValue(fakeResponse(200, { data: DETAIL }))

    const detail = await getNotificationEvent('certificate.available')

    expect(lastCall().url.pathname).toBe('/api/admin/notification-events/certificate.available')
    expect(detail).toEqual(DETAIL)
  })

  test('§2 un 404 (no staff) sale como NotFoundError', async () => {
    fetchMock.mockResolvedValue(fakeResponse(404, { message: 'No encontrado.' }))

    await expect(getNotificationEvent('x')).rejects.toBeInstanceOf(NotFoundError)
  })

  test('spec 023 FR-015 §3 updateNotificationEvent hace PUT con expected_version y solo lo que cambia', async () => {
    fetchMock.mockResolvedValue(fakeResponse(200, { data: { ...DETAIL, template: { ...DETAIL.template, version: 4 } } }))

    const detail = await updateNotificationEvent('certificate.available', { expected_version: 3, title: 'Nuevo', role_ids: [2] })

    const { url, init } = lastCall()
    expect(url.pathname).toBe('/api/admin/notification-events/certificate.available')
    expect(init.method).toBe('PUT')
    expect(JSON.parse(String(init.body))).toEqual({ expected_version: 3, title: 'Nuevo', role_ids: [2] })
    expect(detail.template.version).toBe(4)
  })

  test('§3 409 TEMPLATE_CHANGED se traduce a rechazo con código', async () => {
    fetchMock.mockResolvedValue(fakeResponse(409, { message: 'El aviso cambió.', code: 'TEMPLATE_CHANGED', current_version: 5 }))

    const error = await updateNotificationEvent('x', { expected_version: 1 }).catch((caught) => caught)

    expect(error).toBeInstanceOf(ConflictError)
    expect(notificationEventRejectionOf(error)).toEqual({ status: 409, code: 'TEMPLATE_CHANGED', message: 'El aviso cambió.', current_version: 5 })
  })

  test('spec 023 FR-006 §3 422 UNKNOWN_VARIABLE trae la lista de variables', async () => {
    fetchMock.mockResolvedValue(
      fakeResponse(422, {
        message: 'Variable desconocida.',
        code: 'UNKNOWN_VARIABLE',
        variables: ['placa'],
        malformed: true,
        errors: { title: ['El texto usa variables que el aviso no ofrece: placa.'] },
      })
    )

    const error = await updateNotificationEvent('x', { expected_version: 1, title: '{placa}' }).catch((caught) => caught)

    expect(error).toBeInstanceOf(ApiValidationError)
    expect(notificationEventRejectionOf(error)).toEqual({
      status: 422,
      code: 'UNKNOWN_VARIABLE',
      message: 'El texto usa variables que el aviso no ofrece: placa.',
      variables: ['placa'],
      malformed: true,
    })
  })

  test('§3 422 UNKNOWN_ROLE trae los role_ids rechazados', async () => {
    fetchMock.mockResolvedValue(fakeResponse(422, { message: 'Rol.', code: 'UNKNOWN_ROLE', role_ids: [99], errors: { role_ids: ['Rol inexistente.'] } }))

    const error = await updateNotificationEvent('x', { expected_version: 1, role_ids: [99] }).catch((caught) => caught)

    expect(notificationEventRejectionOf(error)).toEqual({ status: 422, code: 'UNKNOWN_ROLE', message: 'Rol inexistente.', role_ids: [99] })
  })

  test.each(['CRITICAL_CANNOT_BE_DISABLED', 'RECIPIENTS_FIXED'])('§3 422 %s se traduce con su código', async (code) => {
    fetchMock.mockResolvedValue(fakeResponse(422, { message: 'Rechazado.', code, errors: { field: [`Mensaje ${code}`] } }))

    const error = await updateNotificationEvent('x', { expected_version: 1 }).catch((caught) => caught)

    expect(notificationEventRejectionOf(error)).toEqual({ status: 422, code, message: `Mensaje ${code}` })
  })

  test('un 422 de largo/vacío sin código no es un rechazo con código (se maneja por campo)', async () => {
    fetchMock.mockResolvedValue(fakeResponse(422, { message: 'Inválido.', errors: { body: ['El cuerpo es obligatorio.'] } }))

    const error = await updateNotificationEvent('x', { expected_version: 1, body: '' }).catch((caught) => caught)

    expect(error).toBeInstanceOf(ApiValidationError)
    expect(notificationEventRejectionOf(error)).toBeNull()
    expect((error as ApiValidationError).firstError('body')).toBe('El cuerpo es obligatorio.')
  })

  test('spec 023 FR-007 §4 previewNotificationEvent manda título y cuerpo', async () => {
    fetchMock.mockResolvedValue(
      fakeResponse(200, { data: { title: 'Certificado disponible', body: 'CER-2026-000004', length: { title: 22, body: 15 }, near_limit: false } })
    )

    const preview = await previewNotificationEvent('certificate.available', { title: 'Certificado disponible', body: '{certificate_code}' })

    const { url, init } = lastCall()
    expect(url.pathname).toBe('/api/admin/notification-events/certificate.available/preview')
    expect(init.method).toBe('POST')
    expect(JSON.parse(String(init.body))).toEqual({ title: 'Certificado disponible', body: '{certificate_code}' })
    expect(preview).toEqual({ title: 'Certificado disponible', body: 'CER-2026-000004', length: { title: 22, body: 15 }, near_limit: false })
  })

  test('spec 023 FR-007 §5 sendNotificationEventTest crea la prueba; 429 sale como RateLimitError', async () => {
    fetchMock.mockResolvedValue(fakeResponse(201, { data: { uuid: 'abc' } }))

    const result = await sendNotificationEventTest('certificate.available', { title: 'T', body: 'B' })

    const { url, init } = lastCall()
    expect(url.pathname).toBe('/api/admin/notification-events/certificate.available/test')
    expect(init.method).toBe('POST')
    expect(JSON.parse(String(init.body))).toEqual({ title: 'T', body: 'B' })
    expect(result).toEqual({ uuid: 'abc' })

    await sendNotificationEventTest('certificate.available')
    expect(JSON.parse(String(lastCall().init.body))).toEqual({})

    fetchMock.mockResolvedValue(fakeResponse(429, {}, { 'Retry-After': '30' }))
    await expect(sendNotificationEventTest('certificate.available')).rejects.toBeInstanceOf(RateLimitError)
  })

  test('spec 023 FR-013 §6 listNotificationEventVersions devuelve `data`', async () => {
    const versions = [
      { version: 2, reason: 'EDIT', title: 'B', body: 'b', is_active: true, criticality: 'NORMAL', roles: [], changed_fields: ['title'], restored_from_version: null, created_by: { name: 'Ana' }, created_at: '2026-11-26T10:00:00-05:00' },
    ]
    fetchMock.mockResolvedValue(fakeResponse(200, { data: versions }))

    const result = await listNotificationEventVersions('certificate.available')

    expect(lastCall().url.pathname).toBe('/api/admin/notification-events/certificate.available/versions')
    expect(result).toEqual(versions)
  })

  test('spec 023 FR-013 §7 restoreNotificationEventVersion hace POST con expected_version', async () => {
    fetchMock.mockResolvedValue(fakeResponse(200, { data: DETAIL }))

    const detail = await restoreNotificationEventVersion('certificate.available', 1, { expected_version: 4 })

    const { url, init } = lastCall()
    expect(url.pathname).toBe('/api/admin/notification-events/certificate.available/versions/1/restore')
    expect(init.method).toBe('POST')
    expect(JSON.parse(String(init.body))).toEqual({ expected_version: 4 })
    expect(detail).toEqual(DETAIL)
  })
})

// Spec 023 FR-006 / research R3: validación local equivalente a la del servidor.
describe('templateTextIssues (spec 023 FR-006)', () => {
  const names = ['request_number', 'generator_name']

  test('texto sin variables o con variables conocidas no tiene problemas', () => {
    expect(templateTextIssues('Solicitud enviada', names)).toEqual({ unknown: [], malformed: false })
    expect(templateTextIssues('{request_number} de {generator_name}', names)).toEqual({ unknown: [], malformed: false })
  })

  test('variables desconocidas se listan una vez, en orden de aparición', () => {
    expect(templateTextIssues('{placa} {request_number} {nota} {placa}', names)).toEqual({ unknown: ['placa', 'nota'], malformed: false })
  })

  test('llaves sueltas o vacías cuentan como mal formadas', () => {
    expect(templateTextIssues('Hola {request_number', names).malformed).toBe(true)
    expect(templateTextIssues('Hola request_number}', names).malformed).toBe(true)
    expect(templateTextIssues('Hola {}', names).malformed).toBe(true)
    expect(templateTextIssues('{{request_number}}', names).malformed).toBe(true)
  })
})

// Spec 023 (revisión de seguridad, contracts §3–§5 "reglas de texto"): aviso local antes de guardar.
describe('forbiddenTextReason (spec 023 FR-005)', () => {
  test.each(['CER-2026-000001 de {gestor_name}', 'Peso 1.250 kg', 'Generador Andes S.A.S.', 'Solicitud {request_number} enviada', 'Ítem 3.5 listo'])(
    'no rechaza texto normal: %s',
    (text) => {
      expect(forbiddenTextReason(text)).toBeNull()
    }
  )

  test.each(['Entra a https://ejemplo.com', 'Visita www.ejemplo.com', 'Escribe a soporte@ejemplo.co', 'Ve a ecolink.com.co', 'Más en ejemplo.org/x'])(
    'rechaza direcciones web, correos y dominios: %s',
    (text) => {
      expect(forbiddenTextReason(text)).toBe('No se permiten direcciones web, correos ni dominios.')
    }
  )

  test('rechaza caracteres de dirección (bidi)', () => {
    expect(forbiddenTextReason('Hola \u202Eatart')).toBe('El texto tiene caracteres de control o de dirección no permitidos.')
  })
})
