import { act, render, screen } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { ForbiddenError, RateLimitError, UnauthenticatedError } from 'app/lib/api-client'
import type { NotificationSummary } from 'app/features/notifications/notificationsTypes'
import { NOTIFICATION_POLL_MS, NotificationSummaryProvider, useNotificationSummary } from './useNotificationSummary'

const summaryMock = vi.fn()
vi.mock('app/features/notifications/notificationsApi', () => ({
  getNotificationSummary: (...args: unknown[]) => summaryMock(...args),
}))

const authRefreshMock = vi.fn()
let mockUser: { id: number; must_change_password?: boolean } | null = { id: 1 }
vi.mock('app/provider/auth', () => ({
  useAuth: () => ({ user: mockUser, isLoading: false, refresh: authRefreshMock, logout: vi.fn() }),
}))

let visibility: DocumentVisibilityState = 'visible'

function setVisibility(next: DocumentVisibilityState) {
  visibility = next
  document.dispatchEvent(new Event('visibilitychange'))
}

function summary(unread: number): NotificationSummary {
  return { unread_count: unread, latest: [] }
}

function Probe({ name }: { name: string }) {
  const { unreadCount, enabled, refresh } = useNotificationSummary()
  return (
    <div>
      <span data-testid={`${name}-count`}>{enabled ? String(unreadCount) : 'off'}</span>
      <button type="button" onClick={() => void refresh()}>{`refresh-${name}`}</button>
    </div>
  )
}

async function renderProvider() {
  const result = render(
    <NotificationSummaryProvider>
      <Probe name="bell" />
      <Probe name="page" />
    </NotificationSummaryProvider>
  )
  await act(async () => {
    await vi.advanceTimersByTimeAsync(0)
  })
  return result
}

async function advance(ms: number) {
  await act(async () => {
    await vi.advanceTimersByTimeAsync(ms)
  })
}

