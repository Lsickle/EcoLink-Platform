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
    expect(requireAuthMock).toHaveBeenCalledWith('unload_receptions.weigh')
    await waitFor(() => expect(fetchReceptionsMock).toHaveBeenCalledWith({ side: 'plant', status: 'DECLARED', requiresConciliation: undefined, page: 1, perPage: 15 }))
    const link = await screen.findByRole('link', { name: 'REC-2026-0007' })
    expect(link).toHaveAttribute('href', '/admin/unload-receptions/5')
    const row = link.closest('tr')!
    expect(within(row).getByText('Planta Mosquera P1')).toBeInTheDocument()
    expect(within(row).getByText(/ABC123/)).toBeInTheDocument()
    expect(within(row).getByText('340 kg')).toBeInTheDocument()
    expect(within(row).getByText('Pendiente de conciliación')).toBeInTheDocument()
  })

  test('filtra por conciliación pendiente', async () => {
    render(<UnloadReceptionsListScreen />)
    await screen.findByRole('link', { name: 'REC-2026-0007' })
    fireEvent.click(screen.getByRole('checkbox', { name: 'Solo pendientes de conciliación' }))
    await waitFor(() =>
      expect(fetchReceptionsMock).toHaveBeenLastCalledWith({ side: 'plant', status: 'DECLARED', requiresConciliation: true, page: 1, perPage: 15 })
    )
  })

  test('sin resultados muestra el vacío', async () => {
    fetchReceptionsMock.mockResolvedValue({ data: [], meta: { ...meta, total: 0 } })
    render(<UnloadReceptionsListScreen />)
    expect(await screen.findByText('No hay recepciones con este filtro.')).toBeInTheDocument()
  })
})
