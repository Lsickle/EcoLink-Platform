import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { ApiValidationError, NotFoundError, RateLimitError } from '../../lib/api-client'
import {
  exportMailHistory,
  fetchMailHistoryHtml,
  getMailHistoryEntry,
  listMailHistory,
  mailHistoryQuery,
  mailHistoryRejectionOf,
  resendMail,
} from './mailHistoryApi'
import type { MailHistoryDetail } from './mailHistoryTypes'

type FakeResponseInit = { body?: unknown; headers?: Record<string, string>; text?: string; blob?: Blob }

function fakeResponse(status: number, init: FakeResponseInit = {}) {
  return {
    ok: status >= 200 && status < 300,
    status,
    json: () => (init.body === undefined ? Promise.reject(new Error('no json')) : Promise.resolve(init.body)),
    text: () => Promise.resolve(init.text ?? ''),
    blob: () => Promise.resolve(init.blob ?? new Blob([])),
    headers: new Headers(init.headers ?? {}),
  }
}

const fetchMock = vi.fn()

function lastCall() {
  const [url, init] = fetchMock.mock.calls.at(-1) ?? []
  return { url: new URL(String(url)), init: (init ?? {}) as RequestInit }
}

const DETAIL: MailHistoryDetail = {
  uuid: 'mail-1',
  created_at: '2026-11-26T10:00:00-05:00',
  status: 'FAILED',
  category: 'BUSINESS',
  mail_type: 'service_request.submitted',
  mail_type_label: 'Solicitud de Cargue enviada',
  recipient_email: 'ana@example.com',
  recipient_user: { name: 'Ana' },
  organization: { id: 3, name: 'Generador Andes' },
  subject: 'Solicitud SC-2026-000001 enviada',
  attempts: 2,
  is_resend: false,
  text_body: 'Hola',
  html_available: true,
  attachments: [],
  deliveries: [],
  parent: null,
  resends: [],
  last_error: 'Connection refused',
  permissions: { resend: true, export: true },
  can_resend: true,
  resend_blocked_reason: null,
  resend_blocked_message: null,
  resend_address: 'ana@example.com',
}

