import { act, renderHook } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { ForbiddenError, NotFoundError } from 'app/features/admin/api'
import { BULK_IMPORT_POLL_MS, useBulkImportPolling, type BulkImportListResponse, type PollableBulkImport } from './useBulkImportPolling'

// Spec 018 T017 / research R7: lógica de sondeo e historial que hasta la 001
// vivía en GeneratorBulkImportScreen, compartida ahora con la carga masiva de
// Residuos (FR-014, FR-015).

type FakeImport = PollableBulkImport & { processed_rows: number; items?: string[] | null }

function fakeImport(overrides: Partial<FakeImport> = {}): FakeImport {
  return { uuid: 'u-1', status: 'QUEUED', processed_rows: 0, items: null, ...overrides }
}

function page(rows: FakeImport[], currentPage = 1, lastPage = 1): BulkImportListResponse<FakeImport> {
  return { data: rows, meta: { current_page: currentPage, last_page: lastPage } }
}

const fetchListMock = vi.fn<(params: { page: number; per_page: number; on_behalf_of_organization_id?: number }) => Promise<BulkImportListResponse<FakeImport>>>()
const fetchOneMock = vi.fn<(uuid: string) => Promise<FakeImport>>()

let visibility: DocumentVisibilityState = 'visible'

function setVisibility(state: DocumentVisibilityState) {
  visibility = state
  document.dispatchEvent(new Event('visibilitychange'))
}

async function advance(ms: number) {
  await act(async () => {
    await vi.advanceTimersByTimeAsync(ms)
  })
}

function renderPolling(options: { enabled?: boolean; organizationId?: number } = {}) {
  return renderHook(
    (props: { enabled: boolean; organizationId?: number }) =>
      useBulkImportPolling<FakeImport>({
        fetchList: fetchListMock,
        fetchOne: fetchOneMock,
        enabled: props.enabled,
        historyOrganizationId: props.organizationId,
      }),
    { initialProps: { enabled: options.enabled ?? true, organizationId: options.organizationId } }
  )
}

