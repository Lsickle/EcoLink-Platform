'use client'

import { useEffect, useId, useState } from 'react'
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
import { Label } from '@/components/ui/label'
import { TEXTAREA_CLASS } from '../unload-receptions/receptionFormat'

/** contracts §4b: `reason` obligatorio, 1–2000 caracteres. */
export const ANNUL_REASON_MAX = 2000

const REASON_REQUIRED = 'Escriba el motivo de la anulación.'
const REASON_TOO_LONG = `El motivo admite como máximo ${ANNUL_REASON_MAX} caracteres.`

/**
 * Spec 020 (T056, US5, FR-025, Clarification 21): diálogo de anulación de una
 * distribución confirmada. Valida el motivo en el cliente (recortado, 1–2000)
 * y deja al padre la llamada al API; `error` es el error del servidor que debe
 * verse dentro del diálogo (429, validación del motivo).
 */
export function AnnulDistributionDialog({
  open,
  isWorking,
  error,
  onCancel,
  onSubmit,
}: {
  open: boolean
  isWorking: boolean
  error: string | null
  onCancel: () => void
  onSubmit: (reason: string) => void
}) {
  const id = useId()
  const [reason, setReason] = useState('')
  const [reasonError, setReasonError] = useState<string | null>(null)

  // Cada apertura empieza limpia.
  useEffect(() => {
    if (open) {
      setReason('')
      setReasonError(null)
    }
  }, [open])

  function submit() {
    const trimmed = reason.trim()
    const problem = trimmed === '' ? REASON_REQUIRED : trimmed.length > ANNUL_REASON_MAX ? REASON_TOO_LONG : null
    setReasonError(problem)
    if (!problem) onSubmit(trimmed)
  }

  return (
    <AlertDialog open={open} onOpenChange={(next) => !next && !isWorking && onCancel()}>
      <AlertDialogContent>
        <AlertDialogHeader>
          <AlertDialogTitle>Anular la distribución</AlertDialogTitle>
          <AlertDialogDescription>
            La distribución queda anulada: se conserva tal cual para consulta, pero deja de ser la base del certificado. Se preparará una
            nueva distribución para este descargue con el modo vigente: con la sugerencia, para que el Subgestor la distribuya, o automática y
            confirmada si no hay Subgestor.
          </AlertDialogDescription>
        </AlertDialogHeader>

        <div className="flex flex-col gap-1.5">
          <Label htmlFor={`${id}-reason`} required>
            Motivo
          </Label>
          <textarea
            id={`${id}-reason`}
            aria-required="true"
            aria-invalid={Boolean(reasonError)}
            aria-describedby={`${id}-reason-help ${id}-reason-count`}
            maxLength={ANNUL_REASON_MAX}
            className={TEXTAREA_CLASS}
            value={reason}
            disabled={isWorking}
            onChange={(event) => {
              setReason(event.target.value)
              setReasonError(null)
            }}
          />
          <div className="flex items-start justify-between gap-2 text-xs text-muted-foreground">
            <p id={`${id}-reason-help`}>
              No incluya datos personales (nombres, cédulas, teléfonos). El motivo queda en el historial y no se puede borrar.
            </p>
            <p id={`${id}-reason-count`} className="shrink-0 tabular-nums">{`${reason.length} / ${ANNUL_REASON_MAX}`}</p>
          </div>
          {reasonError && <p className="text-sm text-destructive">{reasonError}</p>}
          {error && (
            <p className="text-sm text-destructive" role="alert">
              {error}
            </p>
          )}
        </div>

        <AlertDialogFooter>
          <AlertDialogCancel disabled={isWorking}>Cancelar</AlertDialogCancel>
          <AlertDialogAction variant="destructive" disabled={isWorking} onClick={submit}>
            Anular
          </AlertDialogAction>
        </AlertDialogFooter>
      </AlertDialogContent>
    </AlertDialog>
  )
}
