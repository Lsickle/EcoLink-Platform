import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { beforeEach, describe, expect, test, vi } from 'vitest'
import { NotFoundError } from 'app/lib/api-client'
import { NotificationEventsListScreen } from './NotificationEventsListScreen'
import { notificationEventUrlFilters, notificationEventsListUrl } from './notificationEventFormat'
import { eventRow } from './notificationEventTestFixtures'

const listMock = vi.fn()
vi.mock('app/features/admin/notificationEventsApi', () => ({
  listNotificationEvents: (...args: unknown[]) => listMock(...args),
}))

const replaceMock = vi.fn()
vi.mock('next/navigation', () => ({ useRouter: () => ({ push: vi.fn(), replace: replaceMock }) }))

const useRequireAuthMock = vi.fn()
vi.mock('app/provider/auth', () => ({
  useRequireAuth: (...args: unknown[]) => useRequireAuthMock(...args),
}))

const ROWS = [
  eventRow(),
  eventRow({ code: 'service_request.cancelled', name: 'Solicitud cancelada', is_active: false, role_count: 2, roles: [{ id: 2, name: 'Logística' }, { id: 3, name: 'Operaciones' }], updated_by: null, updated_at: null }),
  eventRow({ code: 'certificate.available', name: 'Certificado disponible', category: 'certificates', criticality: 'CRITICAL', permission_code: 'certificates.read' }),
  eventRow({ code: 'collection_route.reassigned', name: 'Recorrido reasignado', category: 'logistics', recipient_mode: 'FIXED', permission_code: null }),
]

function listResult(rows = ROWS, categories = ['service_requests', 'certificates', 'logistics']) {
  return { data: rows, meta: { categories } }
}

async function renderScreen(props: Parameters<typeof NotificationEventsListScreen>[0] = {}) {
  render(<NotificationEventsListScreen {...props} />)
  await waitFor(() => expect(listMock).toHaveBeenCalled())
  await act(async () => {})
}

async function chooseOption(comboboxName: string, optionName: string) {
  fireEvent.click(screen.getByRole('combobox', { name: comboboxName }))
  const listbox = await screen.findByRole('listbox')
  const option = within(listbox).getByRole('option', { name: optionName })
  await act(async () => {
    fireEvent.pointerDown(option)
    fireEvent.click(option)
  })
}

function section(name: string): HTMLElement {
  return screen.getByRole('region', { name: new RegExp(`^${name}`) })
}

