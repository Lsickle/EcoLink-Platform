import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { CertificateNotFoundError, verifyCertificate } from './certificateVerificationApi'
import { RateLimitError } from '../../lib/api-client'

function fakeResponse(status: number, body: unknown = {}, headers: Record<string, string> = {}) {
  return { ok: status >= 200 && status < 300, status, json: () => Promise.resolve(body), headers: new Headers(headers) }
}

const verification = {
  certificate_code: 'CER-2026-000001',
  status: 'VALID',
  issued_at: '2026-11-22T10:00:00-05:00',
  // Spec 029 (contracts §5): sin vencimiento; emisión con hora de Bogotá.
  issued_at_label: '22/11/2026 10:00',
  generator_name: 'Generador SAS',
  gestor_name: 'Gestor SAS',
  items: [{ waste_name: 'Aceite usado', quantity_kg: '120.500', treated_from: '2026-11-21', treated_until: '2026-11-22' }],
  replaced_by_url: null,
}

// Spec 021 (T037, contracts/api.md §9, FR-023–FR-025): verificación pública
// del QR, sin sesión.
describe('verificación pública de certificados (spec 021)', () => {
  const fetchMock = vi.fn()

  beforeEach(() => {
    fetchMock.mockResolvedValue(fakeResponse(200, verification))
    vi.stubGlobal('fetch', fetchMock)
  })

  afterEach(() => {
    fetchMock.mockReset()
    vi.unstubAllGlobals()
  })

  test('GET al endpoint público sin cookie de sesión ni ciclo CSRF', async () => {
    await expect(verifyCertificate('tok_abc-123')).resolves.toEqual(verification)
    expect(fetchMock).toHaveBeenCalledTimes(1)
    const [url, init] = fetchMock.mock.calls[0] as [string, RequestInit]
    expect(new URL(url).pathname).toBe('/api/public/certificates/verify/tok_abc-123')
    expect(init.method ?? 'GET').toBe('GET')
    expect(init.credentials).toBe('omit')
    const headers = new Headers(init.headers)
    expect(headers.get('Accept')).toBe('application/json')
    expect(headers.has('X-XSRF-TOKEN')).toBe(false)
  })

  test('tolera la respuesta envuelta en data', async () => {
    fetchMock.mockResolvedValue(fakeResponse(200, { data: verification }))
    await expect(verifyCertificate('tok')).resolves.toEqual(verification)
  })

  test('codifica el token en la ruta', async () => {
    await verifyCertificate('a/b?c')
    const [url] = fetchMock.mock.calls[0] as [string]
    expect(new URL(url).pathname).toBe('/api/public/certificates/verify/a%2Fb%3Fc')
  })

  test('token vacío -> no encontrado sin llamar al backend', async () => {
    await expect(verifyCertificate('  ')).rejects.toBeInstanceOf(CertificateNotFoundError)
    expect(fetchMock).not.toHaveBeenCalled()
  })

  test('404 -> CertificateNotFoundError', async () => {
    fetchMock.mockResolvedValue(fakeResponse(404, { message: 'No se encontró el certificado.' }))
    await expect(verifyCertificate('nope')).rejects.toBeInstanceOf(CertificateNotFoundError)
  })

  test('429 -> RateLimitError con Retry-After (o 60 s por defecto)', async () => {
    fetchMock.mockResolvedValueOnce(fakeResponse(429, { message: 'Too Many Attempts.' }, { 'Retry-After': '42' }))
    const error = await verifyCertificate('tok').catch((e: unknown) => e)
    expect(error).toBeInstanceOf(RateLimitError)
    expect((error as RateLimitError).retryAfterSeconds).toBe(42)

    fetchMock.mockResolvedValueOnce(fakeResponse(429, {}))
    const fallback = await verifyCertificate('tok').catch((e: unknown) => e)
    expect((fallback as RateLimitError).retryAfterSeconds).toBe(60)
  })

  test('otro error -> Error genérico (no se confunde con no encontrado)', async () => {
    fetchMock.mockResolvedValue(fakeResponse(500, null))
    const error = await verifyCertificate('tok').catch((e: unknown) => e)
    expect(error).toBeInstanceOf(Error)
    expect(error).not.toBeInstanceOf(CertificateNotFoundError)
    expect(error).not.toBeInstanceOf(RateLimitError)
  })
})