// Spec 024 (T011, contracts/api.md §1–§5): cliente sin JSX del historial de correos.
describe('mailHistoryApi (spec 024 T011)', () => {
  beforeEach(() => {
    vi.stubGlobal('fetch', fetchMock)
  })

  afterEach(() => {
    fetchMock.mockReset()
    vi.unstubAllGlobals()
  })

  test('spec 024 FR-007 §1 mailHistoryQuery manda solo los filtros con valor, con recorte de espacios', () => {
    expect(
      mailHistoryQuery({
        status: 'FAILED',
        category: 'BUSINESS',
        mail_type: 'service_request.submitted',
        organization_id: 3,
        recipient: '  ana ',
        from: '2026-11-01',
        to: '2026-11-30',
        q: '',
      }).toString()
    ).toBe('status=FAILED&category=BUSINESS&mail_type=service_request.submitted&organization_id=3&recipient=ana&from=2026-11-01&to=2026-11-30')
    expect(mailHistoryQuery({ recipient: '   ' }).toString()).toBe('')
  })

  test('spec 024 FR-007 §1 listMailHistory pide la página con los filtros y la cookie de sesión', async () => {
    const body = { data: [], meta: { current_page: 2, last_page: 3, per_page: 25, total: 60, mail_types: [] } }
    fetchMock.mockResolvedValue(fakeResponse(200, { body }))

    const result = await listMailHistory({ status: 'SENT', q: 'Solicitud', page: 2 })

    const { url, init } = lastCall()
    expect(url.pathname).toBe('/api/admin/mail-history')
    expect(Object.fromEntries(url.searchParams)).toEqual({ status: 'SENT', q: 'Solicitud', page: '2' })
    expect(init.credentials).toBe('include')
    expect(result).toEqual(body)

    await listMailHistory()
    expect(lastCall().url.search).toBe('')

    await listMailHistory({ page: 1 })
    expect(lastCall().url.search).toBe('')
  })

  test('spec 024 FR-008 §2 getMailHistoryEntry codifica el uuid y devuelve `data`', async () => {
    fetchMock.mockResolvedValue(fakeResponse(200, { body: { data: DETAIL } }))

    const detail = await getMailHistoryEntry('mail-1')

    expect(lastCall().url.pathname).toBe('/api/admin/mail-history/mail-1')
    expect(detail).toEqual(DETAIL)
  })

  test('spec 024 FR-013 §2 un 404 (no staff o inexistente) sale como NotFoundError', async () => {
    fetchMock.mockResolvedValue(fakeResponse(404, { body: { message: 'No encontrado.' } }))

    await expect(getMailHistoryEntry('x')).rejects.toBeInstanceOf(NotFoundError)
  })

  test('spec 024 FR-008 §3 fetchMailHistoryHtml trae el HTML guardado con la cookie de sesión', async () => {
    fetchMock.mockResolvedValue(fakeResponse(200, { text: '<p>Hola</p>', headers: { 'Content-Type': 'text/html' } }))

    const html = await fetchMailHistoryHtml('mail-1')

    const { url, init } = lastCall()
    expect(url.pathname).toBe('/api/admin/mail-history/mail-1/html')
    expect(init.credentials).toBe('include')
    expect(html).toBe('<p>Hola</p>')

    fetchMock.mockResolvedValue(fakeResponse(404, { body: { message: 'No encontrado.' } }))
    await expect(fetchMailHistoryHtml('mail-1')).rejects.toBeInstanceOf(NotFoundError)
  })

  test('spec 024 FR-009 §4 resendMail hace POST y devuelve la entrada nueva', async () => {
    fetchMock.mockResolvedValue(fakeResponse(202, { body: { data: { uuid: 'mail-2' } } }))

    const result = await resendMail('mail-1')

    const { url, init } = lastCall()
    expect(url.pathname).toBe('/api/admin/mail-history/mail-1/resend')
    expect(init.method).toBe('POST')
    expect(result).toEqual({ uuid: 'mail-2' })
  })

  test.each(['NOT_RESENDABLE', 'RECIPIENT_UNAVAILABLE', 'ATTACHMENT_UNAVAILABLE'])('spec 024 FR-010 §4 422 %s se traduce a rechazo con código', async (code) => {
    fetchMock.mockResolvedValue(fakeResponse(422, { body: { message: 'Rechazado.', code, errors: { mail: [`Mensaje ${code}`] } } }))

    const error = await resendMail('mail-1').catch((caught) => caught)

    expect(error).toBeInstanceOf(ApiValidationError)
    expect(mailHistoryRejectionOf(error)).toEqual({ status: 422, code, message: `Mensaje ${code}` })
  })

  test('§4 429 (10/min) sale como RateLimitError', async () => {
    fetchMock.mockResolvedValue(fakeResponse(429, { body: {}, headers: { 'Retry-After': '42' } }))

    const error = await resendMail('mail-1').catch((caught) => caught)

    expect(error).toBeInstanceOf(RateLimitError)
    expect((error as RateLimitError).retryAfterSeconds).toBe(42)
  })

  test('spec 024 FR-012 §5 exportMailHistory descarga el CSV con los filtros actuales y el nombre del servidor', async () => {
    const blob = new Blob(['﻿fecha;estado'], { type: 'text/csv' })
    fetchMock.mockResolvedValue(
      fakeResponse(200, { blob, headers: { 'Content-Disposition': 'attachment; filename="historial-correos-20261126-1030.csv"' } })
    )

    const file = await exportMailHistory({ status: 'FAILED', from: '2026-11-01', organization_id: 3 })

    const { url, init } = lastCall()
    expect(url.pathname).toBe('/api/admin/mail-history/export')
    expect(Object.fromEntries(url.searchParams)).toEqual({ status: 'FAILED', organization_id: '3', from: '2026-11-01' })
    expect(init.credentials).toBe('include')
    expect(file).toEqual({ blob, filename: 'historial-correos-20261126-1030.csv' })
  })

  test('§5 sin Content-Disposition usa un nombre por defecto', async () => {
    fetchMock.mockResolvedValue(fakeResponse(200, { blob: new Blob(['x']) }))

    const file = await exportMailHistory({})

    expect(file.filename).toBe('historial-correos.csv')
    expect(lastCall().url.search).toBe('')
  })

  test('spec 024 FR-012 §5 422 EXPORT_TOO_LARGE se traduce a rechazo con código, con o sin `errors`', async () => {
    fetchMock.mockResolvedValue(fakeResponse(422, { body: { message: 'Son más de 50 000 filas; acota las fechas.', code: 'EXPORT_TOO_LARGE' } }))

    const error = await exportMailHistory({}).catch((caught) => caught)

    expect(error).toBeInstanceOf(ApiValidationError)
    expect(mailHistoryRejectionOf(error)).toEqual({ status: 422, code: 'EXPORT_TOO_LARGE', message: 'Son más de 50 000 filas; acota las fechas.' })
  })

  test('§5 429 (5/min) sale como RateLimitError y 404 como NotFoundError', async () => {
    fetchMock.mockResolvedValue(fakeResponse(429, { body: {}, headers: { 'Retry-After': '30' } }))
    const limited = await exportMailHistory({}).catch((caught) => caught)
    expect(limited).toBeInstanceOf(RateLimitError)
    expect((limited as RateLimitError).retryAfterSeconds).toBe(30)

    fetchMock.mockResolvedValue(fakeResponse(404, { body: { message: 'No encontrado.' } }))
    await expect(exportMailHistory({})).rejects.toBeInstanceOf(NotFoundError)
  })

  test('mailHistoryRejectionOf devuelve null para errores sin código', () => {
    expect(mailHistoryRejectionOf(new ApiValidationError('x', { a: ['b'] }, { message: 'x' }))).toBeNull()
    expect(mailHistoryRejectionOf(new Error('x'))).toBeNull()
  })
})
