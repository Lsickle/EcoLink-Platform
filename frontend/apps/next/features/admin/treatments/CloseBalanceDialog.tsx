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
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { DECIMAL_INPUT_PROPS, TEXTAREA_CLASS, formatKg, parseDecimalInput, toNumber } from '../unload-receptions/receptionFormat'
import { EVIDENCE_ACCEPT, REASON_MAX, evidenceFileError } from './treatmentFormat'

/** Clarification 22: máximo de evidencias por cierre. */
const MAX_EVIDENCES = 10

const JUSTIFICATION_REQUIRED = 'Escriba la justificación del cierre.'

/**
 * Spec 028 (T019, US5, Clarification 16 y 20; contracts §2 `balance-closures`):
 * cierre de saldo de un lote. La cantidad es opcional (vacía = todo el saldo)
 * y no supera el saldo del lote; la justificación es obligatoria (1–500).
 * Se puede cerrar varias veces. `blockedNote` bloquea la acción con su motivo
 * (cantidad en un tratamiento en proceso). `error` = el del servidor.
 *
 * Clarification 22: evidencias opcionales (PDF, JPG o PNG ≤ 10 MB, máx. 10).
 * En un agrupado (`freeClosureLimitKg`, el 5 % del tope que manda el
 * servidor) se avisa que, por encima, solo cierra el Administrador y con
 * evidencia (lo valida el servidor).
 */