// Spec 022 (T020, US4, FR-014, research R8): sondeo del contador compartido
// por la campana y la página.
describe('useNotificationSummary (spec 022 T020)', () => {
  beforeEach(() => {
    vi.useFakeTimers()
    visibility = 'visible'
    Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => visibility })
    mockUser = { id: 1 }
    summaryMock.mockReset()
    authRefreshMock.mockReset()
    summaryMock.mockResolvedValue(summary(3))
  })

  afterEach(() => {
    vi.useRealTimers()
  })

  test('consulta al montar y comparte el contador entre consumidores', async () => {
    await renderProvider()

    expect(summaryMock).toHaveBeenCalledTimes(1)
    expect(screen.getByTestId('bell-count')).toHaveTextContent('3')
    expect(screen.getByTestId('page-count')).toHaveTextContent('3')
  })

  test('vuelve a consultar cada 60 s con la pestaña visible (US4 escenario 1)', async () => {
    await renderProvider()
    summaryMock.mockResolvedValue(summary(5))

    await advance(NOTIFICATION_POLL_MS - 1)
    expect(summaryMock).toHaveBeenCalledTimes(1)

    await advance(1)
    expect(summaryMock).toHaveBeenCalledTimes(2)
    expect(screen.getByTestId('bell-count')).toHaveTextContent('5')

    await advance(NOTIFICATION_POLL_MS)
    expect(summaryMock).toHaveBeenCalledTimes(3)
  })

  test('con la pestaña oculta no consulta; al volver, consulta de inmediato (US4 escenario 2)', async () => {
    await renderProvider()

    await act(async () => setVisibility('hidden'))
    await advance(5 * NOTIFICATION_POLL_MS)
    expect(summaryMock).toHaveBeenCalledTimes(1)

    summaryMock.mockResolvedValue(summary(8))
    await act(async () => setVisibility('visible'))
    await advance(0)
    expect(summaryMock).toHaveBeenCalledTimes(2)
    expect(screen.getByTestId('bell-count')).toHaveTextContent('8')

    // Y retoma el ciclo de 60 s desde esa consulta.
    await advance(NOTIFICATION_POLL_MS)
    expect(summaryMock).toHaveBeenCalledTimes(3)
  })

  test('no consulta al montar si la pestaña ya está oculta', async () => {
    visibility = 'hidden'
    await renderProvider()

    expect(summaryMock).not.toHaveBeenCalled()

    await act(async () => setVisibility('visible'))
    await advance(0)
    expect(summaryMock).toHaveBeenCalledTimes(1)
  })

  test('ante 401 deja de consultar y sigue el flujo de sesión expirada (US4 escenario 3)', async () => {
    summaryMock.mockRejectedValue(new UnauthenticatedError('Unauthenticated.'))
    await renderProvider()

    expect(authRefreshMock).toHaveBeenCalledTimes(1)
    await advance(5 * NOTIFICATION_POLL_MS)
    await act(async () => setVisibility('hidden'))
    await act(async () => setVisibility('visible'))
    await advance(0)
    expect(summaryMock).toHaveBeenCalledTimes(1)
  })

  test('ante 403 deja de consultar', async () => {
    summaryMock.mockRejectedValue(new ForbiddenError('No tiene permiso.'))
    await renderProvider()

    await advance(5 * NOTIFICATION_POLL_MS)
    await act(async () => setVisibility('hidden'))
    await act(async () => setVisibility('visible'))
    await advance(0)
    expect(summaryMock).toHaveBeenCalledTimes(1)
  })

  test('T022 H7: tras un 403 se reanuda cuando cambia el estado de la sesión', async () => {
    mockUser = { id: 1, must_change_password: true }
    summaryMock.mockRejectedValueOnce(new ForbiddenError('Debe cambiar la contraseña.'))
    const { rerender } = await renderProvider()
    await advance(2 * NOTIFICATION_POLL_MS)
    expect(summaryMock).toHaveBeenCalledTimes(1)

    // Cambió la contraseña: /api/user devuelve el usuario sin la marca.
    mockUser = { id: 1, must_change_password: false }
    rerender(
      <NotificationSummaryProvider>
        <Probe name="bell" />
        <Probe name="page" />
      </NotificationSummaryProvider>
    )
    await advance(0)
    expect(summaryMock).toHaveBeenCalledTimes(2)
    expect(screen.getByTestId('bell-count')).toHaveTextContent('3')

    await advance(NOTIFICATION_POLL_MS)
    expect(summaryMock).toHaveBeenCalledTimes(3)
  })

  test('T022 H7: sin un 403 previo, un cambio en la sesión no repite la consulta', async () => {
    const { rerender } = await renderProvider()
    expect(summaryMock).toHaveBeenCalledTimes(1)

    mockUser = { id: 1, must_change_password: false }
    rerender(
      <NotificationSummaryProvider>
        <Probe name="bell" />
        <Probe name="page" />
      </NotificationSummaryProvider>
    )
    await advance(0)
    expect(summaryMock).toHaveBeenCalledTimes(1)
  })

  test('ante 429 espera los segundos de Retry-After, también al volver a la pestaña', async () => {
    summaryMock.mockRejectedValueOnce(new RateLimitError(150))
    await renderProvider()
    expect(summaryMock).toHaveBeenCalledTimes(1)

    await advance(NOTIFICATION_POLL_MS)
    expect(summaryMock).toHaveBeenCalledTimes(1)

    // Volver a la pestaña antes del plazo no adelanta la consulta.
    await act(async () => setVisibility('hidden'))
    await act(async () => setVisibility('visible'))
    await advance(0)
    expect(summaryMock).toHaveBeenCalledTimes(1)

    await advance(150_000 - NOTIFICATION_POLL_MS)
    expect(summaryMock).toHaveBeenCalledTimes(2)
    expect(screen.getByTestId('bell-count')).toHaveTextContent('3')
  })

  test('un error de red conserva el último contador y sigue consultando', async () => {
    await renderProvider()
    summaryMock.mockRejectedValueOnce(new Error('Failed to fetch'))

    await advance(NOTIFICATION_POLL_MS)
    expect(screen.getByTestId('bell-count')).toHaveTextContent('3')

    summaryMock.mockResolvedValue(summary(1))
    await advance(NOTIFICATION_POLL_MS)
    expect(summaryMock).toHaveBeenCalledTimes(3)
    expect(screen.getByTestId('bell-count')).toHaveTextContent('1')
  })

  test('refresh() consulta enseguida y actualiza a todos los consumidores', async () => {
    await renderProvider()
    summaryMock.mockResolvedValue(summary(0))

    await act(async () => {
      screen.getByRole('button', { name: 'refresh-page' }).click()
      await vi.advanceTimersByTimeAsync(0)
    })

    expect(summaryMock).toHaveBeenCalledTimes(2)
    expect(screen.getByTestId('bell-count')).toHaveTextContent('0')
    expect(screen.getByTestId('page-count')).toHaveTextContent('0')

    // El siguiente sondeo cuenta desde esa consulta.
    await advance(NOTIFICATION_POLL_MS - 1)
    expect(summaryMock).toHaveBeenCalledTimes(2)
    await advance(1)
    expect(summaryMock).toHaveBeenCalledTimes(3)
  })

  test('refresh() durante una consulta en vuelo repite la consulta al terminar', async () => {
    let resolveFirst: (value: NotificationSummary) => void = () => {}
    summaryMock.mockImplementationOnce(() => new Promise<NotificationSummary>((resolve) => (resolveFirst = resolve)))
    render(
      <NotificationSummaryProvider>
        <Probe name="bell" />
      </NotificationSummaryProvider>
    )
    summaryMock.mockResolvedValue(summary(0))

    await act(async () => {
      screen.getByRole('button', { name: 'refresh-bell' }).click()
      await vi.advanceTimersByTimeAsync(0)
    })
    expect(summaryMock).toHaveBeenCalledTimes(1)

    await act(async () => {
      resolveFirst(summary(4))
      await vi.advanceTimersByTimeAsync(0)
    })
    expect(summaryMock).toHaveBeenCalledTimes(2)
    expect(screen.getByTestId('bell-count')).toHaveTextContent('0')
  })

  test('sin sesión no consulta y la campana queda deshabilitada', async () => {
    mockUser = null
    await renderProvider()

    await advance(5 * NOTIFICATION_POLL_MS)
    expect(summaryMock).not.toHaveBeenCalled()
    expect(screen.getByTestId('bell-count')).toHaveTextContent('off')
  })

  test('fuera del provider devuelve un valor inerte', () => {
    render(<Probe name="solo" />)
    expect(screen.getByTestId('solo-count')).toHaveTextContent('off')
  })
})
