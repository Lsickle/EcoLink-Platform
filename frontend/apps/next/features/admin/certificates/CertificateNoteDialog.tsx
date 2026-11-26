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

/** contracts §6: `note` obligatoria, 1–2000 caracteres. */
export const CERTIFICATE_NOTE_MAX = 2000

/**
 * Spec 021 (T029, FR-014, FR-015): nota obligatoria para retener, pedir o
 * responder una corrección. Mismo patrón que `AnnulDistributionDialog`
 * (spec 020): valida en el cliente (recortada, 1–2000), contador y aviso de
 * no incluir datos personales; el padre llama al API y pasa `error`.
 */
export function CertificateNoteDialog({
  open,
  title,
  description,
  label,
  submitLabel,
  requiredMessage,
  isWorking,
  error,
  destructive = false,
  onCancel,
  onSubmit,
}: {
  open: boolean
  title: string
  description: string
  label: string
  submitLabel: string
  requiredMessage: string
  isWorking: boolean
  error: string | null
  destructive?: boolean
  onCancel: () => void
  onSubmit: (note: string) => void
}) {
  const id = useId()
  const [note, setNote] = useState('')
  const [noteError, setNoteError] = useState<string | null>(null)

  useEffect(() => {
    if (open) {
      setNote('')
      setNoteError(null)
    }
  }, [open])

  function submit() {
    const trimmed = note.trim()
    const problem =
      trimmed === ''
        ? requiredMessage
        : trimmed.length > CERTIFICATE_NOTE_MAX
          ? `Admite como máximo ${CERTIFICATE_NOTE_MAX} caracteres.`
          : null
    setNoteError(problem)
    if (!problem) onSubmit(trimmed)
  }

  return (
    <AlertDialog open={open} onOpenChange={(next) => !next && !isWorking && onCancel()}>
      <AlertDialogContent>
        <AlertDialogHeader>
          <AlertDialogTitle>{title}</AlertDialogTitle>
          <AlertDialogDescription>{description}</AlertDialogDescription>
        </AlertDialogHeader>

        <div className="flex flex-col gap-1.5">
          <Label htmlFor={`${id}-note`} required>
            {label}
          </Label>
          <textarea
            id={`${id}-note`}
            aria-required="true"
            aria-invalid={Boolean(noteError)}
            aria-describedby={`${id}-note-help ${id}-note-count`}
            maxLength={CERTIFICATE_NOTE_MAX}
            className={TEXTAREA_CLASS}
            value={note}
            disabled={isWorking}
            onChange={(event) => {
              setNote(event.target.value)
              setNoteError(null)
            }}
          />
          <div className="flex items-start justify-between gap-2 text-xs text-muted-foreground">
            <p id={`${id}-note-help`}>
              No incluya datos personales (nombres, cédulas, teléfonos). La nota queda en la línea de tiempo y no se puede borrar.
            </p>
            <p id={`${id}-note-count`} className="shrink-0 tabular-nums">{`${note.length} / ${CERTIFICATE_NOTE_MAX}`}</p>
          </div>
          {noteError && <p className="text-sm text-destructive">{noteError}</p>}
          {error && (
            <p className="text-sm text-destructive" role="alert">
              {error}
            </p>
          )}
        </div>

        <AlertDialogFooter>
          <AlertDialogCancel disabled={isWorking}>Cancelar</AlertDialogCancel>
          <AlertDialogAction variant={destructive ? 'destructive' : 'default'} disabled={isWorking} onClick={submit}>
            {submitLabel}
          </AlertDialogAction>
        </AlertDialogFooter>
      </AlertDialogContent>
    </AlertDialog>
  )
}
