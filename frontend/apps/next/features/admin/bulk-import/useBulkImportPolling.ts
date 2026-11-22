'use client'

import { useCallback, useEffect, useRef, useState } from 'react'
import { ForbiddenError, NotFoundError } from 'app/features/admin/api'

// Spec 018 research R7 (T018): estado de la carga mostrada, su sondeo y el
// historial de "Cargas recientes", compartidos por la carga masiva de
// Generadores (spec 001) y la de Residuos (spec 018, FR-014/FR-015). Antes
// vivía dentro de GeneratorBulkImportScreen; extraerlo evita una segunda
// copia de una lógica que en la 001 ya tuvo dos bugs (filas duplicadas en
// "Ver más" y sondeo que no paraba ante un 404).

// Spec 001 research R7: sondeo cada 3 s mientras la carga esté en cola o en
// proceso y la pestaña esté visible (mismo criterio que el Inicio, spec 017).
export const BULK_IMPORT_POLL_MS = 3_000
export const BULK_IMPORT_HISTORY_PER_PAGE = 20

export type BulkImportStatus = 'QUEUED' | 'PROCESSING' | 'COMPLETED' | 'FAILED'

// Lo mínimo que el hook necesita de una carga; cada pantalla usa su tipo.
export type PollableBulkImport = { uuid: string; status: BulkImportStatus; items?: unknown }

export type BulkImportListResponse<T> = { data: T[]; meta: { current_page: number; last_page: number } }

export type BulkImportListParams = { page: number; per_page: number; on_behalf_of_organization_id?: number }

const FINAL_STATUSES: BulkImportStatus[] = ['COMPLETED', 'FAILED']

export function isFinalBulkImportStatus(status: BulkImportStatus): boolean {
  return FINAL_STATUSES.includes(status)
}

function defaultErrorMessage(error: unknown): string {
  return error instanceof Error ? error.message : 'Error inesperado.'
}

// El listado no trae `items`; la fila del historial tampoco los guarda.
function withoutItems<T extends PollableBulkImport>(bulkImport: T): T {
  return { ...bulkImport, items: undefined }
}

export type UseBulkImportPollingOptions<T extends PollableBulkImport> = {
  fetchList: (params: BulkImportListParams) => Promise<BulkImportListResponse<T>>
  fetchOne: (uuid: string) => Promise<T>
  // Sin autorización o sin permiso no se pide el historial.
  enabled: boolean
  // Staff: filtro del historial por la organización de "En nombre de".
  historyOrganizationId?: number
  errorMessage?: (error: unknown) => string
}

