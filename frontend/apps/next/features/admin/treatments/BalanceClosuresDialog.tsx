'use client'

import { useEffect, useState } from 'react'
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'
import { ForbiddenError, NotFoundError } from 'app/lib/api-client'
import { downloadBalanceClosureEvidence, listLotBalanceClosures } from 'app/features/admin/treatmentExecutionsApi'
import type { TreatmentBalanceClosure } from 'app/features/admin/treatmentExecutionsTypes'
import { formatDateTime } from '../collection-routes/collectionRouteFormat'
import { formatKg } from '../unload-receptions/receptionFormat'

const LINK_BUTTON_CLASS = 'text-left font-medium text-blue-700 underline-offset-4 hover:underline disabled:opacity-50 dark:text-blue-400'

function errorText(error: unknown, fallback: string): string {
  if (error instanceof NotFoundError) return 'No se encontraron los cierres o no tiene acceso a ellos.'
  if (error instanceof ForbiddenError) return 'No tiene permiso para consultar los cierres de saldo.'
  return error instanceof Error ? error.message : fallback
}

function saveBlob(blob: Blob, filename: string): void {
  const url = URL.createObjectURL(blob)
  const link = document.createElement('a')
  link.href = url
  link.download = filename
  link.click()
  setTimeout(() => URL.revokeObjectURL(url), 0)
}

/**
 * Spec 028 (Clarification 22): cierres de saldo de un lote (agrupado o
 * residuo) con cantidad, fecha, quién, justificación y sus evidencias
 * descargables. Gestor dueño y staff (el backend responde 403/404).
 */
export function BalanceClosuresDialog({
  lot,
  onClose,
}: {
  lot: { lot_uuid: string; name: string } | null
  onClose: () => void
}) {
  const [closures, setClosures] = useState<TreatmentBalanceClosure[] | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [downloadError, setDownloadError] = useState<string | null>(null)
  const [downloading, setDownloading] = useState<string | null>(null)

  useEffect(() => {
    if (!lot) return
    let cancelled = false
    setClosures(null)
    setError(null)
    setDownloadError(null)
    listLotBalanceClosures(lot.lot_uuid)
      .then((result) => {
        if (!cancelled) setClosures(result)
      })
      .catch((caught) => {
        if (!cancelled) setError(errorText(caught, 'No se pudieron cargar los cierres.'))
      })
    return () => {
      cancelled = true
    }
  }, [lot])

  async function download(closureUuid: string, evidence: { uuid: string; name: string }) {
    setDownloading(evidence.uuid)
    setDownloadError(null)
    try {
      const file = await downloadBalanceClosureEvidence(closureUuid, evidence)
      saveBlob(file.blob, file.filename)
    } catch (caught) {
      setDownloadError(errorText(caught, 'No se pudo descargar la evidencia.'))
    } finally {
      setDownloading(null)
    }
  }

  const title = lot ? `Cierres de saldo · ${lot.name}` : 'Cierres de saldo'
  return (
    <Dialog open={lot !== null} onOpenChange={(open) => !open && onClose()}>
      <DialogContent className="sm:max-w-2xl">
        <DialogHeader>
          <DialogTitle>{title}</DialogTitle>
          <DialogDescription>Lo cerrado cuenta como disponible para certificar. Los cierres no se pueden deshacer.</DialogDescription>
        </DialogHeader>
        {error ? (
          <p role="alert" className="text-sm text-destructive">
            {error}
          </p>
        ) : closures === null ? (
          <EcoLinkSpinner />
        ) : closures.length === 0 ? (
          <p className="text-sm text-muted-foreground">Este residuo no tiene cierres de saldo.</p>
        ) : (
          <ul className="flex max-h-96 flex-col gap-2 overflow-y-auto">
            {closures.map((closure) => (
              <li
                key={closure.uuid}
                aria-label={`Cierre de ${formatKg(closure.quantity_kg)}`}
                className="flex flex-col gap-1.5 rounded-lg border border-border p-3 text-sm"
              >
                <div className="flex flex-wrap items-baseline justify-between gap-2">
                  <span className="font-semibold tabular-nums">{formatKg(closure.quantity_kg)}</span>
                  <span className="text-xs text-muted-foreground">
                    {`${formatDateTime(closure.closed_at)}${closure.closed_by?.name ? ` · ${closure.closed_by.name}` : ''}`}
                  </span>
                </div>
                <p className="break-words whitespace-pre-line">{closure.justification}</p>
                {closure.evidences.length === 0 ? (
                  <span className="text-xs text-muted-foreground">Sin evidencias</span>
                ) : (
                  <ul aria-label="Evidencias" className="flex flex-wrap gap-x-3 gap-y-1 text-xs">
                    {closure.evidences.map((evidence) => (
                      <li key={evidence.uuid}>
                        <button
                          type="button"
                          className={LINK_BUTTON_CLASS}
                          aria-label={`Descargar ${evidence.name}`}
                          disabled={downloading === evidence.uuid}
                          onClick={() => void download(closure.uuid, { uuid: evidence.uuid, name: evidence.name })}
                        >
                          {evidence.name}
                        </button>
                      </li>
                    ))}
                  </ul>
                )}
              </li>
            ))}
          </ul>
        )}
        {downloadError && (
          <p role="alert" className="text-sm text-destructive">
            {downloadError}
          </p>
        )}
      </DialogContent>
    </Dialog>
  )
}