// Spec 023 (T021, US5, FR-001, FR-016, FR-017, contracts §1).
describe('NotificationEventsListScreen', () => {
  beforeEach(() => {
    listMock.mockReset().mockResolvedValue(listResult())
    replaceMock.mockReset()
    useRequireAuthMock.mockReset().mockReturnValue({ isAuthorized: true, user: { id: 1, is_platform_staff: true, permissions: [] }, isLoading: false })
  })

  test('spec 023 FR-016 exige notifications.templates.read y ser staff', async () => {
    await renderScreen()
    expect(useRequireAuthMock).toHaveBeenCalledWith('notifications.templates.read', { requirePlatformStaff: true })
  })

  test('avisa que el correo no cambia', async () => {
    await renderScreen()
    expect(screen.getByRole('note')).toHaveTextContent(/los correos no cambian/i)
  })

  test('spec 023 FR-001 agrupa los avisos por módulo, en español, con su conteo', async () => {
    await renderScreen()

    const regions = screen.getAllByRole('region')
    expect(regions.map((region) => within(region).getByRole('heading').textContent)).toEqual(['Solicitudes de servicio', 'Logística', 'Certificados'])
    expect(within(section('Solicitudes de servicio')).getByText('2')).toBeInTheDocument()
    expect(within(section('Solicitudes de servicio')).getAllByRole('row')).toHaveLength(3)
  })

  test('spec 023 FR-001 cada fila muestra estado, criticidad, destinatarios y último cambio; el nombre enlaza al detalle', async () => {
    await renderScreen()

    const services = section('Solicitudes de servicio')
    const first = within(services).getByRole('link', { name: 'Solicitud de servicio enviada' }).closest('tr')!
    expect(within(services).getByRole('link', { name: 'Solicitud de servicio enviada' })).toHaveAttribute(
      'href',
      '/admin/notification-events/service_request.submitted'
    )
    expect(first).toHaveTextContent('Activo')
    expect(first).toHaveTextContent('Normal')
    expect(first).toHaveTextContent('Todos los del permiso')
    expect(first).toHaveTextContent('Ana Admin')

    const second = within(services).getByRole('link', { name: 'Solicitud cancelada' }).closest('tr')!
    expect(second).toHaveTextContent('Inactivo')
    expect(second).toHaveTextContent('Logística, Operaciones')
    expect(second).toHaveTextContent('Sin cambios')

    expect(within(section('Certificados')).getByRole('row', { name: /Certificado disponible/ })).toHaveTextContent('Crítico')
    expect(within(section('Logística')).getByRole('row', { name: /Recorrido reasignado/ })).toHaveTextContent('Fijos')
  })

  test('aplica los filtros iniciales de la URL', async () => {
    await renderScreen({ initialFilters: { category: 'certificates', active: false } })

    expect(listMock).toHaveBeenCalledWith({ category: 'certificates', active: false })
  })

  test('spec 023 FR-001 filtro de módulo con las opciones de meta.categories; actualiza la URL', async () => {
    await renderScreen()

    fireEvent.click(screen.getByRole('combobox', { name: 'Módulo' }))
    const listbox = await screen.findByRole('listbox')
    expect(within(listbox).getAllByRole('option').map((option) => option.textContent)).toEqual(['Todos', 'Solicitudes de servicio', 'Certificados', 'Logística'])
    const option = within(listbox).getByRole('option', { name: 'Certificados' })
    await act(async () => {
      fireEvent.pointerDown(option)
      fireEvent.click(option)
    })

    await waitFor(() => expect(listMock).toHaveBeenLastCalledWith({ category: 'certificates' }))
    expect(replaceMock).toHaveBeenLastCalledWith('/admin/notification-events?category=certificates', { scroll: false })
  })

  test('spec 023 FR-001 filtros de estado y criticidad, y "Limpiar filtros"', async () => {
    await renderScreen()

    await chooseOption('Estado', 'Inactivos')
    await waitFor(() => expect(listMock).toHaveBeenLastCalledWith({ active: false }))
    await chooseOption('Criticidad', 'Crítico')
    await waitFor(() => expect(listMock).toHaveBeenLastCalledWith({ active: false, criticality: 'CRITICAL' }))
    expect(replaceMock).toHaveBeenLastCalledWith('/admin/notification-events?active=0&criticality=CRITICAL', { scroll: false })

    await act(async () => {
      fireEvent.click(screen.getByRole('button', { name: 'Limpiar filtros' }))
    })
    await waitFor(() => expect(listMock).toHaveBeenLastCalledWith({}))
    expect(replaceMock).toHaveBeenLastCalledWith('/admin/notification-events', { scroll: false })
  })

  test('sin resultados con filtros lo dice', async () => {
    listMock.mockResolvedValue(listResult([], []))
    await renderScreen({ initialFilters: { criticality: 'CRITICAL' } })

    expect(screen.getByText('Ningún aviso coincide con los filtros.')).toBeInTheDocument()
  })

  test('un 404 responde como inexistente', async () => {
    listMock.mockRejectedValue(new NotFoundError('No encontrado.'))
    await renderScreen()

    expect(screen.getByRole('alert')).toHaveTextContent('Esta página no existe.')
  })

  test('filtros de la URL: valores desconocidos se ignoran y la URL se arma igual', () => {
    expect(notificationEventUrlFilters({ category: 'certificates', active: '0', criticality: 'CRITICAL' })).toEqual({
      category: 'certificates',
      active: false,
      criticality: 'CRITICAL',
    })
    expect(notificationEventUrlFilters({ category: 'Robert"); --', active: 'x', criticality: 'ALTA' })).toEqual({})
    expect(notificationEventUrlFilters({ active: ['1', '0'] })).toEqual({ active: true })
    expect(notificationEventsListUrl({ category: 'logistics', active: true })).toBe('/admin/notification-events?category=logistics&active=1')
  })
})
