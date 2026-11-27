'use client'

import { useId, useRef, useState } from 'react'
import { DownloadIcon, Trash2Icon, UploadIcon } from 'lucide-react'
import {
  AlertDialog,
  AlertDialogAction,
  AlertDialogCancel,
  AlertDialogContent,
  AlertDialogDescription,
  AlertDialogFooter,
  AlertDialogHeader,
  AlertDialogTitle,
} from '@/components/ui/alert-dialog'
import { Button } from '@/components/ui/button'
import type { TreatmentEvidence } from 'app/features/admin/treatmentExecutionsTypes'
import { formatDateTime } from '../collection-routes/collectionRouteFormat'
import { formatBytes } from '../mail-history/mailHistoryFormat'
import { EVIDENCE_ACCEPT, evidenceFileError } from './treatmentFormat'

export const EVIDENCE_REQUIRED_NOTICE = 'Este tratamiento exige al menos una evidencia para finalizar.'

/**
 * Spec 025 (T013, FR-007, RN-TRT-024, RN-TRT-032, contracts §6): evidencias
 * del tratamiento. Mientras está en proceso (`editable`) se suben (PDF, JPG o
 * PNG de hasta 10 MB; el servidor revalida) y se borran con confirmación. Si
 * el tratamiento del catálogo la exige, se avisa que es obligatoria para
 * finalizar. "Descargar" está para todos los que ven el tratamiento, también
 * en solo lectura y para el staff (contracts §6, Clarification 10).
 */
export function EvidenceList({
  evidences,
  requiresEvidence,
  editable,
  isWorking,
  error,
  onUpload,
  onDelete,
  onDownload,
}: {
  evidences: TreatmentEvidence[]
  requiresEvidence: boolean
  editable: boolean
  isWorking: boolean
  /** Error del servidor al subir o borrar. */
  error: string | null
  onUpload: (file: File) => void
  onDelete: (evidence: TreatmentEvidence) => void
  onDownload: (evidence: TreatmentEvidence) => void
}) {
  const id = useId()
  const inputRef = useRef<HTMLInputElement>(null)
  const [fileError, setFileError] = useState<string | null>(null)
  const [deleting, setDeleting] = useState<TreatmentEvidence | null>(null)
  const shownError = fileError ?? error

  function pick(file: File | undefined) {
    if (!file) return
    const problem = evidenceFileError(file)
    setFileError(problem)
    if (inputRef.current) inputRef.current.value = ''
    if (!problem) onUpload(file)
  }

  return (
    <section aria-labelledby={`${id}-title`} className="flex flex-col gap-3 rounded-lg border border-border p-4">
      <h2 id={`${id}-title`} className="text-base font-semibold">
        Evidencias
      </h2>
      {requiresEvidence && (
        <p className="rounded-md border border-amber-500/60 bg-amber-500/10 p-2 text-sm" role="note">
          {EVIDENCE_REQUIRED_NOTICE}
        </p>
      )}
      {evidences.length === 0 ? (
        <p className="text-sm text-muted-foreground">No hay evidencias adjuntas.</p>
      ) : (
        <ul className="flex flex-col divide-y divide-border rounded-md border border-border">
          {evidences.map((evidence) => (
            <li key={evidence.uuid} className="flex flex-wrap items-center justify-between gap-2 px-3 py-2 text-sm">
              <span className="flex min-w-0 flex-col">
                <span className="truncate font-medium">{evidence.name}</span>
                <span className="text-xs text-muted-foreground">{`${formatBytes(evidence.size)} · ${formatDateTime(evidence.uploaded_at)}`}</span>
              </span>
              <span className="flex items-center gap-1">
                <Button type="button" size="sm" variant="ghost" aria-label={`Descargar ${evidence.name}`} onClick={() => onDownload(evidence)}>
                  <DownloadIcon aria-hidden="true" />
                  Descargar
                </Button>
              {editable && (
                <Button type="button" size="sm" variant="ghost" aria-label={`Borrar ${evidence.name}`} disabled={isWorking} onClick={() => setDeleting(evidence)}>
                  <Trash2Icon aria-hidden="true" />
                  Borrar
                </Button>
              )}
              </span>
            </li>
          ))}
        </ul>
      )}
      {editable && (
        <div className="flex flex-col gap-1">
          <input
            ref={inputRef}
            id={`${id}-file`}
            type="file"
            accept={EVIDENCE_ACCEPT}
            aria-label="Subir evidencia"
            className="sr-only"
            disabled={isWorking}
            onChange={(event) => pick(event.target.files?.[0])}
          />
          <div>
            <Button type="button" variant="outline" size="sm" disabled={isWorking} onClick={() => inputRef.current?.click()}>
              <UploadIcon aria-hidden="true" />
              {isWorking ? 'Subiendo…' : 'Subir evidencia'}
            </Button>
          </div>
          <p className="text-xs text-muted-foreground">PDF, JPG o PNG de hasta 10 MB.</p>
        </div>
      )}
      {shownError && (
        <p className="text-sm text-destructive" role="alert">
          {shownError}
        </p>
      )}

      <AlertDialog open={deleting !== null} onOpenChange={(open) => !open && setDeleting(null)}>
        <AlertDialogContent>
          <AlertDialogHeader>
            <AlertDialogTitle>Borrar la evidencia</AlertDialogTitle>
            <AlertDialogDescription>{deleting ? `Se borrará «${deleting.name}» de este tratamiento.` : null}</AlertDialogDescription>
          </AlertDialogHeader>
          <AlertDialogFooter>
            <AlertDialogCancel>Cancelar</AlertDialogCancel>
            <AlertDialogAction
              variant="destructive"
              onClick={() => {
                if (deleting) onDelete(deleting)
                setDeleting(null)
                setFileError(null)
              }}
            >
              Borrar
            </AlertDialogAction>
          </AlertDialogFooter>
        </AlertDialogContent>
      </AlertDialog>
    </section>
  )
}
