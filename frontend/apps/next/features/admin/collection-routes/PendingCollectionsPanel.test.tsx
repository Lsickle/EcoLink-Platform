import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { beforeEach, describe, expect, test, vi } from 'vitest'
import { PendingCollectionsPanel } from './PendingCollectionsPanel'

const fetchPendingMock = vi.fn()
const fetchDepartmentsMock = vi.fn()
const fetchMunicipalitiesMock = vi.fn()
const fetchLocalitiesMock = vi.fn()

vi.mock('app/features/admin/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/api')>()
  return {
    ...actual,
    fetchCollectionRoutePendingItems: (...args: unknown[]) => fetchPendingMock(...args),
    fetchDepartments: (...args: unknown[]) => fetchDepartmentsMock(...args),
    fetchMunicipalities: (...args: unknown[]) => fetchMunicipalitiesMock(...args),
    fetchLocalities: (...args: unknown[]) => fetchLocalitiesMock(...args),
  }
})

const facets = {
  departments: [
    { id: 11, name: 'Bogotá D.C.' },
    { id: 25, name: 'Cundinamarca' },
  ],
  municipalities: [
    { id: 1, name: 'Bogotá', department_id: 11 },
    { id: 5, name: 'Mosquera', department_id: 25 },
  ],
  localities: [
    { id: 11, name: 'Suba', municipality_id: 1 },
    { id: 40, name: 'Usaquén', municipality_id: 99 },
  ],
}
const page = (data: unknown[], meta = { current_page: 1, last_page: 1, total: data.length }) => ({ data, meta, facets })
const paginated = (data: unknown[]) => ({ data, current_page: 1, last_page: 1, total: data.length, per_page: 100 })

function request(overrides: Record<string, unknown> = {}) {
  return {
    id: 812,
    request_code: 'SOL-2026-0812',
    flow_type: 'DIRECT',
    is_exclusive_service: false,
    requested_collection_date: '2026-11-12',
    scheduling_status: 'UNSCHEDULED',
    generator: { id: 77, legal_name: 'Clínica Norte' },
    branch: { id: 140, name: 'Sede Calle 80', address: 'Cra 80', municipality: { id: 1, name: 'Bogotá' }, locality: { id: 11, name: 'Suba' } },
    gestor_organization_id: null,
    items: [
      { id: 3001, waste: { id: 9, name: 'Biosanitarios', code: 'A4020' }, estimated_quantity: 120, measurement_unit: { code: 'KG' }, estimated_weight_kg: 120, estimated_volume_m3: null },
      { id: 3002, waste: { id: 10, name: 'Cortopunzantes', code: 'A4030' }, estimated_quantity: 5, measurement_unit: { code: 'KG' }, estimated_weight_kg: 5, estimated_volume_m3: 0.1 },
    ],
    ...overrides,
  }
}

async function chooseOption(comboboxName: string, optionName: string, expectOptions?: string[]) {
  fireEvent.click(screen.getByRole('combobox', { name: comboboxName }))
  const option = await screen.findByRole('option', { name: optionName })
  if (expectOptions) expect(screen.getAllByRole('option').map((o) => o.textContent?.trim())).toEqual(expectOptions)
  await act(async () => {
    fireEvent.pointerDown(option)
    fireEvent.click(option)
  })
}

