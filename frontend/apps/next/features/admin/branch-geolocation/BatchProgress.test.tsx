import { act, fireEvent, render, screen, waitFor } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { ApiValidationError, ConflictError } from 'app/features/admin/api'
import { BatchProgress } from './BatchProgress'

// Spec 012b (US6, FR-005, P10, T113): lote de sugerencias con progreso.

const createMock = vi.fn()
const fetchMock = vi.fn()
const cancelMock = vi.fn()
const fetchActiveMock = vi.fn()

vi.mock('app/features/admin/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/api')>()
  return {
    ...actual,
    createBranchGeolocationBatch: (...args: unknown[]) => createMock(...args),
    fetchBranchGeolocationBatch: (...args: unknown[]) => fetchMock(...args),
    cancelBranchGeolocationBatch: (...args: unknown[]) => cancelMock(...args),
    fetchActiveBranchGeolocationBatch: (...args: unknown[]) => fetchActiveMock(...args),
  }
})

function batch(overrides: Record<string, unknown> = {}) {
  return {
    id: 5,
    status: 'RUNNING',
    organization_id: 31,
    include_not_found: false,
    total: 120,
    processed: 47,
    found: 30,
    not_found: 15,
    failed: 2,
    cache_hits: 6,
    estimated_seconds_left: 85,
    message: null,
    started_at: '2026-11-12T12:00:00Z',
    finished_at: null,
    ...overrides,
  }
}

describe('BatchProgress', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    fetchActiveMock.mockResolvedValue({ data: null })
  })
  afterEach(() => vi.useRealTimers())

  test('lanza el lote y consulta el progreso cada 3 s hasta terminar', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true })
    const onFinished = vi.fn()
    createMock.mockResolvedValue({ data: batch({ status: 'QUEUED', processed: 0 }) })
    fetchMock.mockResolvedValueOnce({ data: batch() }).mockResolvedValueOnce({ data: batch({ status: 'DONE', processed: 120, estimated_seconds_left: 0 }) })
    render(<BatchProgress onFinished={onFinished} />)
    fireEvent.click(screen.getByRole('button', { name: 'Sugerir ubicaciones' }))
    await waitFor(() => expect(createMock).toHaveBeenCalledWith({}))
    await act(async () => {
      await vi.advanceTimersByTimeAsync(3000)
    })
    expect(await screen.findByText(/47 de 120 sedes/)).toBeInTheDocument()
    expect(screen.getByText(/30 con punto sugerido · 15 sin resultado · 2 con error/)).toBeInTheDocument()
    await act(async () => {
      await vi.advanceTimersByTimeAsync(3000)
    })
    expect(await screen.findByText(/Terminado/)).toBeInTheDocument()
    expect(onFinished).toHaveBeenCalled()
    expect(screen.getByText(/quedan "por confirmar"/)).toBeInTheDocument()
  })

  test('el personal de EcoLink lanza para todas las organizaciones', async () => {
    createMock.mockResolvedValue({ data: batch({ organization_id: null, status: 'DONE' }) })
    render(<BatchProgress allOrganizations />)
    fireEvent.click(screen.getByRole('button', { name: 'Sugerir ubicaciones' }))
    await waitFor(() => expect(createMock).toHaveBeenCalledWith({ organizationId: null }))
  })

  test('PAUSED_RATE_LIMITED muestra su mensaje', async () => {
    createMock.mockResolvedValue({ data: batch({ status: 'PAUSED_RATE_LIMITED', message: 'El buscador pidió esperar; se reanuda en 1 minuto.' }) })
    render(<BatchProgress />)
    fireEvent.click(screen.getByRole('button', { name: 'Sugerir ubicaciones' }))
    expect(await screen.findByText('El buscador pidió esperar; se reanuda en 1 minuto.')).toBeInTheDocument()
    expect(screen.getByText(/En pausa/)).toBeInTheDocument()
  })

  test('409: ya hay un lote en curso y se muestra su progreso', async () => {
    createMock.mockRejectedValue(new ConflictError('Ya hay un lote de sugerencias en curso para este alcance.', { data: batch({ id: 4 }) }))
    render(<BatchProgress />)
    fireEvent.click(screen.getByRole('button', { name: 'Sugerir ubicaciones' }))
    expect(await screen.findByText(/Ya hay un lote de sugerencias en curso/)).toBeInTheDocument()
    expect(screen.getByText(/47 de 120 sedes/)).toBeInTheDocument()
  })

  test('422 sin sedes por sugerir', async () => {
    createMock.mockRejectedValue(new ApiValidationError('No hay sedes sin ubicación para sugerir.', { organization_id: ['No hay sedes sin ubicación para sugerir.'] }))
    render(<BatchProgress />)
    fireEvent.click(screen.getByRole('button', { name: 'Sugerir ubicaciones' }))
    expect(await screen.findByText('No hay sedes sin ubicación para sugerir.')).toBeInTheDocument()
  })

  test('cancelar el lote', async () => {
    createMock.mockResolvedValue({ data: batch() })
    cancelMock.mockResolvedValue({ data: batch({ status: 'CANCELLED', message: 'Cancelado por el usuario.' }) })
    render(<BatchProgress />)
    fireEvent.click(screen.getByRole('button', { name: 'Sugerir ubicaciones' }))
    fireEvent.click(await screen.findByRole('button', { name: 'Cancelar lote' }))
    await waitFor(() => expect(cancelMock).toHaveBeenCalledWith(5))
    expect(await screen.findByText("Cancelado por el usuario.")).toBeInTheDocument()
  })

  // Hallazgo web 2026-11-10: al recargar "Sedes por confirmar" se retoma el lote en curso.
  test('al montar recupera el lote activo y retoma el polling', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true })
    const onFinished = vi.fn()
    fetchActiveMock.mockResolvedValue({ data: batch({ id: 9 }) })
    fetchMock.mockResolvedValueOnce({ data: batch({ id: 9, status: 'DONE', processed: 120, estimated_seconds_left: 0 }) })
    render(<BatchProgress onFinished={onFinished} />)
    expect(await screen.findByText(/47 de 120 sedes/)).toBeInTheDocument()
    expect(fetchActiveMock).toHaveBeenCalledWith({})
    expect(screen.getByRole('button', { name: 'Sugerir ubicaciones' })).toBeDisabled()
    await act(async () => {
      await vi.advanceTimersByTimeAsync(3000)
    })
    await waitFor(() => expect(fetchMock).toHaveBeenCalledWith(9))
    expect(await screen.findByText(/Terminado/)).toBeInTheDocument()
    expect(onFinished).toHaveBeenCalled()
  })

  test('el personal de EcoLink consulta el lote global (sin organization_id); sin lote activo no muestra progreso', async () => {
    render(<BatchProgress allOrganizations />)
    await waitFor(() => expect(fetchActiveMock).toHaveBeenCalledWith({}))
    expect(screen.queryByRole('progressbar')).not.toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Sugerir ubicaciones' })).toBeEnabled()
  })

  test('si falla la consulta del lote activo, se puede lanzar igual', async () => {
    fetchActiveMock.mockRejectedValue(new Error('Sin permiso.'))
    createMock.mockResolvedValue({ data: batch({ status: 'DONE' }) })
    render(<BatchProgress />)
    await waitFor(() => expect(fetchActiveMock).toHaveBeenCalled())
    expect(screen.queryByText('Sin permiso.')).not.toBeInTheDocument()
    fireEvent.click(screen.getByRole('button', { name: 'Sugerir ubicaciones' }))
    await waitFor(() => expect(createMock).toHaveBeenCalled())
  })
})
