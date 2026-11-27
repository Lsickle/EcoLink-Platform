import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { beforeEach, describe, expect, test, vi } from 'vitest'
import { NotFoundError } from 'app/lib/api-client'
import { TreatmentExecutionsListScreen } from './TreatmentExecutionsListScreen'
import { treatmentExecutionsUrl, treatmentExecutionsUrlState } from './treatmentFormat'
import { FILTER_OPTIONS, GESTOR_OPTIONS, executionRow, page } from './treatmentTestFixtures'

const listMock = vi.fn()
vi.mock('app/features/admin/treatmentExecutionsApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/treatmentExecutionsApi')>()
  return { ...actual, listTreatmentExecutions: (...args: unknown[]) => listMock(...args) }
})

const replaceMock = vi.fn()
vi.mock('next/navigation', () => ({ useRouter: () => ({ push: vi.fn(), replace: replaceMock }) }))

const useRequireAuthMock = vi.fn()
vi.mock('app/provider/auth', () => ({ useRequireAuth: (...args: unknown[]) => useRequireAuthMock(...args) }))

const ROWS = [
  executionRow(),
  executionRow({
    uuid: 'trt-2',
    code: 'TRT-2026-000002',
    status: { code: 'FINALIZED', name: 'Finalizado' },
    gestor_organization_id: 21,
    started_on: '2026-11-20',
    finished_on: '2026-11-22',
    total_kg: '30.000',
    inputs_count: 1,
  }),
]

async function renderScreen(props: Parameters<typeof TreatmentExecutionsListScreen>[0] = {}) {
  render(<TreatmentExecutionsListScreen {...props} />)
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

// Spec 025 (T019, US4 escenario 1, FR-015, contracts §2).
describe('TreatmentExecutionsListScreen', () => {
  beforeEach(() => {
    listMock.mockReset().mockResolvedValue(page(ROWS, { filters: FILTER_OPTIONS }))
    replaceMock.mockReset()
    useRequireAuthMock.mockReset().mockReturnValue({ isAuthorized: true, user: { id: 1 }, isLoading: false })
  })

  test('spec 025 FR-015 tabla con código (enlace), estado, sede, tratamiento, fechas, residuos y total', async () => {
    await renderScreen()
    expect(useRequireAuthMock).toHaveBeenCalledWith('treatments.executions.read')
    const headers = screen.getAllByRole('columnheader').map((header) => header.textContent)
    expect(headers).toEqual(['Código', 'Estado', 'Sede', 'Tratamiento', 'Inicio', 'Fin', 'Residuos', 'Total tratado'])
    expect(screen.getByRole('link', { name: 'TRT-2026-000001' })).toHaveAttribute('href', '/admin/treatments/executions/trt-1')
    const finalized = screen.getByRole('link', { name: 'TRT-2026-000002' }).closest('tr')!
    expect(within(finalized).getByText('Finalizado')).toBeInTheDocument()
    expect(within(finalized).getByText('22/11/2026')).toBeInTheDocument()
    expect(within(finalized).getByText('30 kg')).toBeInTheDocument()
    expect(within(screen.getByRole('link', { name: 'TRT-2026-000001' }).closest('tr')!).getByText('En proceso')).toBeInTheDocument()
  })

  test('spec 025 FR-015 filtros de la URL; los Select cargan sus opciones y filtran', async () => {
    await renderScreen({ initialFilters: { status: 'FINALIZED' }, initialPage: 2 })
    expect(listMock).toHaveBeenCalledWith({ status: 'FINALIZED', page: 2 })

    await chooseOption('Estado', 'Anulado')
    await waitFor(() => expect(listMock).toHaveBeenLastCalledWith({ status: 'CANCELLED', page: 1 }))
    expect(replaceMock).toHaveBeenLastCalledWith('/admin/treatments/executions?status=CANCELLED', { scroll: false })

    await chooseOption('Sede', 'Planta Funza')
    await chooseOption('Tratamiento', 'Coprocesamiento')
    await waitFor(() => expect(listMock).toHaveBeenLastCalledWith({ status: 'CANCELLED', branch_id: 5, treatment_id: 8, page: 1 }))

    fireEvent.change(screen.getByLabelText('Desde'), { target: { value: '2026-11-01' } })
    fireEvent.change(screen.getByLabelText('Hasta'), { target: { value: '2026-11-30' } })
    await waitFor(() => expect(listMock.mock.calls.at(-1)?.[0]).toMatchObject({ from: '2026-11-01', to: '2026-11-30' }))
  })

  // Clarification 10: el staff filtra por gestor y ve la columna.
  test('spec 025 staff: filtro y columna Gestor (de meta.filters.gestors)', async () => {
    useRequireAuthMock.mockReturnValue({ isAuthorized: true, user: { id: 1, is_platform_staff: true }, isLoading: false })
    listMock.mockResolvedValue(page(ROWS, { filters: { ...FILTER_OPTIONS, gestors: GESTOR_OPTIONS } }))
    await renderScreen()
    expect(screen.getAllByRole('columnheader').map((header) => header.textContent)[0]).toBe('Gestor')
    expect(within(screen.getByRole('link', { name: 'TRT-2026-000002' }).closest('tr')!).getByText('Ecoeficiencia')).toBeInTheDocument()
    await chooseOption('Gestor', 'Veolia')
    await waitFor(() => expect(listMock).toHaveBeenLastCalledWith({ gestor_organization_id: 20, page: 1 }))
  })

  test('el gestor no ve el filtro ni la columna Gestor', async () => {
    await renderScreen()
    expect(screen.queryByRole('combobox', { name: 'Gestor' })).not.toBeInTheDocument()
    expect(screen.queryByRole('columnheader', { name: 'Gestor' })).not.toBeInTheDocument()
  })

  test('vacío y 404', async () => {
    listMock.mockResolvedValue(page([], { filters: FILTER_OPTIONS }))
    await renderScreen()
    expect(screen.getByText('Todavía no hay tratamientos registrados.')).toBeInTheDocument()
  })

  test('404 de la API', async () => {
    listMock.mockRejectedValue(new NotFoundError('No'))
    await renderScreen()
    expect(screen.getByRole('alert')).toHaveTextContent('No se encontraron los tratamientos o no tiene acceso a ellos.')
  })
})

describe('filtros de URL de la lista (T019)', () => {
  test('lee y escribe los filtros válidos', () => {
    expect(treatmentExecutionsUrlState({ status: 'FINALIZED', branch_id: '4', from: 'x', to: '2026-11-30' })).toEqual({
      filters: { status: 'FINALIZED', branch_id: 4, to: '2026-11-30' },
      page: 1,
    })
    expect(treatmentExecutionsUrlState({ status: 'OTRO' }).filters).toEqual({})
    expect(treatmentExecutionsUrl({ status: 'IN_PROGRESS', treatment_id: 8 }, 2)).toBe('/admin/treatments/executions?status=IN_PROGRESS&treatment_id=8&page=2')
  })
})
