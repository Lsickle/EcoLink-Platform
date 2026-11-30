import { fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { beforeEach, describe, expect, test, vi } from 'vitest'
import { UnloadReceptionsListScreen } from './UnloadReceptionsListScreen'
import { plantReception } from './receptionTestFixtures'

const fetchReceptionsMock = vi.fn()

vi.mock('app/features/admin/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/api')>()
  return { ...actual, fetchUnloadReceptions: (...args: unknown[]) => fetchReceptionsMock(...args) }
})

const requireAuthMock = vi.fn()
vi.mock('app/provider/auth', () => ({
  useRequireAuth: (...args: unknown[]) => {
    requireAuthMock(...args)
    return { isAuthorized: true, user: { id: 1, is_platform_staff: false, permissions: ['unload_receptions.weigh'] }, isLoading: false }
  },
}))

const meta = { current_page: 1, last_page: 1, per_page: 15, total: 1 }

describe('UnloadReceptionsListScreen (spec 015, T032)', () => {
  beforeEach(() => {
    fetchReceptionsMock.mockReset()
    fetchReceptionsMock.mockResolvedValue({ data: [plantReception({ requires_conciliation: true })], meta })
  })

  test('lista las recepciones por pesar de la planta, con enlace y conciliación', async () => {
    render(<UnloadReceptionsListScreen />)
    // Spec 029: basta la lectura del lado de planta o registrar el peso.
    expect(requireAuthMock).toHaveBeenCalledWith(['unload_receptions.read', 'unload_receptions.weigh'])
    await waitFor(() => expect(fetchReceptionsMock).toHaveBeenCalledWith({ side: 'plant', status: 'DECLARED', requiresConciliation: undefined, page: 1, perPage: 15 }))
    const link = await screen.findByRole('link', { name: 'REC-2026-0007' })
    expect(link).toHaveAttribute('href', '/admin/unload-receptions/5')
    const row = link.closest('tr')!
    expect(within(row).getByText('Planta Mosquera P1')).toBeInTheDocument()
    expect(within(row).getByText(/ABC123/)).toBeInTheDocument()
    expect(within(row).getByText('340 kg')).toBeInTheDocument()
    expect(within(row).getByText('Pendiente de conciliación')).toBeInTheDocument()
  })

  // T038b (M2): una recepción por pesar nunca está en conciliación; al marcar
  // el filtro, el estado pasa a "Todas".
  test('filtra por conciliación pendiente y el estado pasa a "Todas"', async () => {
    render(<UnloadReceptionsListScreen />)
    await screen.findByRole('link', { name: 'REC-2026-0007' })
    fireEvent.click(screen.getByRole('checkbox', { name: 'Solo pendientes de conciliación' }))
    await waitFor(() =>
      expect(fetchReceptionsMock).toHaveBeenLastCalledWith({ side: 'plant', status: undefined, requiresConciliation: true, page: 1, perPage: 15 })
    )
    expect(fetchReceptionsMock).not.toHaveBeenCalledWith(expect.objectContaining({ status: 'DECLARED', requiresConciliation: true }))
    expect(screen.getByRole('combobox', { name: 'Estado' })).toHaveTextContent('Todas')
  })

  test('sin resultados muestra el vacío', async () => {
    fetchReceptionsMock.mockResolvedValue({ data: [], meta: { ...meta, total: 0 } })
    render(<UnloadReceptionsListScreen />)
    expect(await screen.findByText('No hay recepciones con este filtro.')).toBeInTheDocument()
  })

  // Spec 017 (T025, research R5): `?status=` desde la tarjeta "Recepciones por
  // registrar" de Inicio (DECLARED, el mismo valor por defecto).
  describe('estado desde la URL (spec 017 T025)', () => {
    test('abre con el estado de la URL', async () => {
      render(<UnloadReceptionsListScreen initialStatus="WEIGHED" />)

      await waitFor(() => expect(fetchReceptionsMock).toHaveBeenCalledTimes(1))
      expect(fetchReceptionsMock).toHaveBeenCalledWith(expect.objectContaining({ side: 'plant', status: 'WEIGHED', page: 1 }))
      expect(screen.getByRole('combobox', { name: 'Estado' })).toHaveTextContent('Pesadas, por firmar')
    })

    test('DECLARED explícito es lo mismo que el valor por defecto', async () => {
      render(<UnloadReceptionsListScreen initialStatus="DECLARED" />)

      await waitFor(() => expect(fetchReceptionsMock).toHaveBeenCalledWith(expect.objectContaining({ status: 'DECLARED' })))
    })
  })
})
