import { fireEvent, render, screen, within } from '@testing-library/react'
import { afterEach, describe, expect, test, vi } from 'vitest'
import { PreapprovedPicker } from './PreapprovedPicker'

const fetchWastePreapprovedCatalogMock = vi.fn()

vi.mock('app/features/admin/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/api')>()
  return {
    ...actual,
    fetchWastePreapprovedCatalog: (...args: unknown[]) => fetchWastePreapprovedCatalogMock(...args),
  }
})

function catalogItem(overrides: Partial<{ id: number; name: string; hasSds: boolean; gestor: string }> = {}) {
  const id = overrides.id ?? 10
  return {
    treatment_approval_id: id,
    preapproved_waste: {
      id: 30 + id,
      name: overrides.name ?? 'Aceite usado',
      description: null,
      waste_streams: [
        { id: 119, code: 'Y9', tipo: 'Y' },
        { id: 200, code: 'A4060', tipo: 'A' },
      ],
      un_codes: [{ id: 5, code: 'UN1203' }],
      hazard_characteristics: [{ id: 2, code: 'INF', name: 'Inflamable' }],
      has_sds: overrides.hasSds ?? true,
    },
    organization: { id: 2, legal_name: overrides.gestor ?? 'EcoGestor SAS' },
    branch_treatment: { id: 10, treatment: { id: 4, name: 'Incineración' }, branch: { id: 3, name: 'Planta Norte' } },
  }
}

function page(data: unknown[], overrides: Partial<{ current_page: number; last_page: number; total: number }> = {}) {
  return { data, current_page: 1, last_page: 1, total: data.length, per_page: 10, ...overrides }
}