describe('PendingCollectionsPanel (US2, FR-008, FR-009)', () => {
  beforeEach(() => {
    fetchPendingMock.mockReset()
    fetchPendingMock.mockResolvedValue(page([request(), request({ id: 830, request_code: 'SOL-2026-0830', scheduling_status: 'PARTIAL', generator: { id: 80, legal_name: 'Laboratorio Sur' }, items: [{ id: 3051, waste: { id: 10, name: 'Cortopunzantes', code: 'A4030' }, estimated_quantity: 5, measurement_unit: { code: 'KG' }, estimated_weight_kg: 5, estimated_volume_m3: 0.1 }] })]))
    fetchDepartmentsMock.mockResolvedValue(paginated([{ id: 5, name: 'Bogotá D.C.' }]))
    fetchMunicipalitiesMock.mockResolvedValue(paginated([{ id: 1, name: 'Bogotá' }]))
    fetchLocalitiesMock.mockResolvedValue(paginated([{ id: 11, name: 'Suba' }]))
  })

  test('lista las solicitudes pendientes con Generador, sede, localidad y residuos', async () => {
    render(<PendingCollectionsPanel onAddToNew={vi.fn()} />)

    expect(await screen.findByText('SOL-2026-0812')).toBeInTheDocument()
    expect(screen.getAllByText('Clínica Norte').length).toBeGreaterThan(0)
    expect(screen.getAllByText(/Sede Calle 80/).length).toBeGreaterThan(0)
    expect(screen.getAllByText(/Suba/).length).toBeGreaterThan(0)
    expect(screen.getAllByText(/Biosanitarios/).length).toBeGreaterThan(0)
    expect(screen.getByText('Programada parcialmente')).toBeInTheDocument()
    expect(fetchPendingMock).toHaveBeenCalledWith(expect.objectContaining({ page: 1 }))
  })

  // Hallazgo 2026-11-09: LOGÍSTICA no tiene `geography.read`; las opciones
  // salen de `facets` de la propia respuesta, en cascada.
  test('filtra por departamento, municipio y localidad con las opciones de facets, en cascada', async () => {
    render(<PendingCollectionsPanel onAddToNew={vi.fn()} />)
    await screen.findByText('SOL-2026-0812')

    // Sin departamento elegido, municipio y localidad siguen deshabilitados.
    expect(screen.getByRole('combobox', { name: 'Municipio' })).toHaveAttribute('data-disabled')

    await chooseOption('Departamento', 'Cundinamarca', ['Todos', 'Bogotá D.C.', 'Cundinamarca'])
    await waitFor(() => expect(fetchPendingMock).toHaveBeenLastCalledWith(expect.objectContaining({ departmentId: '25' })))
    await chooseOption('Municipio', 'Mosquera', ['Todos', 'Mosquera'])
    await waitFor(() => expect(fetchPendingMock).toHaveBeenLastCalledWith(expect.objectContaining({ departmentId: '25', municipalityId: '5' })))

    await chooseOption('Departamento', 'Bogotá D.C.')
    await chooseOption('Municipio', 'Bogotá')
    await waitFor(() =>
      expect(fetchPendingMock).toHaveBeenLastCalledWith(expect.objectContaining({ departmentId: '11', municipalityId: '1' }))
    )
    // La localidad de otro municipio (Usaquén) no se ofrece.
    await chooseOption('Localidad', 'Suba', ['Todas', 'Suba'])
    await waitFor(() => expect(fetchPendingMock).toHaveBeenLastCalledWith(expect.objectContaining({ municipalityId: '1', localityId: '11' })))

    expect(fetchDepartmentsMock).not.toHaveBeenCalled()
    expect(fetchMunicipalitiesMock).not.toHaveBeenCalled()
    expect(fetchLocalitiesMock).not.toHaveBeenCalled()
  })

  test('selección en lote: una solicitud completa y un residuo suelto van a un recorrido nuevo', async () => {
    const onAddToNew = vi.fn()
    render(<PendingCollectionsPanel onAddToNew={onAddToNew} />)
    await screen.findByText('SOL-2026-0812')

    const addNew = screen.getByRole('button', { name: 'Agregar a recorrido nuevo' })
    expect(addNew).toBeDisabled()

    fireEvent.click(screen.getByRole('checkbox', { name: 'Seleccionar toda la solicitud SOL-2026-0812' }))
    fireEvent.click(within(screen.getByTestId('pending-request-830')).getByRole('checkbox', { name: /Cortopunzantes/ }))

    expect(screen.getByText('3 residuos seleccionados')).toBeInTheDocument()
    fireEvent.click(addNew)

    expect(onAddToNew).toHaveBeenCalledTimes(1)
    const [requests, itemIds] = onAddToNew.mock.calls[0]!
    expect(requests.map((r: { id: number }) => r.id)).toEqual([812, 830])
    expect(itemIds).toEqual([3001, 3002, 3051])
  })

  test('agrega a un recorrido existente elegido en el selector', async () => {
    const onAddToExisting = vi.fn()
    render(
      <PendingCollectionsPanel
        onAddToNew={vi.fn()}
        onAddToExisting={onAddToExisting}
        existingRoutes={[{ id: 51, label: 'TSX123 · 07:00 · Borrador' }]}
      />
    )
    await screen.findByText('SOL-2026-0812')
    fireEvent.click(screen.getByRole('checkbox', { name: 'Seleccionar toda la solicitud SOL-2026-0812' }))

    await chooseOption('Recorrido existente', 'TSX123 · 07:00 · Borrador')
    fireEvent.click(screen.getByRole('button', { name: 'Agregar a recorrido existente' }))

    expect(onAddToExisting).toHaveBeenCalledWith(51, [expect.objectContaining({ id: 812 })], [3001, 3002])
  })

  test('paginación con Anterior y Siguiente', async () => {
    fetchPendingMock.mockResolvedValue(page([request()], { current_page: 1, last_page: 2, total: 30 }))
    render(<PendingCollectionsPanel onAddToNew={vi.fn()} />)
    await screen.findByText('SOL-2026-0812')

    expect(screen.getByText('Página 1 de 2')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Anterior' })).toBeDisabled()
    fireEvent.click(screen.getByRole('button', { name: 'Siguiente' }))
    await waitFor(() => expect(fetchPendingMock).toHaveBeenLastCalledWith(expect.objectContaining({ page: 2 })))
  })

  test('oculta residuos que ya están en el recorrido en edición', async () => {
    render(<PendingCollectionsPanel onAdd={vi.fn()} excludeItemIds={[3001]} />)
    const card = await screen.findByTestId('pending-request-812')
    expect(within(card).queryByRole('checkbox', { name: /Biosanitarios/ })).not.toBeInTheDocument()
    expect(within(card).getByRole('checkbox', { name: /Cortopunzantes/ })).toBeInTheDocument()
  })
})
