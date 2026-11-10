'use client'

import { useEffect, useRef, useState } from 'react'
import { Button } from '@/components/ui/button'
import {
  ApiValidationError,
  ConflictError,
  cancelBranchGeolocationBatch,
  createBranchGeolocationBatch,
  fetchActiveBranchGeolocationBatch,
  fetchBranchGeolocationBatch,
  type BranchGeolocationBatch,
} from 'app/features/admin/api'

export const BATCH_POLL_INTERVAL_MS = 3000

const ACTIVE = new Set(['QUEUED', 'RUNNING', 'PAUSED_RATE_LIMITED'])

const STATUS_LABEL: Record<string, string> = {
  QUEUED: 'En cola',
  RUNNING: 'En curso',
  PAUSED_RATE_LIMITED: 'En pausa por el límite del buscador',
  DONE: 'Terminado',
  FAILED: 'Falló',
  CANCELLED: 'Cancelado',
}

function formatSeconds(seconds: number): string {
  if (seconds < 60) return `${Math.ceil(seconds)} s`
  return `${Math.ceil(seconds / 60)} min`
}

/**
 * Spec 012b (US6-1, FR-005, P10, T114): sugerir en lote las ubicaciones de
 * las sedes sin coordenada. Avanza en segundo plano respetando el límite de
 * 1 consulta por segundo del buscador; progreso con *polling* cada 3 s.
 * Ninguna sede queda confirmada: cada organización confirma una a una
 * (SC-006).
 *
 * `allOrganizations`: el personal de EcoLink lanza para todas
 * (`organization_id: null`); el ADMINISTRADOR, sin el campo (su organización).
 */
export function BatchProgress({ allOrganizations = false, onFinished }: { allOrganizations?: boolean; onFinished?: () => void }) {
  const [batch, setBatch] = useState<BranchGeolocationBatch | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [notice, setNotice] = useState<string | null>(null)
  const [isWorking, setIsWorking] = useState(false)
  const finishedRef = useRef(onFinished)
  useEffect(() => {
    finishedRef.current = onFinished
  })

  const batchId = batch?.id ?? null
  const isActive = batch ? ACTIVE.has(batch.status) : false

  // Hallazgo web 2026-11-10: al cargar la pantalla se retoma el lote en curso
  // del alcance (staff: el global; ADMINISTRADOR: el de su organización). Si
  // falla (p. ej. 403), se ignora: lanzar sigue disponible y un 409 trae el
  // lote activo de todos modos.
  useEffect(() => {
    let cancelled = false
    fetchActiveBranchGeolocationBatch({})
      .then(({ data }) => {
        if (!cancelled && data) setBatch((current) => current ?? data)
      })
      .catch(() => undefined)
    return () => {
      cancelled = true
    }
  }, [])

  useEffect(() => {
    if (batchId === null || !isActive) return
    let cancelled = false
    const timer = setTimeout(async () => {
      try {
        const { data } = await fetchBranchGeolocationBatch(batchId)
        if (cancelled) return
        setBatch(data)
        if (!ACTIVE.has(data.status)) finishedRef.current?.()
      } catch (caught) {
        if (!cancelled) setError(caught instanceof Error ? caught.message : 'Error inesperado.')
      }
    }, BATCH_POLL_INTERVAL_MS)
    return () => {
      cancelled = true
      clearTimeout(timer)
    }
  }, [batchId, isActive, batch])

  async function launch() {
    setIsWorking(true)
    setError(null)
    setNotice(null)
    try {
      const { data } = await createBranchGeolocationBatch(allOrganizations ? { organizationId: null } : {})
      setBatch(data)
      if (!ACTIVE.has(data.status)) finishedRef.current?.()
    } catch (caught) {
      if (caught instanceof ConflictError) {
        setNotice(caught.message)
        const active = caught.body?.data as BranchGeolocationBatch | undefined
        if (active) setBatch(active)
      } else if (caught instanceof ApiValidationError) {
        setError(caught.firstError('organization_id') ?? caught.message)
      } else {
        setError(caught instanceof Error ? caught.message : 'Error inesperado.')
      }
    } finally {
      setIsWorking(false)
    }
  }

  async function cancel() {
    if (!batch) return
    setIsWorking(true)
    try {
      const { data } = await cancelBranchGeolocationBatch(batch.id)
      setBatch(data)
      finishedRef.current?.()
    } catch (caught) {
      setError(caught instanceof Error ? caught.message : 'Error inesperado.')
    } finally {
      setIsWorking(false)
    }
  }

  return (
    <div className="flex flex-col gap-2 rounded-lg border border-border p-3 text-sm">
      <div className="flex flex-wrap items-center gap-2">
        <Button type="button" size="sm" variant="outline" disabled={isWorking || isActive} onClick={() => void launch()}>
          Sugerir ubicaciones
        </Button>
        <span className="text-xs text-muted-foreground">
          {allOrganizations ? 'Sugiere un punto para las sedes sin ubicación de todas las organizaciones.' : 'Sugiere un punto para las sedes sin ubicación de su organización.'}{' '}
          Avanza en segundo plano (1 consulta por segundo) y ninguna queda confirmada sin una persona.
        </span>
      </div>
      {notice && (
        <p role="status" className="text-sm">
          {notice}
        </p>
      )}
      {error && (
        <p role="alert" className="text-sm text-destructive">
          {error}
        </p>
      )}
      {batch && (
        <div role="status" aria-live="polite" className="flex flex-col gap-1">
          <p>
            <span className="font-medium">{STATUS_LABEL[batch.status] ?? batch.status}</span>: {batch.processed} de {batch.total} sedes
            {isActive && batch.estimated_seconds_left > 0 ? ` · faltan unos ${formatSeconds(batch.estimated_seconds_left)}` : ''}.
          </p>
          <progress className="h-2 w-full" max={Math.max(batch.total, 1)} value={batch.processed} aria-label="Progreso del lote" />
          <p className="text-xs text-muted-foreground">
            {batch.found} con punto sugerido · {batch.not_found} sin resultado · {batch.failed} con error
          </p>
          {batch.message && <p className="text-xs">{batch.message}</p>}
          {batch.status === 'DONE' && <p className="text-xs">Las sedes con punto sugerido quedan &quot;por confirmar&quot;; ninguna queda confirmada sin revisión.</p>}
          {isActive && (
            <div>
              <Button type="button" size="sm" variant="ghost" disabled={isWorking} onClick={() => void cancel()}>
                Cancelar lote
              </Button>
            </div>
          )}
        </div>
      )}
    </div>
  )
}
