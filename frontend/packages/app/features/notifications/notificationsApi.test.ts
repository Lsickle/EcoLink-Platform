import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { RateLimitError, UnauthenticatedError } from '../../lib/api-client'
import {
  getNotificationSummary,
  listNotifications,
  markAllNotificationsRead,
  updateNotification,
} from './notificationsApi'
import { NOTIFICATION_CATEGORY_LABEL, notificationCategoryLabel } from './notificationsTypes'
import type { InboxNotification } from './notificationsTypes'

function fakeResponse(status: number, body: unknown = {}, headers: Record<string, string> = {}) {
  return { ok: status >= 200 && status < 300, status, json: () => Promise.resolve(body), headers: new Headers(headers) }
}

const NOTIFICATION: InboxNotification = {
  uuid: '7f0c7d8e-1111-4c1a-9a9a-000000000001',
  event: 'certificate.available',
  category: 'certificates',
  title: 'Certificado disponible',
  body: 'CER-2026-000004 de Gestor Planta Norte',
  href: '/admin/certificates/abc',
  created_at: '2026-11-26T10:00:00-05:00',
  read_at: null,
  archived_at: null,
}

function lastCall() {
  const [url, init] = fetchMock.mock.calls.at(-1) ?? []
  return { url: new URL(String(url)), init: (init ?? {}) as RequestInit }
}

const fetchMock = vi.fn()

// Spec 022 (T014, contracts/api.md §1–§5): cliente sin JSX de la bandeja.
describe('notificationsApi (spec 022 T014)', () => {
  beforeEach(() => {
    vi.stubGlobal('fetch', fetchMock)
  })

  afterEach(() => {
    fetchMock.mockReset()
    vi.unstubAllGlobals()
  })

  test('§1 getNotificationSummary pide GET me/notifications/summary y devuelve `data`', async () => {
    fetchMock.mockResolvedValue(fakeResponse(200, { data: { unread_count: 12, latest: [NOTIFICATION] } }))

    const summary = await getNotificationSummary()

    const { url, init } = lastCall()
    expect(url.pathname).toBe('/api/admin/me/notifications/summary')
    expect(url.search).toBe('')
    expect(init.credentials).toBe('include')
    expect(init.method ?? 'GET').toBe('GET')
    expect(summary).toEqual({ unread_count: 12, latest: [NOTIFICATION] })
  })

  test('§2 listNotifications manda solo los filtros con valor', async () => {
    const page = {
      data: [NOTIFICATION],
      meta: { current_page: 2, last_page: 3, per_page: 20, total: 45, categories: ['certificates', 'logistics'] },
    }
    fetchMock.mockResolvedValue(fakeResponse(200, page))

    const result = await listNotifications({ status: 'unread', category: 'certificates', from: '2026-11-01', to: '', page: 2 })

    const { url } = lastCall()
    expect(url.pathname).toBe('/api/admin/me/notifications')
    expect(Object.fromEntries(url.searchParams)).toEqual({ status: 'unread', category: 'certificates', from: '2026-11-01', page: '2' })
    expect(result).toEqual(page)
  })

  test('§2 listNotifications sin parámetros no manda query', async () => {
    fetchMock.mockResolvedValue(fakeResponse(200, { data: [], meta: { current_page: 1, last_page: 1, per_page: 20, total: 0, categories: [] } }))

    await listNotifications()

    expect(lastCall().url.search).toBe('')
  })

  test('§3 updateNotification hace PATCH con el cuerpo y codifica el uuid', async () => {
    const updated = { ...NOTIFICATION, read_at: '2026-11-26T10:05:00-05:00', archived_at: '2026-11-26T10:05:00-05:00' }
    fetchMock.mockResolvedValue(fakeResponse(200, { data: updated }))

    const result = await updateNotification('a/b', { archived: true })

    const { url, init } = lastCall()
    expect(url.pathname).toBe('/api/admin/me/notifications/a%2Fb')
    expect(init.method).toBe('PATCH')
    expect(JSON.parse(String(init.body))).toEqual({ archived: true })
    expect(result).toEqual(updated)
  })

  test('§4 markAllNotificationsRead hace POST read-all y devuelve cuántas cambió', async () => {
    fetchMock.mockResolvedValue(fakeResponse(200, { data: { updated: 12 } }))

    const result = await markAllNotificationsRead()

    const { url, init } = lastCall()
    expect(url.pathname).toBe('/api/admin/me/notifications/read-all')
    expect(init.method).toBe('POST')
    expect(result).toEqual({ updated: 12 })
  })

  test('§5 sesión expirada (401) llega como UnauthenticatedError', async () => {
    fetchMock.mockResolvedValue(fakeResponse(401, { message: 'Unauthenticated.' }))

    const error = await getNotificationSummary().catch((caught: unknown) => caught)

    expect(error).toBeInstanceOf(UnauthenticatedError)
    // Sigue siendo un Error con el mensaje del servidor (los `catch` genéricos no cambian).
    expect(error).toBeInstanceOf(Error)
    expect((error as Error).message).toBe('Unauthenticated.')
  })

  test('§5 el 429 llega como RateLimitError con los segundos de Retry-After', async () => {
    fetchMock.mockResolvedValue(fakeResponse(429, { message: 'Too Many Attempts.' }, { 'Retry-After': '42' }))

    const error = await getNotificationSummary().catch((caught: unknown) => caught)

    expect(error).toBeInstanceOf(RateLimitError)
    expect((error as RateLimitError).retryAfterSeconds).toBe(42)
  })

  test('etiquetas en español de los módulos (data-model §1) y respaldo para uno desconocido', () => {
    expect(Object.keys(NOTIFICATION_CATEGORY_LABEL).sort()).toEqual(
      ['certificates', 'conciliation', 'logistics', 'reception', 'relationships', 'service_requests', 'storage', 'wastes', 'weight_distribution'].sort()
    )
    // Spec 027 (contracts §5): aviso de ocupación del almacenamiento.
    expect(notificationCategoryLabel('storage')).toBe('Almacenamiento')
    expect(notificationCategoryLabel('certificates')).toBe('Certificados')
    expect(notificationCategoryLabel('weight_distribution')).toBe('Distribución de pesos')
    expect(notificationCategoryLabel('nuevo_modulo')).toBe('nuevo_modulo')
  })
})
