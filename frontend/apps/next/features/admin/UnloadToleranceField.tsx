'use client'

import { useEffect, useState } from 'react'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { setOrganizationUnloadTolerance } from 'app/features/admin/api'
import { DECIMAL_INPUT_PROPS, formatPercent, kgInputValue, parseDecimalInput, toNumber } from './unload-receptions/receptionFormat'

// T038b (I1): admite coma o punto decimal ("2,5" o "2.5").
const TOLERANCE_PATTERN = /^\d{1,3}([.,]\d{1,2})?$/

export interface UnloadToleranceFieldProps {
  organizationId: number
  businessRoleId: number
  /** "Gestor" o "Subgestor": va en la etiqueta y en el botón. */
  roleLabel: string
  value: string | number | null | undefined
  onSaved: (value: string | number | null) => void
  disabled?: boolean
}

/**
 * Spec 015 (T034, US5, FR-009, FR-012, decisión 4, aclaración 10): tolerancia
 * de descargue (0-100 %, 2 decimales). Vacío = sin configurar: se aplica 0 %
 * (cualquier diferencia queda pendiente de conciliación). Un cambio no altera
 * los descargues ya evaluados (el grupo guarda la suya).
 */
export function UnloadToleranceField({ organizationId, businessRoleId, roleLabel, value, onSaved, disabled = false }: UnloadToleranceFieldProps) {
  const [draft, setDraft] = useState(kgInputValue(value))
  const [error, setError] = useState<string | null>(null)
  const [notice, setNotice] = useState<string | null>(null)
  const [isSaving, setIsSaving] = useState(false)
  const id = `unload-tolerance-${businessRoleId}`

  useEffect(() => setDraft(kgInputValue(value)), [value])

  async function save() {
    setError(null)
    setNotice(null)
    const trimmed = draft.trim()
    let percent: number | null = null
    if (trimmed !== '') {
      const parsed = parseDecimalInput(trimmed)
      if (parsed === null || !TOLERANCE_PATTERN.test(trimmed) || parsed < 0 || parsed > 100) {
        setError('Escriba un porcentaje entre 0 y 100, con máximo 2 decimales.')
        return
      }
      percent = parsed
    }
    setIsSaving(true)
    try {
      const result = await setOrganizationUnloadTolerance(organizationId, businessRoleId, percent)
      const saved = result.unload_tolerance_percent ?? null
      onSaved(saved)
      setNotice(saved === null ? 'Tolerancia sin configurar: se aplica 0 %.' : `Tolerancia guardada: ${formatPercent(saved)}.`)
    } catch (caught) {
      setError(caught instanceof Error ? caught.message : 'Error inesperado.')
    } finally {
      setIsSaving(false)
    }
  }

  const configured = toNumber(value) !== null

  return (
    <div className="flex flex-col gap-1.5">
      <Label htmlFor={id}>{`Tolerancia de descargue del ${roleLabel} (%)`}</Label>
      <div className="flex flex-wrap items-center gap-2">
        <Input
          id={id}
          {...DECIMAL_INPUT_PROPS}
          className="w-28"
          aria-invalid={Boolean(error)}
          aria-describedby={`${id}-hint`}
          disabled={disabled || isSaving}
          value={draft}
          onChange={(event) => setDraft(event.target.value)}
        />
        <Button
          type="button"
          size="sm"
          variant="outline"
          aria-label={`Guardar tolerancia del ${roleLabel}`}
          disabled={disabled || isSaving}
          onClick={() => void save()}
        >
          {isSaving ? 'Guardando…' : 'Guardar'}
        </Button>
      </div>
      <p id={`${id}-hint`} className="text-xs text-muted-foreground">
        {configured
          ? 'Si la diferencia entre lo recibido y lo declarado supera este porcentaje, el descargue queda pendiente de conciliación. Los descargues ya evaluados conservan la suya.'
          : 'Sin configurar: se aplica 0 %, así que cualquier diferencia queda pendiente de conciliación.'}
      </p>
      {error && (
        <p className="text-sm text-destructive" role="alert">
          {error}
        </p>
      )}
      {notice && (
        <p className="text-sm text-muted-foreground" role="status">
          {notice}
        </p>
      )}
    </div>
  )
}