// Spec 004, T026 (FR-006): catálogo de la tarjeta "Residuo Preaprobado".
describe('PreapprovedPicker', () => {
  afterEach(() => {
    vi.clearAllMocks()
  })

  test('muestra un estado de carga mientras consulta el catálogo del residuo', async () => {
    fetchWastePreapprovedCatalogMock.mockReturnValue(new Promise(() => {}))
    render(<PreapprovedPicker wasteId={77} onSelect={vi.fn()} />)

    expect(screen.getByText('Cargando residuos preaprobados…')).toBeInTheDocument()
    expect(fetchWastePreapprovedCatalogMock).toHaveBeenCalledWith(77, expect.objectContaining({ page: 1 }))
  })

  test('muestra nombre, Gestor, corrientes Y/A, códigos UN, tratamiento con su sede y si trae ficha de seguridad', async () => {
    fetchWastePreapprovedCatalogMock.mockResolvedValue(
      page([catalogItem(), catalogItem({ id: 11, name: 'Lodos', hasSds: false, gestor: 'Otro Gestor SAS' })])
    )
    render(<PreapprovedPicker wasteId={77} onSelect={vi.fn()} />)

    const first = (await screen.findByText('Aceite usado')).closest('li') as HTMLElement
    expect(within(first).getByText('EcoGestor SAS')).toBeInTheDocument()
    expect(within(first).getByText('Y9')).toBeInTheDocument()
    expect(within(first).getByText('A4060')).toBeInTheDocument()
    expect(within(first).getByText('UN1203')).toBeInTheDocument()
    expect(within(first).getByText('Incineración · Planta Norte')).toBeInTheDocument()
    expect(within(first).getByText('Incluye ficha de seguridad (SDS)')).toBeInTheDocument()

    const second = screen.getByText('Lodos').closest('li') as HTMLElement
    expect(within(second).getByText('Otro Gestor SAS')).toBeInTheDocument()
    expect(within(second).getByText('Sin ficha de seguridad')).toBeInTheDocument()
  })

  // Spec 006, US8: Gestor alcanzado solo vía Subgestor. El backend enmascara:
  // `organization` = el Subgestor y `branch_treatment.branch` = null.
  test('con la sede enmascarada muestra solo el tratamiento y el Subgestor como organización', async () => {
    const masked = catalogItem({ gestor: 'LogVerde SAS' })
    fetchWastePreapprovedCatalogMock.mockResolvedValue(
      page([{ ...masked, branch_treatment: { ...masked.branch_treatment, branch: null } }])
    )
    render(<PreapprovedPicker wasteId={77} onSelect={vi.fn()} />)

    const item = (await screen.findByText('Aceite usado')).closest('li') as HTMLElement
    expect(within(item).getByText('LogVerde SAS')).toBeInTheDocument()
    expect(within(item).getByText('Incineración')).toBeInTheDocument()
    expect(item).not.toHaveTextContent(/null|undefined|Planta Norte|Incineración ·/)
  })

  test('al elegir un preaprobado entrega la fila completa al asistente', async () => {
    const onSelect = vi.fn()
    fetchWastePreapprovedCatalogMock.mockResolvedValue(page([catalogItem()]))
    render(<PreapprovedPicker wasteId={77} onSelect={onSelect} />)

    fireEvent.click(await screen.findByRole('button', { name: 'Usar Aceite usado' }))
    expect(onSelect).toHaveBeenCalledWith(expect.objectContaining({ treatment_approval_id: 10 }))
  })

  test('marca el preaprobado ya elegido y deshabilita la acción mientras se aplica', async () => {
    fetchWastePreapprovedCatalogMock.mockResolvedValue(page([catalogItem(), catalogItem({ id: 11, name: 'Lodos' })]))
    const { rerender } = render(<PreapprovedPicker wasteId={77} onSelect={vi.fn()} selectedApprovalId={10} />)

    const chosen = (await screen.findByText('Aceite usado')).closest('li') as HTMLElement
    expect(within(chosen).getByText('Elegido')).toBeInTheDocument()
    expect(within(chosen).queryByRole('button', { name: 'Usar Aceite usado' })).not.toBeInTheDocument()

    rerender(<PreapprovedPicker wasteId={77} onSelect={vi.fn()} selectedApprovalId={10} isApplying />)
    expect(screen.getByRole('button', { name: 'Usar Lodos' })).toBeDisabled()
  })

  test('sin preaprobados visibles muestra el estado vacío', async () => {
    fetchWastePreapprovedCatalogMock.mockResolvedValue(page([]))
    render(<PreapprovedPicker wasteId={77} onSelect={vi.fn()} />)

    expect(await screen.findByText('No hay residuos preaprobados de tus Gestores.')).toBeInTheDocument()
  })

  test('busca por nombre con debounce y vuelve a la primera página', async () => {
    fetchWastePreapprovedCatalogMock.mockResolvedValue(page([catalogItem()]))
    render(<PreapprovedPicker wasteId={77} onSelect={vi.fn()} />)
    await screen.findByText('Aceite usado')

    fireEvent.change(screen.getByLabelText('Buscar residuos preaprobados por nombre'), { target: { value: 'lodo' } })
    // Debounce: no consulta en cada tecla.
    expect(fetchWastePreapprovedCatalogMock).toHaveBeenCalledTimes(1)

    await vi.waitFor(() => {
      expect(fetchWastePreapprovedCatalogMock).toHaveBeenLastCalledWith(77, expect.objectContaining({ search: 'lodo', page: 1 }))
    })
  })

  test('con una búsqueda sin resultados lo dice sin culpar a la relación comercial', async () => {
    fetchWastePreapprovedCatalogMock.mockResolvedValueOnce(page([catalogItem()])).mockResolvedValue(page([]))
    render(<PreapprovedPicker wasteId={77} onSelect={vi.fn()} />)
    await screen.findByText('Aceite usado')

    fireEvent.change(screen.getByLabelText('Buscar residuos preaprobados por nombre'), { target: { value: 'zzz' } })
    expect(await screen.findByText('Ningún residuo preaprobado coincide con «zzz».')).toBeInTheDocument()
  })

  test('pagina el catálogo', async () => {
    fetchWastePreapprovedCatalogMock.mockResolvedValue(page([catalogItem()], { last_page: 2, total: 11 }))
    render(<PreapprovedPicker wasteId={77} onSelect={vi.fn()} />)
    await screen.findByText('Aceite usado')

    expect(screen.getByText('Página 1 de 2')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Página anterior' })).toBeDisabled()
    fireEvent.click(screen.getByRole('button', { name: 'Página siguiente' }))

    await vi.waitFor(() => {
      expect(fetchWastePreapprovedCatalogMock).toHaveBeenLastCalledWith(77, expect.objectContaining({ page: 2 }))
    })
  })

  test('muestra el error del servidor', async () => {
    fetchWastePreapprovedCatalogMock.mockRejectedValue(new Error('Solo se puede usar un residuo preaprobado en Borrador.'))
    render(<PreapprovedPicker wasteId={77} onSelect={vi.fn()} />)

    expect(await screen.findByRole('alert')).toHaveTextContent('Solo se puede usar un residuo preaprobado en Borrador.')
  })
})
