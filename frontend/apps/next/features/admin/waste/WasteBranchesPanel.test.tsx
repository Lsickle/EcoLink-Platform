import { fireEvent, render, screen, within } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { WasteBranchesLegend, WasteBranchesPanel } from './WasteBranchesPanel'

const fetchWasteBranchesMock = vi.fn()
const excludeBranchWasteMock = vi.fn()
const includeBranchWasteMock = vi.fn()

vi.mock('app/features/admin/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/api')>()
  return {
    ...actual,
    fetchWasteBranches: (...args: unknown[]) => fetchWasteBranchesMock(...args),
    excludeBranchWaste: (...args: unknown[]) => excludeBranchWasteMock(...args),
    includeBranchWaste: (...args: unknown[]) => includeBranchWasteMock(...args),
  }
})

function wasteBranch(overrides: Partial<Record<string, unknown>> = {}) {
  return {
    id: 1,
    name: 'Sede Bogotá',
    code: 'IMMETAL_BOGOTA',
    is_active: true,
    is_primary: true,
    is_excluded: false,
    excluded_at: null,
    excluded_by: null,
    ...overrides,
  }
}

function response(data: unknown[], canManage = true) {
  return { data, can_manage: canManage }
}

// Spec 005, US6 (FR-023, FR-024, FR-025): pestaña Sucursales del detalle del
// residuo, el espejo de la pestaña Residuos del detalle de la sede.
describe('WasteBranchesPanel', () => {
  beforeEach(() => {
    excludeBranchWasteMock.mockResolvedValue({ is_excluded: true })
    includeBranchWasteMock.mockResolvedValue({ is_excluded: false })
  })

  afterEach(() => {
    vi.clearAllMocks()
  })

  test('lista las sucursales con nombre, código, Inactiva y el estado Aplica/Excluido', async () => {
    fetchWasteBranchesMock.mockResolvedValue(
      response([
        wasteBranch(),
        wasteBranch({
          id: 2,
          name: 'Sede Cali',
          code: 'IMMETAL_CALI',
          is_active: false,
          is_primary: false,
          is_excluded: true,
          excluded_at: '2026-11-05T15:00:00Z',
          excluded_by: { id: 3, username: 'admin' },
        }),
      ])
    )
    render(<WasteBranchesPanel wasteId={20} />)

    const bogota = (await screen.findByText('Sede Bogotá')).closest('tr') as HTMLElement
    expect(fetchWasteBranchesMock).toHaveBeenCalledWith(20)
    expect(within(bogota).getByText('IMMETAL_BOGOTA')).toBeInTheDocument()
    expect(within(bogota).getByText('Aplica')).toBeInTheDocument()
    expect(within(bogota).queryByText('Inactiva')).not.toBeInTheDocument()

    const cali = screen.getByText('Sede Cali').closest('tr') as HTMLElement
    expect(within(cali).getByText('Inactiva')).toBeInTheDocument()
    expect(within(cali).getByText('Excluido')).toBeInTheDocument()
    expect(within(cali).getByText(/por admin/)).toBeInTheDocument()
  })

  test('dice que la organización no tiene sucursales en vez de dejar la tabla vacía', async () => {
    fetchWasteBranchesMock.mockResolvedValue(response([]))
    render(<WasteBranchesPanel wasteId={20} />)

    expect(await screen.findByText('La organización no tiene sucursales registradas.')).toBeInTheDocument()
  })

  test('Excluir llama al cliente con la sucursal y el residuo, y vuelve a pedir la lista', async () => {
    fetchWasteBranchesMock.mockResolvedValueOnce(response([wasteBranch()]))
    fetchWasteBranchesMock.mockResolvedValue(
      response([wasteBranch({ is_excluded: true, excluded_by: { id: 3, username: 'admin' } })])
    )
    render(<WasteBranchesPanel wasteId={20} />)

    fireEvent.click(await screen.findByRole('button', { name: 'Excluir el residuo de Sede Bogotá' }))

    expect(excludeBranchWasteMock).toHaveBeenCalledWith(1, 20)
    expect(await screen.findByText('Excluido')).toBeInTheDocument()
    expect(fetchWasteBranchesMock).toHaveBeenCalledTimes(2)
    expect(screen.getByRole('button', { name: 'Incluir el residuo en Sede Bogotá' })).toBeInTheDocument()
  })

  // Pedido del usuario (2026-11-05): la fila sigue en "Guardando…" hasta que
  // llega la lista nueva, para no mostrar un instante el estado anterior con
  // el botón otra vez habilitado.
  test('la fila sigue en Guardando… y deshabilitada hasta que llega la lista nueva', async () => {
    let resolveReload: (value: unknown) => void = () => {}
    fetchWasteBranchesMock.mockResolvedValueOnce(response([wasteBranch()]))
    fetchWasteBranchesMock.mockImplementationOnce(() => new Promise((resolve) => { resolveReload = resolve }))
    render(<WasteBranchesPanel wasteId={20} />)

    fireEvent.click(await screen.findByRole('button', { name: 'Excluir el residuo de Sede Bogotá' }))

    await vi.waitFor(() => expect(fetchWasteBranchesMock).toHaveBeenCalledTimes(2))
    const pending = screen.getByRole('button', { name: 'Excluir el residuo de Sede Bogotá' })
    expect(pending).toHaveTextContent('Guardando…')
    expect(pending).toBeDisabled()

    resolveReload(response([wasteBranch({ is_excluded: true, excluded_by: { id: 3, username: 'admin' } })]))

    expect(await screen.findByText('Excluido')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Incluir el residuo en Sede Bogotá' })).toHaveTextContent('Incluir')
    expect(screen.getByRole('button', { name: 'Incluir el residuo en Sede Bogotá' })).toBeEnabled()
  })

  test('Incluir llama al cliente y vuelve a pedir la lista', async () => {
    fetchWasteBranchesMock.mockResolvedValueOnce(response([wasteBranch({ is_excluded: true })]))
    fetchWasteBranchesMock.mockResolvedValue(response([wasteBranch()]))
    render(<WasteBranchesPanel wasteId={20} />)

    fireEvent.click(await screen.findByRole('button', { name: 'Incluir el residuo en Sede Bogotá' }))

    expect(includeBranchWasteMock).toHaveBeenCalledWith(1, 20)
    expect(await screen.findByText('Aplica')).toBeInTheDocument()
  })

  test('muestra el error del backend si la acción falla', async () => {
    fetchWasteBranchesMock.mockResolvedValue(response([wasteBranch()]))
    excludeBranchWasteMock.mockRejectedValue(new Error('No autorizado.'))
    render(<WasteBranchesPanel wasteId={20} />)

    fireEvent.click(await screen.findByRole('button', { name: 'Excluir el residuo de Sede Bogotá' }))

    expect(await screen.findByText('No autorizado.')).toBeInTheDocument()
    expect(screen.getByText('Aplica')).toBeInTheDocument()
  })

  test('muestra el error si no se puede cargar la lista', async () => {
    fetchWasteBranchesMock.mockRejectedValue(new Error('El residuo no es de Generador.'))
    render(<WasteBranchesPanel wasteId={20} />)

    expect(await screen.findByText('El residuo no es de Generador.')).toBeInTheDocument()
  })

  // FR-023: ver sin poder modificar.
  test('sin can_manage no hay botones Excluir/Incluir', async () => {
    fetchWasteBranchesMock.mockResolvedValue(
      response([wasteBranch(), wasteBranch({ id: 2, name: 'Sede Cali', is_excluded: true })], false)
    )
    render(<WasteBranchesPanel wasteId={20} />)
    await screen.findByText('Sede Bogotá')

    expect(screen.queryByRole('button', { name: /^Excluir / })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /^Incluir / })).not.toBeInTheDocument()
  })

  // FR-025: ícono "?" con la explicación.
  test('tiene el ícono de ayuda con su propio aria-label', async () => {
    fetchWasteBranchesMock.mockResolvedValue(response([wasteBranch()]))
    render(<WasteBranchesPanel wasteId={20} />)
    await screen.findByText('Sede Bogotá')

    expect(screen.getByRole('button', { name: 'Ver cómo se habilita el residuo en las sucursales' })).toHaveTextContent('?')
  })
})

describe('WasteBranchesLegend', () => {
  test('explica que el residuo se habilita en todas las sucursales y que se pueden excluir', () => {
    render(<WasteBranchesLegend />)

    expect(
      screen.getByText(
        /Al declararse, el residuo queda habilitado en todas las sucursales de la organización, incluidas las que se creen después\./
      )
    ).toBeInTheDocument()
    expect(screen.getByText(/Excluya las sucursales donde no se genera/)).toBeInTheDocument()
    expect(screen.getByText(/no se podrá pedir su recolección en una solicitud de servicio/)).toBeInTheDocument()
    expect(screen.getByText(/Puede volver a incluirlas cuando quiera\./)).toBeInTheDocument()
  })
})