export function useBulkImportPolling<T extends PollableBulkImport>({
  fetchList,
  fetchOne,
  enabled,
  historyOrganizationId,
  errorMessage = defaultErrorMessage,
}: UseBulkImportPollingOptions<T>) {
  // Las funciones van en refs: una identidad nueva en cada render no debe
  // reiniciar el sondeo ni volver a pedir el historial.
  const fetchListRef = useRef(fetchList)
  const historyRequestRef = useRef(0)
  const fetchOneRef = useRef(fetchOne)
  const errorMessageRef = useRef(errorMessage)
  useEffect(() => {
    fetchListRef.current = fetchList
    fetchOneRef.current = fetchOne
    errorMessageRef.current = errorMessage
  })

  // La carga que se está mirando (recién subida o abierta desde el historial).
  const [current, setCurrent] = useState<T | null>(null)
  const [isOpening, setIsOpening] = useState(false)
  const [currentError, setCurrentError] = useState<string | null>(null)
  const lastPollAtRef = useRef(0)

  // "Cargas recientes" (últimos 30 días).
  const [history, setHistory] = useState<T[]>([])
  const [historyPage, setHistoryPage] = useState(1)
  const [historyLastPage, setHistoryLastPage] = useState(1)
  const [isHistoryLoading, setIsHistoryLoading] = useState(true)
  const [historyError, setHistoryError] = useState<string | null>(null)

  const loadHistory = useCallback(
    async (page: number) => {
      // Revisión de código spec 018: solo la petición más reciente escribe;
      // una respuesta vieja (otro filtro) que llega tarde se descarta.
      const requestId = ++historyRequestRef.current
      setIsHistoryLoading(true)
      setHistoryError(null)
      try {
        const response = await fetchListRef.current({
          page,
          per_page: BULK_IMPORT_HISTORY_PER_PAGE,
          on_behalf_of_organization_id: historyOrganizationId,
        })
        // La página siguiente llega por desplazamiento: si se antepuso una
        // carga recién subida, viene corrida y repetiría una fila ya listada.
        if (requestId !== historyRequestRef.current) return
        setHistory((previous) => {
          if (page === 1) return response.data
          const known = new Set(previous.map((row) => row.uuid))
          return [...previous, ...response.data.filter((row) => !known.has(row.uuid))]
        })
        setHistoryPage(response.meta.current_page)
        setHistoryLastPage(response.meta.last_page)
      } catch (err) {
        if (requestId !== historyRequestRef.current) return
        setHistoryError(errorMessageRef.current(err))
      } finally {
        if (requestId === historyRequestRef.current) setIsHistoryLoading(false)
      }
    },
    [historyOrganizationId]
  )

  useEffect(() => {
    if (!enabled) return
    void loadHistory(1)
  }, [enabled, loadHistory])

  // Lo que llega del sondeo también actualiza la fila del historial.
  const applyUpdate = useCallback((next: T) => {
    setCurrent((previous) => (previous && previous.uuid !== next.uuid ? previous : next))
    setHistory((previous) => previous.map((row) => (row.uuid === next.uuid ? withoutItems(next) : row)))
  }, [])

  const currentUuid = current?.uuid
  const isRunning = current ? !isFinalBulkImportStatus(current.status) : false

  // Sondeo cada 3 s solo con la pestaña visible; en segundo plano no hay
  // temporizador y al volver se pide de inmediato si ya pasó el intervalo.
  // Se detiene en COMPLETED o FAILED, ante un NotFoundError o un ForbiddenError (B9) y al desmontar.
  // Cada petición se programa al terminar la anterior: no se solapan.
  useEffect(() => {
    if (!currentUuid || !isRunning) return
    let cancelled = false
    let timer: ReturnType<typeof setTimeout> | undefined
    const schedule = () => {
      clearTimeout(timer)
      if (cancelled || document.visibilityState !== 'visible') return
      const wait = Math.max(0, BULK_IMPORT_POLL_MS - (Date.now() - lastPollAtRef.current))
      timer = setTimeout(async () => {
        lastPollAtRef.current = Date.now()
        let finished = false
        try {
          const next = await fetchOneRef.current(currentUuid)
          if (cancelled) return
          setCurrentError(null)
          applyUpdate(next)
          finished = isFinalBulkImportStatus(next.status)
        } catch (err) {
          if (cancelled) return
          setCurrentError(errorMessageRef.current(err))
          // La carga ya no existe o no es visible: no tiene sentido seguir.
          finished = err instanceof NotFoundError || err instanceof ForbiddenError
        }
        if (!finished) schedule()
      }, wait)
    }
    document.addEventListener('visibilitychange', schedule)
    schedule()
    return () => {
      cancelled = true
      clearTimeout(timer)
      document.removeEventListener('visibilitychange', schedule)
    }
  }, [currentUuid, isRunning, applyUpdate])

  const show = useCallback((bulkImport: T) => {
    lastPollAtRef.current = Date.now()
    setCurrentError(null)
    setCurrent(bulkImport)
  }, [])

  // La carga recién subida (202) se muestra y se antepone al historial.
  const showUploaded = useCallback(
    (bulkImport: T) => {
      show(bulkImport)
      setHistory((previous) => [withoutItems(bulkImport), ...previous.filter((row) => row.uuid !== bulkImport.uuid)])
    },
    [show]
  )

  // Abre una carga del historial: resultado si terminó, o avance y sondeo.
  // Devuelve la carga, o null si no se pudo abrir (el error queda en
  // `currentError`).
  const open = useCallback(
    async (uuid: string): Promise<T | null> => {
      setIsOpening(true)
      setCurrentError(null)
      try {
        const bulkImport = await fetchOneRef.current(uuid)
        show(bulkImport)
        applyUpdate(bulkImport)
        return bulkImport
      } catch (err) {
        setCurrentError(errorMessageRef.current(err))
        return null
      } finally {
        setIsOpening(false)
      }
    },
    [show, applyUpdate]
  )

  const updateCurrent = useCallback((updater: (previous: T) => T) => {
    setCurrent((previous) => (previous ? updater(previous) : previous))
  }, [])

  const loadMoreHistory = useCallback(() => {
    void loadHistory(historyPage + 1)
  }, [loadHistory, historyPage])

  return {
    current,
    currentError,
    isOpening,
    showUploaded,
    open,
    updateCurrent,
    history,
    isHistoryLoading,
    historyError,
    hasMoreHistory: historyPage < historyLastPage,
    loadMoreHistory,
  }
}
