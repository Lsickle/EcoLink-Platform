import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { fetchHomeSummary } from './api'
import { RateLimitError } from '../../lib/api-client'
import type { HomeSummary } from './types'

function fakeResponse(status: number, body: unknown = {}, headers: Record<string, string> = {}) {
  return { ok: status >= 200 && status < 300, status, json: () => Promise.resolve(body), headers: new Headers(headers) }
}

const SUMMARY: HomeSummary = {
  generated_at: '2026-11-17T15:04:05-05:00',
  today: '2026-11-17',
  timezone: 'America/Bogota',
  cards: [
    {
      key: 'routes_today',
      module: 'LOGISTICA',
      label: 'Recorridos de hoy',
      status: 'ok',
      count: 3,
      breakdown: [
        { key: 'CONF', label: 'Confirmados', count: 2 },
        { key: 'EJEC', label: 'En ruta', count: 1 },
      ],
      href: '/admin/collection-routes?date=2026-11-17',
    },
    {
      key: 'receptions_to_register',
      module: 'OPERACIONES',
      label: 'Recepciones por registrar',
      status: 'unavailable',
      count: null,
      breakdown: [],
      href: '/admin/unload-receptions?status=DECLARED',
    },
  ],
}

// Spec 017 (T004, contracts/api.md): cliente sin JSX del resumen de Inicio.
describe('fetchHomeSummary (spec 017 T004)', () => {
  const fetchMock = vi.fn()

  beforeEach(() => {
    vi.stubGlobal('fetch', fetchMock)
  })

  afterEach(() => {
    fetchMock.mockReset()
    vi.unstubAllGlobals()
  })

  test('pide GET /api/admin/home-summary con la cookie de sesión y sin parámetros', async () => {
    fetchMock.mockResolvedValue(fakeResponse(200, SUMMARY))

    await fetchHomeSummary()

    const [url, init] = fetchMock.mock.calls.at(-1) ?? []
    const parsed = new URL(String(url))
    expect(parsed.pathname).toBe('/api/admin/home-summary')
    expect(parsed.search).toBe('')
    expect((init as RequestInit).credentials).toBe('include')
    expect((init as RequestInit).method ?? 'GET').toBe('GET')
  })

  test('devuelve la respuesta tal cual, con tarjetas ok y no disponibles (FR-009)', async () => {
    fetchMock.mockResolvedValue(fakeResponse(200, SUMMARY))

    const summary = await fetchHomeSummary()

    expect(summary).toEqual(SUMMARY)
    expect(summary.cards[1]).toMatchObject({ status: 'unavailable', count: null })
  })

  test('sin sesión (401) lanza un error', async () => {
    fetchMock.mockResolvedValue(fakeResponse(401, { message: 'Unauthenticated.' }))

    await expect(fetchHomeSummary()).rejects.toThrow()
  })

  // Aclaraciones 19 y 21: "Actualizar" recalcula sin la caché (`refresh=1`),
  // limitado a 10 por minuto -> 429 con `Retry-After`.
  test('con refresh pide ?refresh=1', async () => {
    fetchMock.mockResolvedValue(fakeResponse(200, SUMMARY))

    await fetchHomeSummary({ refresh: true })

    const parsed = new URL(String(fetchMock.mock.calls.at(-1)?.[0]))
    expect(parsed.pathname).toBe('/api/admin/home-summary')
    expect(parsed.searchParams.get('refresh')).toBe('1')
  })

  test('el 429 llega como RateLimitError con los segundos de Retry-After', async () => {
    fetchMock.mockResolvedValue(fakeResponse(429, { message: 'Too Many Attempts.' }, { 'Retry-After': '37' }))

    const error = await fetchHomeSummary({ refresh: true }).catch((caught: unknown) => caught)

    expect(error).toBeInstanceOf(RateLimitError)
    expect((error as RateLimitError).retryAfterSeconds).toBe(37)
  })
})
