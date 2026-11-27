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
import { REASON_MAX } from './treatmentFormat'

/**
 * Spec 025 (T012 "Cerrar saldo", FR-010; T013 "Anular", FR-008, RN-199):
 * diálogo con un texto obligatorio (1–500, recortado). Mismo patrón que
 * `AnnulDistributionDialog` (spec 020): valida en el cliente y deja la
 * llamada al padre; `error` es el error del servidor dentro del diálogo.
 * `blockedNote` bloquea la acción con el motivo (p. ej. cantidad en proceso).
 */
export function ReasonDialog({
  open,
  title,
  description,
  label,
  requiredMessage,
  confirmLabel,
  isWorking,
  error,
  blockedNote,
  onCancel,
  onSubmit,
}: {
  open: boolean
  title: string
  description: React.ReactNode
  label: string
  requiredMessage: string
  confirmLabel: string
  isWorking: boolean
  error: string | null
  blockedNote?: string | null
  onCancel: () => void
  onSubmit: (text: string) => void
}) {
  const id = useId()
  const [text, setText] = useState('')
  const [textError, setTextError] = useState<string | null>(null)

  useEffect(() => {
    if (open) {
      setText('')
      setTextError(null)
    }
  }, [open])

  function submit() {
    const trimmed = text.trim()
    const problem = trimmed === '' ? requiredMessage : trimmed.length > REASON_MAX ? `Admite como máximo ${REASON_MAX} caracteres.` : null
    setTextError(problem)
    if (!problem) onSubmit(trimmed)
  }

  return (
    <AlertDialog open={open} onOpenChange={(next) => !next && !isWorking && onCancel()}>
      <AlertDialogContent>
        <AlertDialogHeader>
          <AlertDialogTitle>{title}</AlertDialogTitle>
          <AlertDialogDescription>{description}</AlertDialogDescription>
        </AlertDialogHeader>

        {blockedNote ? (
          <p className="rounded-md border border-amber-500/60 bg-amber-500/10 p-2 text-sm" role="note">
            {blockedNote}
          </p>
        ) : (
          <div className="flex flex-col gap-1.5">
            <Label htmlFor={`${id}-text`} required>
              {label}
            </Label>
            <textarea
              id={`${id}-text`}
              aria-required="true"
              aria-invalid={Boolean(textError)}
              aria-describedby={`${id}-help ${id}-count`}
              maxLength={REASON_MAX}
              className={TEXTAREA_CLASS}
              value={text}
              disabled={isWorking}
              onChange={(event) => {
                setText(event.target.value)
                setTextError(null)
              }}
            />
            <div className="flex items-start justify-between gap-2 text-xs text-muted-foreground">
              <p id={`${id}-help`}>No incluya datos personales (nombres, cédulas, teléfonos). Queda registrado y no se puede borrar.</p>
              <p id={`${id}-count`} className="shrink-0 tabular-nums">{`${text.length} / ${REASON_MAX}`}</p>
            </div>
            {textError && <p className="text-sm text-destructive">{textError}</p>}
            {error && (
              <p className="text-sm text-destructive" role="alert">
                {error}
              </p>
            )}
          </div>
        )}

        <AlertDialogFooter>
          <AlertDialogCancel disabled={isWorking}>Cancelar</AlertDialogCancel>
          <AlertDialogAction variant="destructive" disabled={isWorking || Boolean(blockedNote)} onClick={submit}>
            {confirmLabel}
          </AlertDialogAction>
        </AlertDialogFooter>
      </AlertDialogContent>
    </AlertDialog>
  )
}