export function CloseBalanceDialog({
  open,
  description,
  balanceKg,
  isWorking,
  error,
  blockedNote,
  freeClosureLimitKg = null,
  onCancel,
  onSubmit,
}: {
  open: boolean
  description: React.ReactNode
  balanceKg: string | null
  isWorking: boolean
  error: string | null
  blockedNote?: string | null
  /** `free_closure_limit_kg` del lote; null en Por residuo (sin aviso). */
  freeClosureLimitKg?: string | null
  onCancel: () => void
  onSubmit: (params: { quantity_kg?: number; justification: string; evidences?: File[] }) => void
}) {
  const id = useId()
  const [quantity, setQuantity] = useState('')
  const [justification, setJustification] = useState('')
  const [quantityError, setQuantityError] = useState<string | null>(null)
  const [justificationError, setJustificationError] = useState<string | null>(null)
  const [evidences, setEvidences] = useState<File[]>([])
  const [evidenceError, setEvidenceError] = useState<string | null>(null)

  useEffect(() => {
    if (open) {
      setQuantity('')
      setJustification('')
      setQuantityError(null)
      setJustificationError(null)
      setEvidences([])
      setEvidenceError(null)
    }
  }, [open])

  function addEvidences(files: FileList | null) {
    const chosen = Array.from(files ?? [])
    const problem = chosen.map(evidenceFileError).find(Boolean) ?? null
    if (problem) {
      setEvidenceError(problem)
      return
    }
    const next = [...evidences, ...chosen]
    if (next.length > MAX_EVIDENCES) {
      setEvidenceError(`Adjunte como máximo ${MAX_EVIDENCES} evidencias.`)
      return
    }
    setEvidenceError(null)
    setEvidences(next)
  }

  const freeLimit = toNumber(freeClosureLimitKg)

  function submit() {
    const balance = toNumber(balanceKg)
    let quantityProblem: string | null = null
    let value: number | undefined
    if (quantity.trim() !== '') {
      const parsed = parseDecimalInput(quantity)
      if (parsed === null) quantityProblem = 'Escriba un número válido, por ejemplo 45,5.'
      else if (parsed <= 0) quantityProblem = 'La cantidad debe ser mayor que 0.'
      else if (balance !== null && parsed > balance + 1e-9) quantityProblem = `Supera el saldo del residuo (${formatKg(balanceKg)}).`
      else value = parsed
    }
    const trimmed = justification.trim()
    const justificationProblem = trimmed === '' ? JUSTIFICATION_REQUIRED : trimmed.length > REASON_MAX ? `Admite como máximo ${REASON_MAX} caracteres.` : null
    setQuantityError(quantityProblem)
    setJustificationError(justificationProblem)
    if (quantityProblem || justificationProblem) return
    onSubmit({ ...(value !== undefined ? { quantity_kg: value } : {}), justification: trimmed, ...(evidences.length > 0 ? { evidences } : {}) })
  }

  return (
    <AlertDialog open={open} onOpenChange={(next) => !next && !isWorking && onCancel()}>
      <AlertDialogContent>
        <AlertDialogHeader>
          <AlertDialogTitle>Cerrar el saldo del residuo</AlertDialogTitle>
          <AlertDialogDescription>{description}</AlertDialogDescription>
        </AlertDialogHeader>

        {blockedNote ? (
          <p className="rounded-md border border-amber-500/60 bg-amber-500/10 p-2 text-sm" role="note">
            {blockedNote}
          </p>
        ) : (
          <div className="flex flex-col gap-3">
            {freeLimit !== null && (
              <p role="note" className="rounded-md border border-amber-500/60 bg-amber-500/10 p-2 text-sm">
                {`Si lo cerrado del agrupado supera el 5 % del tope (${formatKg(freeLimit)}), solo puede cerrar el Administrador y debe adjuntar evidencia.`}
              </p>
            )}
            <div className="flex flex-col gap-1.5">
              <Label htmlFor={`${id}-quantity`}>Cantidad a cerrar (kg)</Label>
              <Input
                id={`${id}-quantity`}
                {...DECIMAL_INPUT_PROPS}
                className="w-40 text-right tabular-nums"
                aria-invalid={Boolean(quantityError)}
                aria-describedby={`${id}-quantity-help`}
                placeholder={balanceKg ? formatKg(balanceKg).replace(' kg', '') : undefined}
                value={quantity}
                disabled={isWorking}
                onChange={(event) => {
                  setQuantity(event.target.value)
                  setQuantityError(null)
                }}
              />
              <p id={`${id}-quantity-help`} className="text-xs text-muted-foreground">
                {`Déjela vacía para cerrar todo el saldo (${formatKg(balanceKg)}). Puede volver a cerrar saldo después.`}
              </p>
              {quantityError && <p className="text-sm text-destructive">{quantityError}</p>}
            </div>
            <div className="flex flex-col gap-1.5">
              <Label htmlFor={`${id}-text`} required>
                Justificación
              </Label>
              <textarea
                id={`${id}-text`}
                aria-required="true"
                aria-invalid={Boolean(justificationError)}
                aria-describedby={`${id}-help ${id}-count`}
                maxLength={REASON_MAX}
                className={TEXTAREA_CLASS}
                value={justification}
                disabled={isWorking}
                onChange={(event) => {
                  setJustification(event.target.value)
                  setJustificationError(null)
                }}
              />
              <div className="flex items-start justify-between gap-2 text-xs text-muted-foreground">
                <p id={`${id}-help`}>No incluya datos personales (nombres, cédulas, teléfonos). Queda registrado y no se puede borrar.</p>
                <p id={`${id}-count`} className="shrink-0 tabular-nums">{`${justification.length} / ${REASON_MAX}`}</p>
              </div>
              {justificationError && <p className="text-sm text-destructive">{justificationError}</p>}
            </div>
            <div className="flex flex-col gap-1.5">
              <Label htmlFor={`${id}-evidences`}>{freeLimit !== null ? 'Evidencias' : 'Evidencias (opcional)'}</Label>
              <Input
                id={`${id}-evidences`}
                type="file"
                multiple
                accept={EVIDENCE_ACCEPT}
                aria-describedby={`${id}-evidences-help`}
                disabled={isWorking || evidences.length >= MAX_EVIDENCES}
                onChange={(event) => {
                  addEvidences(event.target.files)
                  event.target.value = ''
                }}
              />
              <p id={`${id}-evidences-help`} className="text-xs text-muted-foreground">
                {`PDF, JPG o PNG de hasta 10 MB; máximo ${MAX_EVIDENCES}.`}
              </p>
              {evidences.length > 0 && (
                <ul aria-label="Evidencias adjuntas" className="flex flex-col gap-1 text-sm">
                  {evidences.map((file, index) => (
                    <li key={`${file.name}-${index}`} className="flex items-center justify-between gap-2">
                      <span className="truncate">{file.name}</span>
                      <button
                        type="button"
                        className="text-xs text-blue-700 underline-offset-4 hover:underline dark:text-blue-400"
                        aria-label={`Quitar ${file.name}`}
                        disabled={isWorking}
                        onClick={() => setEvidences((previous) => previous.filter((_, position) => position !== index))}
                      >
                        Quitar
                      </button>
                    </li>
                  ))}
                </ul>
              )}
              {evidenceError && <p className="text-sm text-destructive">{evidenceError}</p>}
            </div>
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
            Cerrar saldo
          </AlertDialogAction>
        </AlertDialogFooter>
      </AlertDialogContent>
    </AlertDialog>
  )
}
