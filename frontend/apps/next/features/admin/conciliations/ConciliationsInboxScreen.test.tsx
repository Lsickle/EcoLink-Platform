import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { beforeEach, describe, expect, test, vi } from 'vitest'
import { ConciliationsInboxScreen } from './ConciliationsInboxScreen'
import { listRow, page, toConciliateRow } from './conciliationTestFixtures'

const listMock = vi.fn()
const filtersMock = vi.fn()
const replaceMock = vi.fn()

vi.mock('app/features/admin/conciliationApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/conciliationApi')>()
  return {
    ...actual,
    listConciliations: (...args: unknown[]) => listMock(...args),
    getConciliationFilters: (...args: unknown[]) => filtersMock(...args),
  }
})

vi.mock('next/navigation', () => ({
  useRouter: () => ({ push: vi.fn(), replace: replaceMock }),
}))

type TestUser = { id: number; tenant_organization_id: number | null; is_platform_staff: boolean; permissions: string[] }
const tenantUser: TestUser = { id: 7, tenant_organization_id: 1, is_platform_staff: false, permissions: ['conciliations.read'] }
let currentUser: TestUser = tenantUser

vi.mock('app/provider/auth', () => ({
  useRequireAuth: () => ({ isAuthorized: true, user: currentUser, isLoading: false }),
}))

async function pick(option: HTMLElement) {
  await act(async () => {
    fireEvent.pointerDown(option)
    fireEvent.click(option)
  })
}

