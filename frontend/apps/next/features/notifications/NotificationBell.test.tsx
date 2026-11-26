import { fireEvent, render, screen } from '@testing-library/react'
import { beforeEach, describe, expect, test, vi } from 'vitest'
import type { InboxNotification } from 'app/features/notifications/notificationsTypes'
import { NotificationBell } from './NotificationBell'
import { inboxNotification } from './notificationTestFixtures'

vi.mock('next/navigation', () => ({ useRouter: () => ({ push: vi.fn(), replace: vi.fn() }) }))
vi.mock('app/features/notifications/notificationsApi', () => ({
  updateNotification: vi.fn(),
  markAllNotificationsRead: vi.fn(),
}))

let mockState: { enabled: boolean; unreadCount: number; latest: InboxNotification[] } = { enabled: true, unreadCount: 0, latest: [] }
const refreshMock = vi.fn()
vi.mock('./useNotificationSummary', () => ({
  useNotificationSummary: () => ({ ...mockState, summary: null, refresh: refreshMock }),
}))

// Spec 022 (T015, US1 escenario 1, FR-009).
describe('NotificationBell', () => {
  beforeEach(() => {
    refreshMock.mockReset()
    mockState = { enabled: true, unreadCount: 0, latest: [] }
  })

  test('sin sesión no se muestra', () => {
    mockState = { enabled: false, unreadCount: 0, latest: [] }
    const { container } = render(<NotificationBell />)
    expect(container).toBeEmptyDOMElement()
  })

  test('con 3 no leídas muestra "3" y el aria-label con el número', () => {
    mockState = { enabled: true, unreadCount: 3, latest: [] }
    render(<NotificationBell />)

    const button = screen.getByRole('button', { name: 'Notificaciones, 3 sin leer' })
    expect(button).toHaveTextContent('3')
  })

  test('desde 10 muestra "9+" pero el aria-label dice el número real', () => {
    mockState = { enabled: true, unreadCount: 12, latest: [] }
    render(<NotificationBell />)

    const button = screen.getByRole('button', { name: 'Notificaciones, 12 sin leer' })
    expect(button).toHaveTextContent('9+')
  })

  test('en 0 el contador se oculta', () => {
    render(<NotificationBell />)

    const button = screen.getByRole('button', { name: 'Notificaciones, ninguna sin leer' })
    expect(button).toHaveTextContent('')
  })

  test('al abrir muestra el panel con las últimas y refresca el contador', async () => {
    mockState = { enabled: true, unreadCount: 1, latest: [inboxNotification({ title: 'Recorrido reasignado', category: 'logistics' })] }
    render(<NotificationBell />)

    fireEvent.click(screen.getByRole('button', { name: 'Notificaciones, 1 sin leer' }))

    const dialog = await screen.findByRole('dialog', { name: 'Notificaciones' })
    expect(dialog).toHaveTextContent('Recorrido reasignado')
    expect(dialog).toHaveTextContent('Logística')
    expect(refreshMock).toHaveBeenCalled()
  })
})
