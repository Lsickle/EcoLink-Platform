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

/** contracts §7: `reason` obligatorio, 1–2000 caracteres. */
export const REVOKE_REASON_MAX = 2000

const REASON_REQUIRED = 'Escriba el motivo de la revocación.'
const REASON_TOO_LONG = `El motivo admite como máximo ${REVOKE_REASON_MAX} caracteres.`

/**
 * Spec 021 (T034, US3, FR-020/FR-021, contracts §7): confirma la revocación
 * de un certificado emitido. Mismo patrón que `AnnulDistributionDialog`
 * (spec 020): valida el motivo en el cliente (recortado, 1–2000) con contador
 * y deja al padre la llamada al API; `error` es el error que debe verse dentro
 * del diálogo (validación del motivo, 403, 429).
 */
export function RevokeDialog({
  open,
  certificateCode,
  isWorking,
  error,
  onCancel,
  onSubmit,
}: {
  open: boolean
  certificateCode: string | null
  isWorking: boolean
  error: string | null
  onCancel: () => void
  onSubmit: (reason: string) => void
}) {
  const id = useId()
  const [reason, setReason] = useState('')
  const [reasonError, setReasonError] = useState<string | null>(null)

  useEffect(() => {
    if (open) {
      setReason('')
      setReasonError(null)
    }
  }, [open])

  function submit() {
    const trimmed = reason.trim()
    const problem = trimmed === '' ? REASON_REQUIRED : trimmed.length > REVOKE_REASON_MAX ? REASON_TOO_LONG : null
    setReasonError(problem)
    if (!problem) onSubmit(trimmed)
  }

  return (
    <AlertDialog open={open} onOpenChange={(next) => !next && !isWorking && onCancel()}>
      <AlertDialogContent>
        <AlertDialogHeader>
          <AlertDialogTitle>{`Revocar el certificado ${certificateCode ?? ''}`.trim()}</AlertDialogTitle>
          <AlertDialogDescription>
            El certificado quedará revocado y dejará de amparar los residuos de esta solicitud; se conserva para consulta y su
            verificación pública lo mostrará como revocado. Se generará un borrador nuevo para la misma solicitud, que el gestor
            deberá revisar, firmar y emitir.
          </AlertDialogDescription>
        </AlertDialogHeader>

        <div className="flex flex-col gap-1.5">
          <Label htmlFor={`${id}-reason`} required>
            Motivo de la revocación
          </Label>
          <textarea
            id={`${id}-reason`}
            aria-required="true"
            aria-invalid={Boolean(reasonError)}
            aria-describedby={`${id}-reason-help ${id}-reason-count`}
            maxLength={REVOKE_REASON_MAX}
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
              No incluya datos personales (nombres, cédulas, teléfonos). El motivo queda en la línea de tiempo y no se puede borrar.
            </p>
            <p id={`${id}-reason-count`} className="shrink-0 tabular-nums">{`${reason.length} / ${REVOKE_REASON_MAX}`}</p>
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
            Revocar
          </AlertDialogAction>
        </AlertDialogFooter>
      </AlertDialogContent>
    </AlertDialog>
  )
}
