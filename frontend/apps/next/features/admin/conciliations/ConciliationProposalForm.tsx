'use client'

import { useId, useRef, useState } from 'react'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { ApiValidationError } from 'app/features/admin/api'
import { conciliationRejectionOf } from 'app/features/admin/conciliationApi'
import type { ConciliationMutationResult, ConciliationWarning } from 'app/features/admin/conciliationTypes'
import {
  DECIMAL_INPUT_PROPS,
  INVALID_DECIMAL_MESSAGE,
  TEXTAREA_CLASS,
  formatKg,
  isInvalidDecimalInput,
  parseDecimalInput,
  toNumber,
} from '../unload-receptions/receptionFormat'
import { EVIDENCE_ACCEPT, EVIDENCE_MAX_FILES, evidenceFileError, warningText } from './conciliationFormat'

export type ConciliationProposalValues = {
  /** Decimal con punto y 3 decimales ("480.500"), como lo espera contracts §3/§6. */
  quantityKg: string
  reason: string
  evidence: File[]
}

type ConciliationProposalFormProps = {
  /** `open`: primera propuesta (§3). `counter`: rechaza la pendiente y contrapropone (§6). */
  mode: 'open' | 'counter'
  /** Cargado del grupo, para avisar antes de enviar (R4: avisa, no bloquea). */
  loadedWeightKg: string | null
  /** Solo en `counter`: la cantidad que se rechaza (FR-007, no se puede repetir). */
  rejectedQuantityKg?: string
  rejectedOrganizationName?: string | null
  submit: (values: ConciliationProposalValues) => Promise<ConciliationMutationResult>
  onSubmitted: (result: ConciliationMutationResult) => void
  /** Devuelve `true` si el padre manejó el error (409 CONCILIATION_EXISTS/CHANGED). */
  onError?: (error: unknown) => boolean
  onCancel?: () => void
  /**
   * T028 (US3, FR-011): registro de una sola parte (solo con `mode="open"`).
   * Botón "Registrar cantidad conciliada" y al menos una evidencia
   * obligatoria; el servidor revalida (422 `EVIDENCE_REQUIRED`).
   */
  singleParty?: boolean
}

const EVIDENCE_REQUIRED_MESSAGE = 'Adjunte al menos una evidencia (PDF o imagen) que respalde la cantidad.'

const REASON_MAX = 2000

function errorText(error: unknown): string {
  const rejection = conciliationRejectionOf(error)
  if (rejection) return rejection.message
  if (error instanceof ApiValidationError) return Object.values(error.errors)[0]?.[0] ?? error.message
  return error instanceof Error ? error.message : 'Error inesperado.'
}

function hasMoreThanThreeDecimals(value: number): boolean {
  return Math.abs(Math.round(value * 1000) - value * 1000) > 1e-6
}

/**
 * Spec 019 (T018, FR-005, FR-007, RN-CNC-004, RN-CNC-016): propuesta de
 * cantidad conciliada. Cantidad en kg ≥ 0 con hasta 3 decimales y coma
 * decimal (edge case "Cantidades válidas"), motivo obligatorio (1–2000) y
 * 0–5 evidencias. En contrapropuesta no admite la cantidad rechazada. Si el
 * servidor responde `ABOVE_LOADED` (research R4), la propuesta ya quedó
 * registrada: se muestra el aviso y se continúa con "Continuar".
 */