// Spec 019 (T025, US2, FR-020, research R11): bandeja "Conciliación de pesos".
describe('ConciliationsInboxScreen (spec 019, T025)', () => {
  beforeEach(() => {
    currentUser = tenantUser
    listMock.mockReset()
    replaceMock.mockReset()
    filtersMock.mockReset()
    listMock.mockImplementation(({ tab }: { tab: string }) =>
      Promise.resolve(tab === 'to_conciliate' ? page([toConciliateRow()]) : page([listRow()]))
    )
    filtersMock.mockResolvedValue({
      counterpart_organizations: [
        { id: 20, name: 'Veolia' },
        { id: 21, name: 'Ecoplanta' },
      ],
      receiving_branches: [
        { id: 9, name: 'Planta Norte', organization_id: 20 },
        { id: 10, name: 'Planta Sur', organization_id: 21 },
      ],
    })
  })

  test('tenant: cuatro pestañas y, por defecto, "Esperan mi respuesta"', async () => {
    render(<ConciliationsInboxScreen />)
    const tabs = await screen.findAllByRole('tab')
    expect(tabs.map((tab) => tab.textContent?.trim())).toEqual([
      'Por conciliar',
      'Esperan mi respuesta',
      'Esperan a la otra parte',
      'Acordadas',
    ])
    expect(screen.getByRole('tab', { name: 'Esperan mi respuesta' })).toHaveAttribute('aria-selected', 'true')
    await waitFor(() => expect(listMock).toHaveBeenCalledWith(expect.objectContaining({ tab: 'awaiting_me', page: 1 })))
  })

  test('staff: "Por conciliar", "Abiertas" y "Acordadas"; por defecto "Abiertas"', async () => {
    currentUser = { id: 1, tenant_organization_id: null, is_platform_staff: true, permissions: ['conciliations.read'] }
    render(<ConciliationsInboxScreen />)
    const tabs = await screen.findAllByRole('tab')
    expect(tabs.map((tab) => tab.textContent?.trim())).toEqual(['Por conciliar', 'Abiertas', 'Acordadas'])
    expect(screen.getByRole('tab', { name: 'Abiertas' })).toHaveAttribute('aria-selected', 'true')
    await waitFor(() => expect(listMock).toHaveBeenCalledWith(expect.objectContaining({ tab: 'open' })))
  })

  test('staff: una pestaña de turno en la URL se ignora (el backend respondería 422)', async () => {
    currentUser = { id: 1, tenant_organization_id: null, is_platform_staff: true, permissions: ['conciliations.read'] }
    render(<ConciliationsInboxScreen initialTab="awaiting_me" />)
    expect(await screen.findByRole('tab', { name: 'Abiertas' })).toHaveAttribute('aria-selected', 'true')
    await waitFor(() => expect(listMock).toHaveBeenCalled())
    for (const [params] of listMock.mock.calls) expect(params.tab).toBe('open')
  })

  test('la pestaña de la URL gana sobre la de por defecto, y cambiar de pestaña actualiza `?tab=`', async () => {
    render(<ConciliationsInboxScreen initialTab="agreed" />)
    expect(await screen.findByRole('tab', { name: 'Acordadas' })).toHaveAttribute('aria-selected', 'true')
    await waitFor(() => expect(listMock).toHaveBeenCalledWith(expect.objectContaining({ tab: 'agreed' })))

    fireEvent.click(screen.getByRole('tab', { name: 'Por conciliar' }))
    await waitFor(() => expect(listMock).toHaveBeenLastCalledWith(expect.objectContaining({ tab: 'to_conciliate', page: 1 })))
    expect(replaceMock).toHaveBeenCalledWith('/admin/conciliations?tab=to_conciliate', { scroll: false })
  })

  test('"Por conciliar": una fila por grupo con el comparativo, enlazada al grupo', async () => {
    render(<ConciliationsInboxScreen initialTab="to_conciliate" />)
    const link = await screen.findByRole('link', { name: 'Incineración · Veolia' })
    expect(link).toHaveAttribute('href', '/admin/conciliations/groups/812')
    const row = link.closest('tr') as HTMLElement
    expect(within(row).getByText('REC-2026-0007')).toBeInTheDocument()
    expect(within(row).getByText('Planta Norte')).toBeInTheDocument()
    // La otra organización: el tenant es la transportadora (id 1).
    expect(within(row).getByText('Veolia')).toBeInTheDocument()
    expect(within(row).getByText('500 kg')).toBeInTheDocument()
    expect(within(row).getByText('470 kg')).toBeInTheDocument()
    expect(within(row).getByText('−30 kg (−6 %)')).toBeInTheDocument()
    expect(within(row).getByText('3 %')).toBeInTheDocument()
  })

  test('las demás pestañas: referencia enlazada al detalle, estado, última propuesta y acordado', async () => {
    listMock.mockResolvedValue(
      page([
        listRow(),
        listRow({
          uuid: 'c-2',
          reference_number: 'CNC-2026-000002',
          status: 'AGREED',
          status_name: 'Acordada',
          awaiting_organization: null,
          agreed_quantity_kg: '485.000',
        }),
      ])
    )
    render(<ConciliationsInboxScreen />)
    const link = await screen.findByRole('link', { name: 'CNC-2026-000001' })
    expect(link).toHaveAttribute('href', '/admin/conciliations/c-1')
    const row = link.closest('tr') as HTMLElement
    expect(within(row).getByText('Abierta')).toBeInTheDocument()
    expect(within(row).getByText('Incineración · Veolia')).toBeInTheDocument()
    expect(within(row).getByText('480 kg')).toBeInTheDocument()
    expect(within(row).getByText(/Transportes Andes/)).toBeInTheDocument()

    const agreedRow = screen.getByRole('link', { name: 'CNC-2026-000002' }).closest('tr') as HTMLElement
    expect(within(agreedRow).getByText('Acordada')).toBeInTheDocument()
    expect(within(agreedRow).getByText('485 kg')).toBeInTheDocument()
  })

  test.each([
    ['to_conciliate', 'No hay grupos fuera de tolerancia por conciliar.'],
    ['awaiting_me', 'Ninguna conciliación espera la respuesta de su organización.'],
    ['awaiting_other', 'Ninguna conciliación espera la respuesta de la otra parte.'],
    ['agreed', 'No hay conciliaciones acordadas.'],
  ] as const)('estado vacío de %s', async (tab, text) => {
    listMock.mockResolvedValue(page([]))
    render(<ConciliationsInboxScreen initialTab={tab} />)
    expect(await screen.findByText(text)).toBeInTheDocument()
  })

  // T025b (contracts §1b): las opciones salen de `GET conciliations/filters`,
  // solo de lo visible para el actor.
  test('filtro de sede: el Select carga las opciones de §1b y filtra', async () => {
    render(<ConciliationsInboxScreen />)
    await screen.findByRole('link', { name: 'CNC-2026-000001' })
    expect(filtersMock).toHaveBeenCalledTimes(1)

    fireEvent.click(screen.getByRole('combobox', { name: 'Sede de descargue' }))
    const options = await screen.findAllByRole('option')
    expect(options.map((option) => option.textContent?.trim())).toEqual(['Todas', 'Planta Norte', 'Planta Sur'])
    await pick(screen.getByRole('option', { name: 'Planta Sur' }))
    await waitFor(() =>
      expect(listMock).toHaveBeenLastCalledWith(expect.objectContaining({ tab: 'awaiting_me', receivingBranchId: 10, page: 1 }))
    )
  })

  test('filtro de la otra organización: el Select carga las opciones de §1b y filtra', async () => {
    render(<ConciliationsInboxScreen />)
    await screen.findByRole('link', { name: 'CNC-2026-000001' })
    fireEvent.click(screen.getByRole('combobox', { name: 'Otra organización' }))
    const options = await screen.findAllByRole('option')
    expect(options.map((option) => option.textContent?.trim())).toEqual(['Todas', 'Veolia', 'Ecoplanta'])
    await pick(screen.getByRole('option', { name: 'Veolia' }))
    await waitFor(() =>
      expect(listMock).toHaveBeenLastCalledWith(expect.objectContaining({ counterpartOrganizationId: 20, page: 1 }))
    )
  })

  test('staff: "Organización" y "Sede de descargue" habilitados desde el inicio, con las mismas opciones', async () => {
    currentUser = { id: 1, tenant_organization_id: null, is_platform_staff: true, permissions: ['conciliations.read'] }
    render(<ConciliationsInboxScreen />)
    await screen.findByRole('link', { name: 'CNC-2026-000001' })
    expect(screen.getByRole('combobox', { name: 'Sede de descargue' })).not.toBeDisabled()
    fireEvent.click(screen.getByRole('combobox', { name: 'Organización' }))
    const options = await screen.findAllByRole('option')
    expect(options.map((option) => option.textContent?.trim())).toEqual(['Todas', 'Veolia', 'Ecoplanta'])
  })

  test('si las opciones no cargan, los filtros quedan en "Todas" y la bandeja sigue', async () => {
    filtersMock.mockRejectedValue(new Error('boom'))
    render(<ConciliationsInboxScreen />)
    expect(await screen.findByRole('link', { name: 'CNC-2026-000001' })).toBeInTheDocument()
    fireEvent.click(screen.getByRole('combobox', { name: 'Sede de descargue' }))
    const options = await screen.findAllByRole('option')
    expect(options.map((option) => option.textContent?.trim())).toEqual(['Todas'])
  })

  test('rango de fechas de pesaje y limpiar filtros', async () => {
    render(<ConciliationsInboxScreen />)
    await screen.findByRole('link', { name: 'CNC-2026-000001' })
    listMock.mockResolvedValue(page([]))
    fireEvent.change(screen.getByLabelText('Pesado desde'), { target: { value: '2026-11-01' } })
    fireEvent.change(screen.getByLabelText('Pesado hasta'), { target: { value: '2026-11-15' } })
    await waitFor(() =>
      expect(listMock).toHaveBeenLastCalledWith(expect.objectContaining({ weighedFrom: '2026-11-01', weighedTo: '2026-11-15' }))
    )
    expect(await screen.findByText('Ninguna conciliación espera la respuesta de su organización con estos filtros.')).toBeInTheDocument()
    fireEvent.click(screen.getByRole('button', { name: 'Limpiar filtros' }))
    await waitFor(() =>
      expect(listMock).toHaveBeenLastCalledWith(expect.objectContaining({ weighedFrom: undefined, weighedTo: undefined }))
    )
  })

  test('paginación: hasta 50 por página y botones Anterior/Siguiente', async () => {
    listMock.mockResolvedValue(page([listRow()], { current_page: 1, last_page: 3, total: 60 }))
    render(<ConciliationsInboxScreen />)
    expect(await screen.findByText('Página 1 de 3')).toBeInTheDocument()
    for (const [params] of listMock.mock.calls) expect(params.perPage).toBeLessThanOrEqual(50)
    fireEvent.click(screen.getByRole('button', { name: 'Siguiente' }))
    await waitFor(() => expect(listMock).toHaveBeenLastCalledWith(expect.objectContaining({ page: 2 })))
  })
})
