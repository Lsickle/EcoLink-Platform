import { act, fireEvent, render, screen, within } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import type { ManifestLoadRow } from 'app/features/admin/api'
import { RetentionExpiredListScreen } from './RetentionExpiredListScreen'

const fetchExpiredMock = vi.fn()
const pushMock = vi.fn()

vi.mock('app/features/admin/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/api')>()
  return { ...actual, fetchRetentionExpiredManifestLoads: (...args: unknown[]) => fetchExpiredMock(...args) }
})

vi.mock('next/navigation', () => ({ useRouter: () => ({ push: pushMock }) }))

let currentUser = { id: 1, is_platform_staff: true, permissions: ['manifest_loads.read'] }

vi.mock('app/provider/auth', () => ({
  useAuth: () => ({ user: currentUser, isLoading: false, refresh: vi.fn(), logout: vi.fn() }),
  useRequireAuth: () => ({ isAuthorized: true, user: currentUser, isLoading: false }),
}))

function row(overrides: Partial<ManifestLoadRow> = {}): ManifestLoadRow {
  return {
    id: 55,
    manifest_number: 'MAN-2020-000123',
    status: { code: 'SIGNED', name: 'Firmado' },
    transport_schedule: { id: 9, schedule_number: 'PRG-31-ABCDEFGH' },
    generator: { id: 77, legal_name: 'Clínica Norte' },
    branch: { id: 140, name: 'Sede Calle 80' },
    carrier: { id: 31, legal_name: 'Subgestor S' },
    vehicle: { plate_number: 'TSX123' },
    collected_at: '2020-11-12T15:20:00Z',
    signed_at: '2020-11-12T15:25:02Z',
    created_at: '2020-11-12T15:20:00Z',
    retention: { until: '2025-11-12', expired: true },
    is_voided: false,
    replaced_by: null,
    ...overrides,
  }
}

const page = (rows: ManifestLoadRow[]) => ({ data: rows, current_page: 1, last_page: 1, total: rows.length, per_page: 15 })

describe('RetentionExpiredListScreen (T087, FR-022, US6)', () => {
  beforeEach(() => {
    currentUser = { id: 1, is_platform_staff: true, permissions: ['manifest_loads.read'] }
    fetchExpiredMock.mockResolvedValue(page([row(), row({ id: 56, manifest_number: 'MAN-2020-000124', status: { code: 'VOIDED', name: 'Anulado' }, is_voided: true })]))
  })

  afterEach(() => vi.clearAllMocks())

  test('lista los vencidos, incluidos los anulados, con su fecha de conservación y el aviso de que no se borran', async () => {
    render(<RetentionExpiredListScreen />)
    await screen.findByText('MAN-2020-000123')
    expect(screen.getByText('MAN-2020-000124')).toBeInTheDocument()
    expect(screen.getByText('Anulado')).toBeInTheDocument()
    const tableRow = screen.getByText('MAN-2020-000123').closest('tr') as HTMLElement
    expect(within(tableRow).getByText('Subgestor S')).toBeInTheDocument()
    expect(within(tableRow).getByText('Conservación vencida · 12/11/2025')).toBeInTheDocument()
    expect(screen.getByText(/No se borra nada/)).toBeInTheDocument()
    expect(fetchExpiredMock).toHaveBeenCalledWith(expect.objectContaining({ page: 1, perPage: 15 }))
  })

  test('filtra por año de vencimiento (el Select carga sus opciones)', async () => {
    render(<RetentionExpiredListScreen />)
    await screen.findByText('MAN-2020-000123')
    fetchExpiredMock.mockClear()

    fireEvent.click(screen.getByRole('combobox', { name: 'Año de vencimiento' }))
    const listbox = await screen.findByRole('listbox')
    expect(within(listbox).getAllByRole('option').length).toBeGreaterThan(1)
    const option = within(listbox).getByRole('option', { name: '2025' })
    await act(async () => {
      fireEvent.pointerDown(option)
      fireEvent.click(option)
    })
    expect(fetchExpiredMock).toHaveBeenCalledWith(expect.objectContaining({ year: 2025 }))
  })

  test('el número abre el detalle', async () => {
    render(<RetentionExpiredListScreen />)
    fireEvent.click(await screen.findByText('MAN-2020-000123'))
    expect(pushMock).toHaveBeenCalledWith('/admin/manifest-loads/55')
  })

  test('quien no es del personal de EcoLink no consulta nada', async () => {
    currentUser = { id: 2, is_platform_staff: false, permissions: ['manifest_loads.read'] }
    render(<RetentionExpiredListScreen />)
    expect(await screen.findByText('Solo el personal de EcoLink consulta los manifiestos con conservación vencida.')).toBeInTheDocument()
    expect(fetchExpiredMock).not.toHaveBeenCalled()
  })
})