export function ConciliationProposalForm({
  mode,
  loadedWeightKg,
  rejectedQuantityKg,
  rejectedOrganizationName,
  submit,
  onSubmitted,
  onError,
  onCancel,
  singleParty = false,
}: ConciliationProposalFormProps) {
  const id = useId()
  const fileInput = useRef<HTMLInputElement>(null)
  const [quantity, setQuantity] = useState('')
  const [reason, setReason] = useState('')
  const [evidence, setEvidence] = useState<File[]>([])
  const [quantityError, setQuantityError] = useState<string | null>(null)
  const [reasonError, setReasonError] = useState<string | null>(null)
  const [evidenceError, setEvidenceError] = useState<string | null>(null)
  const [formError, setFormError] = useState<string | null>(null)
  const [isWorking, setIsWorking] = useState(false)
  const [warned, setWarned] = useState<{ result: ConciliationMutationResult; warnings: ConciliationWarning[] } | null>(null)

  const isCounter = mode === 'counter'
  const isSingleParty = singleParty && !isCounter
  const submitLabel = isCounter ? 'Rechazar y contraproponer' : isSingleParty ? 'Registrar cantidad conciliada' : 'Abrir conciliación'
  const loaded = toNumber(loadedWeightKg)
  const parsedQuantity = parseDecimalInput(quantity)
  const aboveLoaded = parsedQuantity !== null && loaded !== null && parsedQuantity > loaded

  function validateQuantity(): string | null {
    if (quantity.trim() === '') return 'Escriba la cantidad conciliada en kg.'
    if (isInvalidDecimalInput(quantity) || parsedQuantity === null) return INVALID_DECIMAL_MESSAGE
    if (parsedQuantity < 0) return 'La cantidad no puede ser negativa.'
    if (hasMoreThanThreeDecimals(parsedQuantity)) return 'Use como máximo 3 decimales.'
    const rejected = toNumber(rejectedQuantityKg)
    if (isCounter && rejected !== null && Math.abs(parsedQuantity - rejected) < 0.0005) {
      return `La contrapropuesta debe ser distinta de la cantidad que rechaza (${formatKg(rejected)}).`
    }
    return null
  }

  function addFiles(list: FileList | null) {
    const picked = Array.from(list ?? [])
    if (fileInput.current) fileInput.current.value = ''
    if (picked.length === 0) return
    const invalid = picked.map(evidenceFileError).find((message) => message !== null)
    if (invalid) {
      setEvidenceError(invalid)
      return
    }
    const merged = [...evidence, ...picked]
    setEvidence(merged.slice(0, EVIDENCE_MAX_FILES))
    setEvidenceError(merged.length > EVIDENCE_MAX_FILES ? `Puede adjuntar como máximo ${EVIDENCE_MAX_FILES} archivos.` : null)
  }

  async function handleSubmit(event: React.FormEvent) {
    event.preventDefault()
    setFormError(null)
    const qError = validateQuantity()
    const trimmed = reason.trim()
    const rError = trimmed === '' ? 'Escriba el motivo de la propuesta.' : trimmed.length > REASON_MAX ? `El motivo admite como máximo ${REASON_MAX} caracteres.` : null
    const eError = isSingleParty && evidence.length === 0 ? EVIDENCE_REQUIRED_MESSAGE : null
    setQuantityError(qError)
    setReasonError(rError)
    if (eError) setEvidenceError(eError)
    if (qError || rError || eError || parsedQuantity === null) return

    setIsWorking(true)
    try {
      const result = await submit({ quantityKg: parsedQuantity.toFixed(3), reason: trimmed, evidence })
      if (result.warnings.length > 0) setWarned({ result, warnings: result.warnings })
      else onSubmitted(result)
    } catch (error) {
      if (onError?.(error)) return
      // FR-011: el servidor también exige la evidencia; se muestra en su campo.
      if (conciliationRejectionOf(error)?.code === 'EVIDENCE_REQUIRED') setEvidenceError(errorText(error))
      else setFormError(errorText(error))
    } finally {
      setIsWorking(false)
    }
  }

  if (warned) {
    return (
      <div className="flex flex-col gap-3">
        <div className="rounded-md border border-amber-500/60 bg-amber-500/10 p-3 text-sm" role="status">
          <p className="font-medium">La propuesta quedó registrada.</p>
          {warned.warnings.map((warning) => (
            <p key={warning}>{warningText(warning, loadedWeightKg)}</p>
          ))}
        </div>
        <div className="flex justify-end">
          <Button type="button" onClick={() => onSubmitted(warned.result)}>
            Continuar
          </Button>
        </div>
      </div>
    )
  }

  return (
    <form className="flex flex-col gap-4" noValidate onSubmit={(event) => void handleSubmit(event)}>
      {isCounter && (
        <p className="rounded-md border border-border bg-muted/40 p-2 text-sm" role="note">
          {`Rechaza la propuesta de ${rejectedOrganizationName ?? 'la otra parte'} (${formatKg(rejectedQuantityKg)}) y propone otra cantidad, distinta de la rechazada. El turno pasa a la otra parte para que acepte o contraproponga.`}
        </p>
      )}

      <div className="flex flex-col gap-1.5">
        <Label htmlFor={`${id}-quantity`} required>
          Cantidad conciliada (kg)
        </Label>
        <Input
          id={`${id}-quantity`}
          {...DECIMAL_INPUT_PROPS}
          className="w-48"
          aria-required="true"
          aria-invalid={Boolean(quantityError)}
          aria-describedby={`${id}-quantity-help`}
          placeholder="Por ejemplo 480,5"
          value={quantity}
          onChange={(event) => setQuantity(event.target.value)}
        />
        <p id={`${id}-quantity-help`} className="text-xs text-muted-foreground">
          {aboveLoaded
            ? `Es mayor que lo cargado (${formatKg(loadedWeightKg)}). Se permite, por ejemplo si viajaron residuos sin peso registrado.`
            : 'Mayor o igual a 0, con hasta 3 decimales.'}
        </p>
        {quantityError && <p className="text-sm text-destructive">{quantityError}</p>}
      </div>

      <div className="flex flex-col gap-1.5">
        <Label htmlFor={`${id}-reason`} required>
          Motivo
        </Label>
        <textarea
          id={`${id}-reason`}
          aria-required="true"
          aria-invalid={Boolean(reasonError)}
          aria-describedby={`${id}-reason-help`}
          maxLength={REASON_MAX}
          className={TEXTAREA_CLASS}
          value={reason}
          onChange={(event) => setReason(event.target.value)}
        />
        {/* H5 (revisión de seguridad): el motivo es inmutable y, salvo en una sola parte, lo ve la contraparte. */}
        <p id={`${id}-reason-help`} className="text-xs text-muted-foreground">
          {isSingleParty
            ? 'No incluya datos personales (nombres, cédulas, teléfonos). Este motivo queda en el historial y no se puede borrar.'
            : 'No incluya datos personales (nombres, cédulas, teléfonos). La otra organización verá este motivo y no se puede borrar.'}
        </p>
        {reasonError && <p className="text-sm text-destructive">{reasonError}</p>}
      </div>

      <div className="flex flex-col gap-1.5">
        <Label htmlFor={`${id}-evidence`} required={isSingleParty}>
          {isSingleParty ? `Evidencias (al menos 1, hasta ${EVIDENCE_MAX_FILES})` : `Evidencias (opcional, hasta ${EVIDENCE_MAX_FILES})`}
        </Label>
        <input
          ref={fileInput}
          id={`${id}-evidence`}
          type="file"
          multiple
          aria-required={isSingleParty || undefined}
          aria-invalid={Boolean(evidenceError)}
          accept={EVIDENCE_ACCEPT}
          disabled={isWorking || evidence.length >= EVIDENCE_MAX_FILES}
          className="text-sm file:mr-3 file:rounded-md file:border file:border-input file:bg-transparent file:px-2.5 file:py-1 file:text-sm"
          onChange={(event) => addFiles(event.target.files)}
        />
        <p className="text-xs text-muted-foreground">PDF o imagen JPG, PNG o WebP, de hasta 10 MB cada una.</p>
        {evidenceError && <p className="text-sm text-destructive">{evidenceError}</p>}
        {evidence.length > 0 && (
          <ul className="flex flex-col gap-1">
            {evidence.map((item, index) => (
              <li key={`${item.name}-${index}`} className="flex items-center justify-between gap-2 rounded-md border border-border px-2 py-1 text-sm">
                <span className="min-w-0 break-words">{item.name}</span>
                <Button
                  type="button"
                  variant="ghost"
                  size="sm"
                  aria-label={`Quitar ${item.name}`}
                  disabled={isWorking}
                  onClick={() => {
                    setEvidence((files) => files.filter((_, i) => i !== index))
                    setEvidenceError(null)
                  }}
                >
                  Quitar
                </Button>
              </li>
            ))}
          </ul>
        )}
      </div>

      {formError && (
        <p className="text-sm text-destructive" role="alert">
          {formError}
        </p>
      )}

      <div className="flex flex-col gap-2 sm:flex-row sm:justify-end">
        {onCancel && (
          <Button type="button" variant="outline" disabled={isWorking} onClick={onCancel}>
            Cancelar
          </Button>
        )}
        <Button type="submit" disabled={isWorking}>
          {submitLabel}
        </Button>
      </div>
    </form>
  )
}
