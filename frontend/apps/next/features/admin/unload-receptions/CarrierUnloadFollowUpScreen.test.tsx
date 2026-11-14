import { render, screen, waitFor, within } from '@testing-library/react'
import { beforeEach, describe, expect, test, vi } from 'vitest'
import { CarrierUnloadFollowUpScreen } from './CarrierUnloadFollowUpScreen'
import { plantReception } from './receptionTestFixtures'

const pendingMock = vi.fn()
const receptionsMock = vi.fn()

vi.mock('app/features/admin/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/api')>()
  return {
    ...actual,
    fetchPendingUnloadGroups: (...args: unknown[]) => pendingMock(...args),
    fetchUnloadReceptions: (...args: unknown[]) => receptionsMock(...args),
  }
})

const requireAuthMock = vi.fn()
vi.mock('app/provider/auth', () => ({
  useRequireAuth: (...args: unknown[]) => {
    requireAuthMock(...args)
    return { isAuthorized: true, user: { id: 1, is_platform_staff: false, permissions: ['transport_schedules.read'] }, isLoading: false }
  },
}))

const meta = { current_page: 1, last_page: 1, per_page: 50, total: 1 }

describe('CarrierUnloadFollowUpScreen (spec 015, T035)', () => {
  beforeEach(() => {
    pendingMock.mockReset()
    receptionsMock.mockReset()
    pendingMock.mockResolvedValue({
      data: [
        {
          group_id: 12,
          reception_id: 5,
          route: { id: 9, route_code: 'REC-2026-0007' },
          stop_id: 31,
          plant: { id: 27, name: 'Planta Mosquera P1' },
          treatment: { id: 3, name: 'Incineración' },
          gestor: { id: 7, name: 'Veolia' },
          remaining_kg: '40.000',
          partial_reason: 'Tambor con fuga',
          closed_at: '2026-11-14T16:00:00Z',
        },
      ],
      meta,
    })
    receptionsMock.mockResolvedValue({
      data: [
        plantReception({
          id: 6,
          status: 'CLOSED',
          mode: 'EXTERNAL',
          requires_conciliation: true,
          received_weight_declared_by: 'CARRIER',
          route: { id: 10, route_code: 'REC-2026-0008', carrier_name: 'Transportes Andes', vehicle_plate: 'ABC123', driver_name: 'Juan' },
          stop_id: 44,
          groups: [
            {
              ...plantReception().groups[0]!,
              received_weight_kg: '330.000',
              discrepancy_kg: '-10.000',
              discrepancy_percentage: '-2.94',
              tolerance_percent: '2.00',
              requires_conciliation: true,
            },
          ],
        }),
      ],
      meta,
    })
  })

  test('lista los pendientes de descargue y lo pendiente de conciliación del transportador', async () => {
    render(<CarrierUnloadFollowUpScreen />)
    expect(requireAuthMock).toHaveBeenCalledWith('transport_schedules.read')
    await waitFor(() => expect(receptionsMock).toHaveBeenCalledWith({ side: 'carrier', requiresConciliation: true, perPage: 50 }))

    const pending = await screen.findByRole('region', { name: 'Pendientes de descargue' })
    expect(within(pending).getByRole('link', { name: 'REC-2026-0007' })).toHaveAttribute('href', '/admin/collection-routes/9')
    expect(within(pending).getByText('Incineración · Veolia')).toBeInTheDocument()
    expect(within(pending).getByText('40 kg')).toBeInTheDocument()
    expect(within(pending).getByText('Tambor con fuga')).toBeInTheDocument()

    const conciliation = screen.getByRole('region', { name: 'Pendientes de conciliación' })
    expect(within(conciliation).getByRole('link', { name: 'REC-2026-0008' })).toHaveAttribute('href', '/admin/collection-routes/10')
    expect(within(conciliation).getByText(/−10 kg \(−2,94 %\)/)).toBeInTheDocument()
    expect(within(conciliation).getByText('Declarado por el transportador')).toBeInTheDocument()
    expect(within(conciliation).getByText('Gestor externo')).toBeInTheDocument()
  })

  test('vacíos', async () => {
    pendingMock.mockResolvedValue({ data: [], meta: { ...meta, total: 0 } })
    receptionsMock.mockResolvedValue({ data: [], meta: { ...meta, total: 0 } })
    render(<CarrierUnloadFollowUpScreen />)
    expect(await screen.findByText('No hay remanentes pendientes de descargue.')).toBeInTheDocument()
    expect(await screen.findByText('No hay descargues pendientes de conciliación.')).toBeInTheDocument()
  })
})