describe('useBulkImportPolling', () => {
  beforeEach(() => {
    vi.useFakeTimers()
    visibility = 'visible'
    Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => visibility })
    fetchListMock.mockResolvedValue(page([]))
  })

  afterEach(() => {
    vi.useRealTimers()
    fetchListMock.mockReset()
    fetchOneMock.mockReset()
  })

  test('el intervalo de sondeo es de 3 s', () => {
    expect(BULK_IMPORT_POLL_MS).toBe(3_000)
  })

  describe('sondeo', () => {
    test('sondea cada 3 s una carga recién subida y se detiene en COMPLETED', async () => {
      fetchOneMock
        .mockResolvedValueOnce(fakeImport({ status: 'PROCESSING', processed_rows: 4 }))
        .mockResolvedValueOnce(fakeImport({ status: 'COMPLETED', processed_rows: 10, items: ['a'] }))
      const { result } = renderPolling()
      await advance(0)

      act(() => result.current.showUploaded(fakeImport()))
      expect(result.current.current?.status).toBe('QUEUED')

      await advance(2_999)
      expect(fetchOneMock).not.toHaveBeenCalled()
      await advance(1)
      expect(fetchOneMock).toHaveBeenCalledWith('u-1')
      expect(result.current.current?.processed_rows).toBe(4)

      await advance(3_000)
      expect(result.current.current?.status).toBe('COMPLETED')
      expect(result.current.current?.items).toEqual(['a'])

      await advance(30_000)
      expect(fetchOneMock).toHaveBeenCalledTimes(2)
    })

    test('se detiene en FAILED', async () => {
      fetchOneMock.mockResolvedValue(fakeImport({ status: 'FAILED' }))
      const { result } = renderPolling()
      await advance(0)

      act(() => result.current.showUploaded(fakeImport()))
      await advance(3_000)
      expect(result.current.current?.status).toBe('FAILED')

      await advance(30_000)
      expect(fetchOneMock).toHaveBeenCalledTimes(1)
    })

    test('con la pestaña oculta no sondea y al volver pide de inmediato', async () => {
      fetchOneMock.mockResolvedValue(fakeImport({ status: 'PROCESSING', processed_rows: 2 }))
      const { result } = renderPolling()
      await advance(0)
      act(() => result.current.showUploaded(fakeImport()))

      await act(async () => setVisibility('hidden'))
      await advance(30_000)
      expect(fetchOneMock).not.toHaveBeenCalled()

      await act(async () => setVisibility('visible'))
      await advance(0)
      expect(fetchOneMock).toHaveBeenCalledTimes(1)
      expect(result.current.current?.processed_rows).toBe(2)
    })

    test('un NotFoundError muestra el mensaje y detiene el sondeo', async () => {
      fetchOneMock.mockRejectedValue(new NotFoundError('No se encontró la carga masiva.'))
      const { result } = renderPolling()
      await advance(0)
      act(() => result.current.showUploaded(fakeImport()))

      await advance(3_000)
      expect(result.current.currentError).toBe('No se encontró la carga masiva.')

      await advance(30_000)
      expect(fetchOneMock).toHaveBeenCalledTimes(1)
    })

    // Revisión de seguridad spec 018 (B9): sin acceso (403) no tiene sentido
    // seguir preguntando cada 3 s.
    test('un ForbiddenError muestra el mensaje y detiene el sondeo', async () => {
      fetchOneMock.mockRejectedValue(new ForbiddenError('No tiene permiso para realizar esta acción.'))
      const { result } = renderPolling()
      await advance(0)
      act(() => result.current.showUploaded(fakeImport()))

      await advance(3_000)
      expect(result.current.currentError).toBe('No tiene permiso para realizar esta acción.')

      await advance(30_000)
      expect(fetchOneMock).toHaveBeenCalledTimes(1)
    })

    test('otro error muestra el mensaje y sigue sondeando', async () => {
      fetchOneMock
        .mockRejectedValueOnce(new Error('Sin conexión.'))
        .mockResolvedValueOnce(fakeImport({ status: 'PROCESSING', processed_rows: 1 }))
      const { result } = renderPolling()
      await advance(0)
      act(() => result.current.showUploaded(fakeImport()))

      await advance(3_000)
      expect(result.current.currentError).toBe('Sin conexión.')
      await advance(3_000)
      expect(fetchOneMock).toHaveBeenCalledTimes(2)
      expect(result.current.currentError).toBeNull()
    })

    test('al desmontar deja de sondear', async () => {
      fetchOneMock.mockResolvedValue(fakeImport({ status: 'PROCESSING' }))
      const { result, unmount } = renderPolling()
      await advance(0)
      act(() => result.current.showUploaded(fakeImport()))
      unmount()

      await advance(30_000)
      expect(fetchOneMock).not.toHaveBeenCalled()
    })

    test('abrir una carga sin terminar del historial retoma el sondeo', async () => {
      fetchOneMock
        .mockResolvedValueOnce(fakeImport({ status: 'PROCESSING', processed_rows: 3 }))
        .mockResolvedValueOnce(fakeImport({ status: 'COMPLETED', processed_rows: 9 }))
      const { result } = renderPolling()
      await advance(0)

      let opened: FakeImport | null = null
      await act(async () => {
        opened = await result.current.open('u-1')
      })
      expect(opened).not.toBeNull()
      expect(result.current.current?.processed_rows).toBe(3)

      await advance(3_000)
      expect(fetchOneMock).toHaveBeenCalledTimes(2)
      expect(result.current.current?.status).toBe('COMPLETED')
    })

    test('abrir una carga que ya no existe deja el mensaje y devuelve null', async () => {
      fetchOneMock.mockRejectedValue(new NotFoundError('No se encontró la carga masiva.'))
      const { result } = renderPolling()
      await advance(0)

      let opened: FakeImport | null = fakeImport()
      await act(async () => {
        opened = await result.current.open('u-404')
      })
      expect(opened).toBeNull()
      expect(result.current.current).toBeNull()
      expect(result.current.currentError).toBe('No se encontró la carga masiva.')
    })
  })

  describe('historial', () => {
    test('no pide el historial mientras no esté habilitado', async () => {
      const { rerender } = renderPolling({ enabled: false })
      await advance(0)
      expect(fetchListMock).not.toHaveBeenCalled()

      rerender({ enabled: true, organizationId: undefined })
      await advance(0)
      expect(fetchListMock).toHaveBeenCalledWith({ page: 1, per_page: 20, on_behalf_of_organization_id: undefined })
    })

    test('pide de nuevo la página 1 al cambiar la organización del filtro', async () => {
      const { rerender } = renderPolling()
      await advance(0)

      rerender({ enabled: true, organizationId: 7 })
      await advance(0)
      expect(fetchListMock).toHaveBeenLastCalledWith({ page: 1, per_page: 20, on_behalf_of_organization_id: 7 })
    })

    // Revisión de código spec 018: al cambiar rápido de organización, una
    // respuesta vieja que llega tarde no debe pisar el historial actual.
    test('una respuesta vieja del historial que llega tarde no pisa la del filtro actual', async () => {
      let resolveOld: (value: BulkImportListResponse<FakeImport>) => void = () => {}
      fetchListMock
        .mockReturnValueOnce(new Promise((resolve) => { resolveOld = resolve }))
        .mockResolvedValueOnce(page([fakeImport({ uuid: 'de-y' })]))
      const { result, rerender } = renderPolling({ organizationId: 1 })
      await advance(0)

      rerender({ enabled: true, organizationId: 2 })
      await advance(0)
      expect(result.current.history.map((row) => row.uuid)).toEqual(['de-y'])

      await act(async () => {
        resolveOld(page([fakeImport({ uuid: 'de-x' })]))
        await vi.advanceTimersByTimeAsync(0)
      })
      expect(result.current.history.map((row) => row.uuid)).toEqual(['de-y'])
    })

    test('"Ver más" no duplica uuids ya listados', async () => {
      fetchListMock
        .mockResolvedValueOnce(page([fakeImport({ uuid: 'older' })], 1, 2))
        .mockResolvedValueOnce(page([fakeImport({ uuid: 'older' }), fakeImport({ uuid: 'oldest' })], 2, 2))
      const { result } = renderPolling()
      await advance(0)
      expect(result.current.hasMoreHistory).toBe(true)

      await act(async () => {
        result.current.loadMoreHistory()
        await vi.advanceTimersByTimeAsync(0)
      })
      expect(fetchListMock).toHaveBeenLastCalledWith(expect.objectContaining({ page: 2 }))
      expect(result.current.history.map((row) => row.uuid)).toEqual(['older', 'oldest'])
      expect(result.current.hasMoreHistory).toBe(false)
    })

    test('una carga recién subida se antepone una sola vez, sin items', async () => {
      fetchListMock.mockResolvedValue(page([fakeImport({ uuid: 'older', status: 'COMPLETED' })]))
      const { result } = renderPolling()
      await advance(0)

      act(() => result.current.showUploaded(fakeImport({ uuid: 'new', items: ['x'] })))
      expect(result.current.history.map((row) => row.uuid)).toEqual(['new', 'older'])
      expect(result.current.history[0].items).toBeUndefined()
    })

    test('lo que llega del sondeo actualiza la fila del historial, sin items', async () => {
      fetchListMock.mockResolvedValue(page([fakeImport({ uuid: 'u-1', status: 'PROCESSING' })]))
      fetchOneMock.mockResolvedValue(fakeImport({ uuid: 'u-1', status: 'COMPLETED', processed_rows: 9, items: ['a'] }))
      const { result } = renderPolling()
      await advance(0)

      act(() => result.current.showUploaded(fakeImport({ uuid: 'u-1', status: 'PROCESSING' })))
      await advance(3_000)

      const row = result.current.history.find((entry) => entry.uuid === 'u-1')
      expect(row?.status).toBe('COMPLETED')
      expect(row?.processed_rows).toBe(9)
      expect(row?.items).toBeUndefined()
    })

    test('un error del historial queda en historyError', async () => {
      fetchListMock.mockRejectedValue(new Error('Error del servidor.'))
      const { result } = renderPolling()
      await advance(0)

      expect(result.current.historyError).toBe('Error del servidor.')
      expect(result.current.isHistoryLoading).toBe(false)
    })
  })

  test('updateCurrent modifica la carga mostrada sin tocar el sondeo', async () => {
    const { result } = renderPolling()
    await advance(0)
    act(() => result.current.showUploaded(fakeImport({ status: 'COMPLETED', items: ['a'] })))

    act(() => result.current.updateCurrent((previous) => ({ ...previous, items: ['b'] })))
    expect(result.current.current?.items).toEqual(['b'])
    expect(fetchOneMock).not.toHaveBeenCalled()
  })
})
