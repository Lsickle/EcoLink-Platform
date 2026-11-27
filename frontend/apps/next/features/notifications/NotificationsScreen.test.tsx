import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { beforeEach, describe, expect, test, vi } from 'vitest'
import { NotificationsScreen } from './NotificationsScreen'
import { notificationUrlStatus } from './notificationFormat'
import { inboxNotification, notificationPage } from './notificationTestFixtures'

const listMock = vi.fn()
const updateMock = vi.fn()
const markAllMock = vi.fn()
vi.mock('app/features/notifications/notificationsApi', () => ({
  listNotifications: (...args: unknown[]) => listMock(...args),
  updateNotification: (...args: unknown[]) => updateMock(...args),
  markAllNotificationsRead: (...args: unknown[]) => markAllMock(...args),
}))

const pushMock = vi.fn()
const replaceMock = vi.fn()
vi.mock('next/navigation', () => ({ useRouter: () => ({ push: pushMock, replace: replaceMock }) }))

vi.mock('app/provider/auth', () => ({
  useRequireAuth: () => ({ isAuthorized: true, user: { id: 1, permissions: [] }, isLoading: false }),
}))

const refreshMock = vi.fn()
let mockUnread = 2
vi.mock('./useNotificationSummary', () => ({
  useNotificationSummary: () => ({
    enabled: true,
    unreadCount: mockUnread,
    latest: [],
    summary: { unread_count: mockUnread, latest: [] },
    refresh: refreshMock,
  }),
}))

const UNREAD = inboxNotification({ uuid: 'n-1', title: 'Solicitud enviada', category: 'service_requests', href: '/admin/evaluation-requests/7' })
const READ = inboxNotification({ uuid: 'n-2', title: 'Recorrido reasignado', category: 'logistics', read_at: new Date().toISOString(), href: '/admin/collection-routes/3' })
const ARCHIVED = inboxNotification({
  uuid: 'n-3',
  title: 'Certificado disponible',
  read_at: new Date().toISOString(),
  archived_at: new Date().toISOString(),
})

function lastListParams() {
  return listMock.mock.calls.at(-1)?.[0]
}

async function renderScreen(props: Parameters<typeof NotificationsScreen>[0] = {}) {
  render(<NotificationsScreen {...props} />)
  await waitFor(() => expect(listMock).toHaveBeenCalled())
  await act(async () => {})
}

function rowOf(title: string): HTMLElement {
  const row = screen.getByText(title).closest('li')
  if (!row) throw new Error(`Sin fila para ${title}`)
  return row
}

async function click(element: HTMLElement) {
  await act(async () => {
    fireEvent.click(element)
  })
}

