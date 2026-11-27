import { act, fireEvent, render, screen, within } from '@testing-library/react'
import { beforeEach, describe, expect, test, vi } from 'vitest'
import { NotFoundError } from 'app/lib/api-client'
import { NotificationsPanel } from './NotificationsPanel'
import { inboxNotification } from './notificationTestFixtures'

const updateMock = vi.fn()
const markAllMock = vi.fn()
vi.mock('app/features/notifications/notificationsApi', () => ({
  updateNotification: (...args: unknown[]) => updateMock(...args),
  markAllNotificationsRead: (...args: unknown[]) => markAllMock(...args),
}))

const pushMock = vi.fn()
vi.mock('next/navigation', () => ({ useRouter: () => ({ push: pushMock, replace: vi.fn() }) }))

const refreshMock = vi.fn()
vi.mock('./useNotificationSummary', () => ({
  useNotificationSummary: () => ({ enabled: true, refresh: refreshMock, unreadCount: 0, latest: [], summary: null }),
}))

const UNREAD = inboxNotification({ uuid: 'u-1', title: 'Solicitud enviada', body: 'SOL-2026-0007 de Generador Andes', category: 'service_requests', href: '/admin/evaluation-requests/7' })
const READ = inboxNotification({ uuid: 'u-2', title: 'Certificado disponible', read_at: new Date().toISOString(), href: '/admin/certificates/abc' })

async function click(element: HTMLElement) {
  await act(async () => {
    fireEvent.click(element)
  })
}

// Spec 022 (T015, US1 escenarios 2–6, FR-009, FR-012).
describe('NotificationsPanel', () => {
  beforeEach(() => {
    updateMock.mockReset().mockResolvedValue({ ...UNREAD, read_at: new Date().toISOString() })
    markAllMock.mockReset().mockResolvedValue({ updated: 1 })
    pushMock.mockReset()
    refreshMock.mockReset().mockResolvedValue(undefined)
  })

  test('lista título, cuerpo, módulo y tiempo relativo; las no leídas destacadas', () => {
    render(<NotificationsPanel notifications={[UNREAD, READ]} unreadCount={1} />)

    const items = screen.getAllByRole('listitem')
    expect(items).toHaveLength(2)
    const first = within(items[0]!)
    expect(first.getByText('Solicitud enviada')).toBeInTheDocument()
    expect(first.getByText('SOL-2026-0007 de Generador Andes')).toBeInTheDocument()
    expect(first.getByText('Solicitudes de servicio')).toBeInTheDocument()
    expect(first.getByText('hace 5 minutos')).toBeInTheDocument()
    expect(first.getByText('Sin leer')).toBeInTheDocument()
    expect(items[0]).toHaveAttribute('data-unread', 'true')

    expect(items[1]).toHaveAttribute('data-unread', 'false')
    expect(within(items[1]!).queryByText('Sin leer')).toBeNull()
    expect(within(items[1]!).getByText('Certificados')).toBeInTheDocument()
  })

  test('clic en una no leída: la marca leída, refresca el contador y navega a su href', async () => {
    const onNavigate = vi.fn()
    render(<NotificationsPanel notifications={[UNREAD]} unreadCount={1} onNavigate={onNavigate} />)

    await click(screen.getByRole('button', { name: /Solicitud enviada/ }))

    expect(updateMock).toHaveBeenCalledWith('u-1', { read: true })
    expect(refreshMock).toHaveBeenCalled()
    expect(pushMock).toHaveBeenCalledWith('/admin/evaluation-requests/7')
    expect(onNavigate).toHaveBeenCalled()
  })

  test('clic en una ya leída navega sin volver a marcarla', async () => {
    render(<NotificationsPanel notifications={[READ]} unreadCount={0} />)

    await click(screen.getByRole('button', { name: /Certificado disponible/ }))

    expect(updateMock).not.toHaveBeenCalled()
    expect(pushMock).toHaveBeenCalledWith('/admin/certificates/abc')
  })

  test('un href externo o "//" no se navega (solo rutas relativas)', async () => {
    const external = inboxNotification({ uuid: 'u-3', title: 'Aviso raro', href: '//evil.example/x' })
    render(<NotificationsPanel notifications={[external]} unreadCount={1} />)

    await click(screen.getByRole('button', { name: /Aviso raro/ }))

    expect(updateMock).toHaveBeenCalledWith('u-3', { read: true })
    expect(pushMock).not.toHaveBeenCalled()
  })

  test('si ya no está disponible (404) lo indica sin navegar (US1 escenario 6)', async () => {
    updateMock.mockRejectedValue(new NotFoundError('No encontrado.'))
    render(<NotificationsPanel notifications={[UNREAD]} unreadCount={1} />)

    await click(screen.getByRole('button', { name: /Solicitud enviada/ }))

    expect(screen.getByRole('alert')).toHaveTextContent('Esta notificación ya no está disponible.')
    expect(pushMock).not.toHaveBeenCalled()
    expect(refreshMock).toHaveBeenCalled()
  })

  test('"Marcar todas como leídas" llama a read-all y refresca (US1 escenario 4)', async () => {
    render(<NotificationsPanel notifications={[UNREAD, READ]} unreadCount={1} />)

    await click(screen.getByRole('button', { name: 'Marcar todas como leídas' }))

    expect(markAllMock).toHaveBeenCalledTimes(1)
    expect(refreshMock).toHaveBeenCalled()
  })

  test('"Ver todas" lleva a /admin/notifications', async () => {
    const onNavigate = vi.fn()
    render(<NotificationsPanel notifications={[UNREAD]} unreadCount={1} onNavigate={onNavigate} />)

    const link = screen.getByRole('link', { name: 'Ver todas' })
    expect(link).toHaveAttribute('href', '/admin/notifications')
    await click(link)
    expect(onNavigate).toHaveBeenCalled()
  })

  test('sin notificaciones muestra el estado vacío (US1 escenario 5)', () => {
    render(<NotificationsPanel notifications={[]} unreadCount={0} />)

    expect(screen.getByText('No tienes notificaciones')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Marcar todas como leídas' })).toBeDisabled()
    expect(screen.getByRole('link', { name: 'Ver todas' })).toBeInTheDocument()
  })
  // Spec 023 (T012, FR-007, contracts §8): la notificación de prueba del administrador.
  test('spec 023 FR-007 una notificación de prueba lleva la etiqueta "Prueba"; las demás no', () => {
    const TEST = inboxNotification({ uuid: 'u-3', title: 'Texto en prueba', is_test: true, href: null })
    render(<NotificationsPanel notifications={[TEST, READ]} unreadCount={1} />)

    const items = screen.getAllByRole('listitem')
    expect(within(items[0]!).getByText('Prueba')).toBeInTheDocument()
    expect(within(items[1]!).queryByText('Prueba')).toBeNull()
  })
})
