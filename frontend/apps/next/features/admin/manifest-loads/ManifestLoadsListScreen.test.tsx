import { act, fireEvent, render, screen, within } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import type { ManifestLoadRow } from 'app/features/admin/api'
import { ManifestLoadsListScreen } from './ManifestLoadsListScreen'

const fetchManifestLoadsMock = vi.fn()
const pushMock = vi.fn()

vi.mock('app/features/admin/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/api')>()
  return {
    ...actual,
    fetchManifestLoads: (...args: unknown[]) => fetchManifestLoadsMock(...args),
  }
})

vi.mock('next/navigation', () => ({
  useRouter: () => ({ push: pushMock }),
}))

let currentUser: { id: number; is_platform_staff: boolean; permissions: string[] } | null = {
  id: 1,
  is_platform_staff: false,
  permissions: ['manifest_loads.read'],
}

vi.mock('app/provider/auth', () => ({
  useAuth: () => ({ user: currentUser, isLoading: false, refresh: vi.fn(), logout: vi.fn() }),
  useRequireAuth: () => ({ isAuthorized: true, user: currentUser, isLoading: false }),
}))

const emptyPage = { data: [], current_page: 1, last_page: 1, total: 0, per_page: 15 }

// `ManifestLoadPresenter::row()` (contracts "GET /manifest-loads"): sin planta.
function row(overrides: Partial<ManifestLoadRow> = {}): ManifestLoadRow {
  return {
    id: 55,
    manifest_number: 'MAN-2026-000123',
    status: { code: 'SIGNED', name: 'Firmado' },
    transport_schedule: { id: 9, schedule_number: 'PRG-31-ABCDEFGH' },
    generator: { id: 77, legal_name: 'Clínica Norte' },
    branch: { id: 140, name: 'Sede Calle 80' },
    carrier: { id: 31, legal_name: 'Subgestor S' },
    vehicle: { plate_number: 'TSX123' },
    collected_at: '2026-11-12T15:20:00Z',
    signed_at: '2026-11-12T15:25:02Z',
    created_at: '2026-11-12T15:20:00Z',
    retention: { until: '2031-11-12', expired: false },
    is_voided: false,
    replaced_by: null,
    ...overrides,
  }
}

function page(rows: ManifestLoadRow[]) {
  return { ...emptyPage, data: rows, total: rows.length }
}

describe('ManifestLoadsListScreen (T085, US5)', () => {
  beforeEach(() => {
    currentUser = { id: 1, is_platform_staff: false, permissions: ['manifest_loads.read'] }
    fetchManifestLoadsMock.mockResolvedValue(page([row()]))
  })

  afterEach(() => {
    fetchManifestLoadsMock.mockReset()
    pushMock.mockReset()
  })

  test('número, programación, Generador, sede, placa, estado y conservación; sin columna de planta', async () => {
    render(<ManifestLoadsListScreen />)
    await screen.findByText('MAN-2026-000123')
    const tableRow = screen.getByText('MAN-2026-000123').closest('tr') as HTMLElement
    expect(within(tableRow).getByText('PRG-31-ABCDEFGH')).toBeInTheDocument()
    expect(within(tableRow).getByText('Clínica Norte')).toBeInTheDocument()
    expect(within(tableRow).getByText('Sede Calle 80')).toBeInTheDocument()
    expect(within(tableRow).getByText('TSX123')).toBeInTheDocument()
    expect(within(tableRow).getByText('Firmado')).toBeInTheDocument()
    expect(within(tableRow).getByText('Se conserva 5 años · hasta 12/11/2031')).toBeInTheDocument()
    expect(screen.getByRole('columnheader', { name: 'Conservación' })).toBeInTheDocument()
    expect(screen.queryByRole('columnheader', { name: /Planta/ })).not.toBeInTheDocument()
  })

  test('anulado: estado "Anulado" y número del reemplazo; conservación vencida', async () => {
    fetchManifestLoadsMock.mockResolvedValue(
      page([
        row({
          status: { code: 'VOIDED', name: 'Anulado' },
          is_voided: true,
          replaced_by: { id: 56, manifest_number: 'MAN-2026-000124' },
          retention: { until: '2025-01-10', expired: true },
        }),
      ])
    )
    render(<ManifestLoadsListScreen />)
    await screen.findByText('MAN-2026-000123')
    expect(screen.getByText('Anulado')).toBeInTheDocument()
    expect(screen.getByText('Reemplazado por MAN-2026-000124')).toBeInTheDocument()
    expect(screen.getByText('Conservación vencida · 10/01/2025')).toBeInTheDocument()
  })

  test('la columna "Organización" (transportador) solo para el personal de EcoLink', async () => {
    const { unmount } = render(<ManifestLoadsListScreen />)
    await screen.findByText('MAN-2026-000123')
    expect(screen.queryByText('Subgestor S')).not.toBeInTheDocument()
    unmount()

    currentUser = { id: 1, is_platform_staff: true, permissions: ['manifest_loads.read'] }
    render(<ManifestLoadsListScreen />)
    expect(await screen.findByText('Subgestor S')).toBeInTheDocument()
  })

  test('el Select de estado carga sus opciones, incluido "Anulado", y filtra', async () => {
    render(<ManifestLoadsListScreen />)
    await screen.findByText('MAN-2026-000123')
    fetchManifestLoadsMock.mockClear()

    fireEvent.click(screen.getByRole('combobox', { name: 'Filtrar por estado' }))
    const listbox = await screen.findByRole('listbox')
    expect(within(listbox).getAllByRole('option').map((option) => option.textContent)).toEqual([
      'Todos',
      'Borrador',
      'Generado',
      'Parcialmente firmado',
      'Firmado',
      'En tránsito',
      'Cancelado',
      'Anulado',
    ])
    const option = within(listbox).getByRole('option', { name: 'Anulado' })
    await act(async () => {
      fireEvent.pointerDown(option)
      fireEvent.click(option)
    })
    expect(fetchManifestLoadsMock).toHaveBeenCalledWith(expect.objectContaining({ status: 'VOIDED' }))
  })

  test('filtra por conservación (vigente o vencida)', async () => {
    render(<ManifestLoadsListScreen />)
    await screen.findByText('MAN-2026-000123')
    fetchManifestLoadsMock.mockClear()

    fireEvent.click(screen.getByRole('combobox', { name: 'Filtrar por conservación' }))
    const option = await screen.findByRole('option', { name: 'Vencida' })
    await act(async () => {
      fireEvent.pointerDown(option)
      fireEvent.click(option)
    })
    expect(fetchManifestLoadsMock).toHaveBeenCalledWith(expect.objectContaining({ retention: 'expired' }))
  })

  test('el número navega al detalle', async () => {
    render(<ManifestLoadsListScreen />)
    await screen.findByText('MAN-2026-000123')
    fireEvent.click(screen.getByText('MAN-2026-000123'))
    expect(pushMock).toHaveBeenCalledWith('/admin/manifest-loads/55')
  })

  test('mensaje sin resultados', async () => {
    fetchManifestLoadsMock.mockResolvedValue(emptyPage)
    render(<ManifestLoadsListScreen />)
    expect(await screen.findByText(/No hay manifiestos de cargue/i)).toBeInTheDocument()
  })
})