// Spec 022 (T019, US3 escenarios 1–4, FR-010, FR-011, FR-012).
describe('NotificationsScreen', () => {
  beforeEach(() => {
    listMock.mockReset().mockResolvedValue(notificationPage([UNREAD, READ]))
    updateMock.mockReset().mockResolvedValue(UNREAD)
    markAllMock.mockReset().mockResolvedValue({ updated: 2 })
    pushMock.mockReset()
    replaceMock.mockReset()
    refreshMock.mockReset().mockResolvedValue(undefined)
    mockUnread = 2
  })

  test('abre en "Activas" con la primera página, de la más reciente a la más antigua', async () => {
    await renderScreen()

    expect(lastListParams()).toEqual({ status: 'active', page: 1 })
    expect(screen.getAllByRole('tab').map((tab) => tab.textContent)).toEqual(['Activas', 'No leídas', 'Archivadas'])
    expect(screen.getByRole('tab', { name: 'Activas' })).toHaveAttribute('aria-selected', 'true')
    const items = within(screen.getByRole('list', { name: 'Notificaciones' })).getAllByRole('listitem')
    expect(items.map((item) => item.querySelector('[data-slot="notification-title"]')?.textContent)).toEqual([
      'Solicitud enviada',
      'Recorrido reasignado',
    ])
    expect(within(rowOf('Solicitud enviada')).getByText('Solicitudes de servicio')).toBeInTheDocument()
    expect(within(rowOf('Solicitud enviada')).getByText('No leída')).toBeInTheDocument()
  })

  test('respeta ?status= de la URL', async () => {
    listMock.mockResolvedValue(notificationPage([ARCHIVED]))
    await renderScreen({ initialStatus: 'archived' })

    expect(lastListParams()).toEqual({ status: 'archived', page: 1 })
    expect(screen.getByRole('tab', { name: 'Archivadas' })).toHaveAttribute('aria-selected', 'true')
  })

  test('cambiar de pestaña actualiza ?status= y vuelve a la página 1', async () => {
    listMock.mockResolvedValue(notificationPage([UNREAD], { last_page: 2 }))
    await renderScreen()
    await click(screen.getByRole('button', { name: 'Siguiente' }))
    expect(lastListParams()).toEqual({ status: 'active', page: 2 })

    await click(screen.getByRole('tab', { name: 'No leídas' }))

    expect(replaceMock).toHaveBeenCalledWith('/admin/notifications?status=unread', { scroll: false })
    await waitFor(() => expect(lastListParams()).toEqual({ status: 'unread', page: 1 }))
  })

  test('filtro de módulo con las categorías de meta, en español', async () => {
    await renderScreen()

    fireEvent.click(screen.getByRole('combobox', { name: 'Módulo' }))
    const listbox = await screen.findByRole('listbox')
    expect(within(listbox).getAllByRole('option').map((option) => option.textContent)).toEqual(['Todos', 'Certificados', 'Logística'])
    const option = within(listbox).getByRole('option', { name: 'Logística' })
    await act(async () => {
      fireEvent.pointerDown(option)
      fireEvent.click(option)
    })
    await waitFor(() => expect(lastListParams()).toEqual({ status: 'active', page: 1, category: 'logistics' }))
  })

  test('filtro de fechas y "Limpiar filtros"', async () => {
    await renderScreen()

    fireEvent.change(screen.getByLabelText('Desde'), { target: { value: '2026-11-01' } })
    fireEvent.change(screen.getByLabelText('Hasta'), { target: { value: '2026-11-20' } })
    await waitFor(() => expect(lastListParams()).toEqual({ status: 'active', page: 1, from: '2026-11-01', to: '2026-11-20' }))

    await click(screen.getByRole('button', { name: 'Limpiar filtros' }))
    await waitFor(() => expect(lastListParams()).toEqual({ status: 'active', page: 1 }))
  })

  test('paginación', async () => {
    listMock.mockResolvedValue(notificationPage([UNREAD], { current_page: 1, last_page: 3, total: 45 }))
    await renderScreen()

    expect(screen.getByText('Página 1 de 3')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Anterior' })).toBeDisabled()
    await click(screen.getByRole('button', { name: 'Siguiente' }))
    expect(lastListParams()).toEqual({ status: 'active', page: 2 })
  })

  test('marcar como leída / no leída recarga la lista y refresca la campana (FR-011, US3 escenario 4)', async () => {
    await renderScreen()
    const callsBefore = listMock.mock.calls.length

    await click(within(rowOf('Solicitud enviada')).getByRole('button', { name: 'Marcar como leída' }))
    expect(updateMock).toHaveBeenCalledWith('n-1', { read: true })
    await waitFor(() => expect(listMock.mock.calls.length).toBe(callsBefore + 1))
    expect(refreshMock).toHaveBeenCalledTimes(1)

    await click(within(rowOf('Recorrido reasignado')).getByRole('button', { name: 'Marcar como no leída' }))
    expect(updateMock).toHaveBeenLastCalledWith('n-2', { read: false })
    expect(refreshMock).toHaveBeenCalledTimes(2)
  })

  test('archivar y desarchivar (US3 escenario 3)', async () => {
    await renderScreen()

    await click(within(rowOf('Solicitud enviada')).getByRole('button', { name: 'Archivar' }))
    expect(updateMock).toHaveBeenCalledWith('n-1', { archived: true })
    expect(refreshMock).toHaveBeenCalled()

    listMock.mockResolvedValue(notificationPage([ARCHIVED]))
    await click(screen.getByRole('tab', { name: 'Archivadas' }))
    await screen.findByText('Certificado disponible')
    expect(within(rowOf('Certificado disponible')).getByText('Archivada')).toBeInTheDocument()

    await click(within(rowOf('Certificado disponible')).getByRole('button', { name: 'Desarchivar' }))
    expect(updateMock).toHaveBeenLastCalledWith('n-3', { archived: false })
  })

  test('en una archivada, "Marcar como no leída" desarchiva y deja no leída (archivada implica leída)', async () => {
    listMock.mockResolvedValue(notificationPage([ARCHIVED]))
    await renderScreen({ initialStatus: 'archived' })
    const row = within(rowOf('Certificado disponible'))

    expect(row.queryByRole('button', { name: 'Marcar como no leída' })).toBeNull()
    await click(row.getByRole('button', { name: 'Desarchivar y marcar como no leída' }))

    expect(updateMock).toHaveBeenCalledWith('n-3', { read: false, archived: false })
    expect(refreshMock).toHaveBeenCalled()
  })

  test('"Marcar todas como leídas" llama a read-all, recarga y refresca', async () => {
    await renderScreen()
    const callsBefore = listMock.mock.calls.length

    await click(screen.getByRole('button', { name: 'Marcar todas como leídas' }))

    expect(markAllMock).toHaveBeenCalledTimes(1)
    await waitFor(() => expect(listMock.mock.calls.length).toBe(callsBefore + 1))
    expect(refreshMock).toHaveBeenCalled()
  })

  test('"Marcar todas como leídas" se deshabilita sin no leídas', async () => {
    mockUnread = 0
    await renderScreen()

    expect(screen.getByRole('button', { name: 'Marcar todas como leídas' })).toBeDisabled()
  })

  test('abrir una notificación la marca leída y navega a su elemento (FR-012)', async () => {
    await renderScreen()

    await click(screen.getByRole('button', { name: 'Solicitud enviada' }))

    expect(updateMock).toHaveBeenCalledWith('n-1', { read: true })
    expect(pushMock).toHaveBeenCalledWith('/admin/evaluation-requests/7')
    expect(refreshMock).toHaveBeenCalled()
  })

  test('una notificación sin enlace no se presenta como clicable', async () => {
    listMock.mockResolvedValue(notificationPage([inboxNotification({ uuid: 'n-9', title: 'Aviso sin enlace', href: null })]))
    await renderScreen()

    expect(screen.queryByRole('button', { name: 'Aviso sin enlace' })).toBeNull()
    expect(screen.getByText('Aviso sin enlace')).toBeInTheDocument()
  })

  test('estado vacío por pestaña y con filtros', async () => {
    listMock.mockResolvedValue(notificationPage([], { categories: ['certificates'] }))
    await renderScreen()
    expect(await screen.findByText('No tienes notificaciones.')).toBeInTheDocument()

    await click(screen.getByRole('tab', { name: 'No leídas' }))
    expect(await screen.findByText('No tienes notificaciones sin leer.')).toBeInTheDocument()

    await click(screen.getByRole('tab', { name: 'Archivadas' }))
    expect(await screen.findByText('No tienes notificaciones archivadas.')).toBeInTheDocument()

    fireEvent.change(screen.getByLabelText('Desde'), { target: { value: '2026-11-01' } })
    expect(await screen.findByText('Ninguna notificación coincide con los filtros.')).toBeInTheDocument()
  })

  test('un error de carga se muestra', async () => {
    listMock.mockRejectedValue(new Error('Error inesperado (500).'))
    render(<NotificationsScreen />)

    expect(await screen.findByRole('alert')).toHaveTextContent('Error inesperado (500).')
  })

  test('?status= desconocido o repetido se normaliza', () => {
    expect(notificationUrlStatus('unread')).toBe('unread')
    expect(notificationUrlStatus(['archived', 'unread'])).toBe('archived')
    expect(notificationUrlStatus('todo')).toBeUndefined()
    expect(notificationUrlStatus(undefined)).toBeUndefined()
  })
  // Spec 023 (T012, FR-007, contracts §8).
  test('spec 023 FR-007 una notificación de prueba lleva la etiqueta "Prueba"', async () => {
    const TEST = inboxNotification({ uuid: 'n-9', title: 'Texto en prueba', is_test: true, href: null })
    listMock.mockResolvedValue(notificationPage([TEST, READ]))
    await renderScreen()

    expect(within(rowOf('Texto en prueba')).getByText('Prueba')).toBeInTheDocument()
    expect(within(rowOf('Recorrido reasignado')).queryByText('Prueba')).toBeNull()
  })
})
