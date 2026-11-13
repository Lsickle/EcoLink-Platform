'use client'

import { useState } from 'react'
import Link from 'next/link'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Label } from '@/components/ui/label'
import {
  ConflictError,
  rejectionOf,
  voidCollectionRouteCheckpoint,
  type CollectionRouteCheckpoint,
  type CollectionRouteDetail,
  type CollectionRouteRejection,
} from 'app/features/admin/api'
import { checkpointAuthor } from './CollectionRouteStopList'
import { formatTime } from './collectionRouteFormat'
import { splitRouteErrors } from './routeErrors'
import { REASON_MIN, TEXTAREA_CLASS } from './StopExecutionDialog'

/** Contracts §1 "void": `reason` de 3 a 1000 caracteres. */
export const VOID_REASON_MAX = 1000

const TYPE_LABEL: Record<string, string> = { ARRIVAL: 'Llegada', DEPARTURE: 'Salida' }

export interface CheckpointVoidDialogProps {
  routeId: number
  version: number
  checkpoint: CollectionRouteCheckpoint
  /** Qué marca es, p. ej. "Llegada a la parada 2 · Clínica Norte". */
  description: string
  onClose: () => void
  onDone: (route: CollectionRouteDetail) => void
  /** 409: el padre muestra el aviso de recarga. */
  onConflict?: () => void
}

/**
 * Spec 014 (US4, FR-014 a FR-018, decisión 2): anular una marca de paso con
 * motivo obligatorio. La marca queda en el historial del punto (tachada) y
 * el botón se habilita otra vez. Solo se abre si la marca trae `can_void`;
 * el servidor revalida (orden, manifiesto, resultado, recorrido cerrado).
 */
export function CheckpointVoidDialog({ routeId, version, checkpoint, description, onClose, onDone, onConflict }: CheckpointVoidDialogProps) {
  const [reason, setReason] = useState('')
  const [error, setError] = useState<string | null>(null)
  const [rejection, setRejection] = useState<CollectionRouteRejection | null>(null)
  const [isSaving, setIsSaving] = useState(false)

  async function handleSubmit(event: React.FormEvent) {
    event.preventDefault()
    setError(null)
    setRejection(null)
    const trimmed = reason.trim()
    if (trimmed.length < REASON_MIN) {
      setError('Indique el motivo (mínimo 3 caracteres).')
      return
    }
    setIsSaving(true)
    try {
      const result = await voidCollectionRouteCheckpoint(routeId, checkpoint.id, { expectedVersion: version, reason: trimmed })
      onDone(result.collection_route)
    } catch (caught) {
      if (caught instanceof ConflictError) {
        onConflict?.()
        return
      }
      const rejected = rejectionOf(caught)
      if (rejected) {
        setRejection(rejected)
        const later = rejected.code === 'LATER_CHECKPOINT_EXISTS' ? rejected.later_checkpoint : undefined
        setError(
          later ? `${rejected.message} (${TYPE_LABEL[later.checkpoint_type] ?? 'Marca'} de las ${formatTime(later.recorded_at)})` : rejected.message
        )
      } else {
        const errors = splitRouteErrors(caught)
        setError([...errors.general, ...Object.values(errors.fields)].join(' '))
      }
    } finally {
      setIsSaving(false)
    }
  }

  const manifest = rejection?.code === 'MANIFEST_EXISTS' ? rejection.manifest_load : null

  return (
    <Dialog open onOpenChange={(open) => !open && onClose()}>
      <DialogContent className="sm:max-w-md">
        <DialogHeader>
          <DialogTitle>Anular marca</DialogTitle>
          <DialogDescription>
            {description}. Registrada a las {formatTime(checkpoint.recorded_at)} · {checkpointAuthor(checkpoint)}.
          </DialogDescription>
        </DialogHeader>
        <form onSubmit={handleSubmit} noValidate className="flex flex-col gap-3">
          <p className="text-xs text-muted-foreground">
            La marca no se borra: queda tachada en el historial del punto con el motivo, y después se puede volver a registrar.
          </p>
          <div className="flex flex-col gap-1.5">
            <Label htmlFor="checkpointVoidReason" required>
              Motivo
            </Label>
            <textarea
              id="checkpointVoidReason"
              aria-required="true"
              maxLength={VOID_REASON_MAX}
              className={TEXTAREA_CLASS}
              value={reason}
              onChange={(event) => setReason(event.target.value)}
            />
          </div>
          {error && (
            <div className="flex flex-col gap-1 text-sm text-destructive" role="alert">
              <span>{error}</span>
              {rejection?.code === 'MANIFEST_EXISTS' && (
                <span className="text-foreground">
                  Use &quot;Corregir cantidades&quot; en la parada: anula el manifiesto y genera otro.{' '}
                  {manifest && (
                    <Link href={`/admin/manifest-loads/${manifest.id}`} className="font-medium text-blue-700 underline-offset-4 hover:underline dark:text-blue-400">
                      {`Ver ${manifest.manifest_number}`}
                    </Link>
                  )}
                </span>
              )}
            </div>
          )}
          <DialogFooter>
            <Button type="button" variant="outline" onClick={onClose} disabled={isSaving}>
              Volver
            </Button>
            <Button type="submit" variant="destructive" disabled={isSaving}>
              {isSaving ? 'Anulando…' : 'Anular marca'}
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  )
}
