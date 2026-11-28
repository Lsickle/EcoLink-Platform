'use client'

// Spec 026 (T012, US1-2, US2, Clarification 4): ventana "Nueva área" del
// prototipo (`addArea`). Pide nombre, medidas según la forma, alto o
// profundidad, capacidad con su unidad y umbrales (70/90 por defecto) con la
// leyenda en vivo. Valida en el cliente; el servidor revalida (R3).
import { useEffect, useId, useState } from 'react'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import type { CapacityUnit, CreateStorageAreaParams, StoragePoint, StorageShape } from 'app/features/admin/storageLayoutTypes'
import { RADIUS_ERROR, UnitToggle, WHOLE_METERS_ERROR, measureError, parseCapacity, parseWholeMeters } from './SpacePropertiesPanel'
import { MAX_SIZE_M, formatMeters, thresholdError } from './storageGeometry'

/** Forma libre inicial del prototipo: 5 vértices que luego se ajustan arrastrándolos. */
export const DEFAULT_POLYGON: StoragePoint[] = [
  [0, 0],
  [10, 0],
  [13, 4],
  [8, 8],
  [0, 6],
]

const TITLES: Record<StorageShape, string> = {
  RECT: 'Nueva área rectangular (divisible)',
  POLYGON: 'Nueva área de forma libre',
  ELLIPSE: 'Nueva elipse o círculo',
}

const EVEN_DIAMETER_ERROR = 'Usa un número par: el radio se guarda en metros enteros.'
const CENTER_LIMIT_ERROR = `El centro de la elipse quedaría a más de ${MAX_SIZE_M} m: usa un diámetro menor.`
const NO_ROOM_ERROR = `No queda lugar en el piso debajo de las áreas actuales (posición máxima ${MAX_SIZE_M} m).`

interface FormValues {
  name: string
  dimA: string
  dimB: string
  height: string
  capacity: string
  unit: CapacityUnit
  warn: string
  crit: string
}

function defaults(shape: StorageShape): FormValues {
  const ellipse = shape === 'ELLIPSE'
  return { name: '', dimA: '12', dimB: '8', height: ellipse ? '2' : '4', capacity: '', unit: ellipse ? 'L' : 'KG', warn: '70', crit: '90' }
}

/** Leyenda de alertas en vivo (prototipo `legend`). */
export function ThresholdLegend({ warn, crit }: { warn: number; crit: number }) {
  const items: Array<[string, string]> = [
    ['bg-emerald-600', `Normal: menos de ${formatMeters(warn)} %`],
    ['bg-amber-500', `Amarilla: ${formatMeters(warn)} % a ${formatMeters(crit)} %`],
    ['bg-red-600', `Roja: desde ${formatMeters(crit)} %`],
  ]
  return (
    <div className="flex flex-wrap gap-3 text-xs text-muted-foreground" aria-live="polite">
      {items.map(([color, text]) => (
        <span key={text} className="inline-flex items-center gap-1.5">
          <span aria-hidden="true" className={`inline-block size-2.5 rounded-sm ${color}`} />
          {text}
        </span>
      ))}
    </div>
  )
}

function Field({
  label,
  value,
  onChange,
  error,
  required,
  inputMode,
  placeholder,
}: {
  label: string
  value: string
  onChange: (value: string) => void
  error?: string
  required?: boolean
  inputMode?: 'numeric' | 'decimal'
  placeholder?: string
}) {
  const id = useId()
  return (
    <div className="flex flex-col gap-1.5">
      <Label htmlFor={id} required={required}>
        {label}
      </Label>
      <Input
        id={id}
        value={value}
        inputMode={inputMode}
        placeholder={placeholder}
        aria-required={required || undefined}
        aria-invalid={error ? true : undefined}
        aria-describedby={error ? `${id}-error` : undefined}
        onChange={(event) => onChange(event.target.value)}
      />
      {error && (
        <p id={`${id}-error`} className="text-xs text-destructive">
          {error}
        </p>
      )}
    </div>
  )
}

export function NewAreaDialog({
  shape,
  floorName,
  origin,
  onCancel,
  onCreate,
}: {
  shape: StorageShape | null
  floorName: string
  /** Esquina superior izquierda del área nueva en el piso (debajo de la última). */
  origin: { x: number; y: number }
  onCancel: () => void
  /** Crea el área; devuelve el error del servidor o `null`. */
  onCreate: (params: CreateStorageAreaParams) => Promise<string | null>
}) {
  const [values, setValues] = useState<FormValues>(() => defaults(shape ?? 'RECT'))
  const [errors, setErrors] = useState<Partial<Record<keyof FormValues | 'thresholds', string>>>({})
  const [serverError, setServerError] = useState<string | null>(null)
  const [isSaving, setIsSaving] = useState(false)

  useEffect(() => {
    if (shape) {
      setValues(defaults(shape))
      setErrors({})
      setServerError(null)
    }
  }, [shape])

  const set = (key: keyof FormValues) => (value: string) => setValues((current) => ({ ...current, [key]: value }))
  const ellipse = shape === 'ELLIPSE'

  async function submit(event: React.FormEvent) {
    event.preventDefault()
    if (!shape) return
    const next: typeof errors = {}
    const name = values.name.trim()
    if (!name) next.name = 'Escribe el nombre del área.'
    const height = parseWholeMeters(values.height)
    if (height === null) next.height = WHOLE_METERS_ERROR
    const parsedCapacity = parseCapacity(values.capacity)
    const capacity = 'value' in parsedCapacity ? parsedCapacity.value : null
    if ('error' in parsedCapacity) next.capacity = parsedCapacity.error
    const warn = Number(values.warn.trim())
    const crit = Number(values.crit.trim())
    const thresholds = thresholdError(warn, crit)
    if (thresholds) next.thresholds = thresholds
    let a: number | null = null
    let b: number | null = null
    if (shape === 'RECT') {
      a = parseWholeMeters(values.dimA)
      b = parseWholeMeters(values.dimB)
      if (a === null) next.dimA = measureError('largo')
      if (b === null) next.dimB = measureError('ancho')
    } else if (shape === 'ELLIPSE') {
      a = parseWholeMeters(values.dimA, 2, 2 * MAX_SIZE_M)
      b = parseWholeMeters(values.dimB, 2, 2 * MAX_SIZE_M)
      if (a === null) next.dimA = Number(values.dimA) > 2 * MAX_SIZE_M ? RADIUS_ERROR : EVEN_DIAMETER_ERROR
      else if (a % 2 !== 0) next.dimA = EVEN_DIAMETER_ERROR
      if (b === null) next.dimB = Number(values.dimB) > 2 * MAX_SIZE_M ? RADIUS_ERROR : EVEN_DIAMETER_ERROR
      else if (b % 2 !== 0) next.dimB = EVEN_DIAMETER_ERROR
      // Hallazgo del /code-review: la elipse se ubica por su centro (origen + radio), que tampoco pasa de 1000 m.
      if (!next.dimA && a !== null && origin.x + a / 2 > MAX_SIZE_M) next.dimA = CENTER_LIMIT_ERROR
      if (!next.dimB && b !== null && origin.y + b / 2 > MAX_SIZE_M) next.dimB = CENTER_LIMIT_ERROR
    }
    if (origin.y > MAX_SIZE_M) next.name = NO_ROOM_ERROR
    setErrors(next)
    if (Object.keys(next).length > 0 || height === null || capacity === null) return

    const common = { name, x: origin.x, y: origin.y, height_m: height, max_capacity: capacity, capacity_unit: values.unit, warn_pct: warn, crit_pct: crit }
    const params: CreateStorageAreaParams =
      shape === 'RECT'
        ? { ...common, shape, length: a as number, width: b as number }
        : shape === 'ELLIPSE'
          ? // La elipse se ubica por su centro: el rectángulo envolvente arranca en `origin`.
            { ...common, shape, x: origin.x + (a as number) / 2, y: origin.y + (b as number) / 2, radius_x: (a as number) / 2, radius_y: (b as number) / 2 }
          : { ...common, shape, points: DEFAULT_POLYGON }

    setIsSaving(true)
    setServerError(null)
    const error = await onCreate(params)
    setIsSaving(false)
    if (error) setServerError(error)
  }

  return (
    <Dialog open={shape !== null} onOpenChange={(open) => !open && !isSaving && onCancel()}>
      <DialogContent className="sm:max-w-md">
        <form onSubmit={submit} noValidate className="flex flex-col gap-4">
          <DialogHeader>
            <DialogTitle>{shape ? TITLES[shape] : ''}</DialogTitle>
            <DialogDescription>En {floorName}. Todas las medidas en múltiplos de 1 m.</DialogDescription>
          </DialogHeader>
          <Field label="Nombre" value={values.name} onChange={set('name')} error={errors.name} required placeholder="Ej.: Bodega RESPEL" />
          {shape === 'POLYGON' ? (
            <p className="rounded-md border border-dashed border-border bg-muted/40 p-2 text-xs text-muted-foreground">
              La forma arranca con 5 vértices; después la ajustas arrastrándolos en el plano.
            </p>
          ) : (
            <div className="grid grid-cols-2 gap-3">
              <Field
                label={ellipse ? 'Diámetro horizontal (m)' : 'Largo (m)'}
                value={values.dimA}
                onChange={set('dimA')}
                error={errors.dimA}
                required
                inputMode="numeric"
              />
              <Field
                label={ellipse ? 'Diámetro vertical (m)' : 'Ancho (m)'}
                value={values.dimB}
                onChange={set('dimB')}
                error={errors.dimB}
                required
                inputMode="numeric"
              />
            </div>
          )}
          <div className="grid grid-cols-2 gap-3">
            <Field label={ellipse ? 'Profundidad (m)' : 'Alto (m)'} value={values.height} onChange={set('height')} error={errors.height} required inputMode="numeric" />
          </div>
          <div className="grid grid-cols-2 gap-3">
            <Field label="Capacidad máxima" value={values.capacity} onChange={set('capacity')} error={errors.capacity} required inputMode="decimal" placeholder="Ej.: 5000" />
            <UnitToggle value={values.unit} onChange={(unit) => setValues((current) => ({ ...current, unit }))} />
          </div>
          <div className="grid grid-cols-2 gap-3">
            <Field label="Alerta amarilla desde (%)" value={values.warn} onChange={set('warn')} required inputMode="numeric" />
            <Field label="Alerta roja desde (%)" value={values.crit} onChange={set('crit')} required inputMode="numeric" />
          </div>
          <ThresholdLegend warn={Number(values.warn) || 0} crit={Number(values.crit) || 0} />
          {errors.thresholds && <p className="text-xs text-destructive">{errors.thresholds}</p>}
          {serverError && (
            <p className="text-sm text-destructive" role="alert">
              {serverError}
            </p>
          )}
          <DialogFooter>
            <Button type="button" variant="outline" disabled={isSaving} onClick={onCancel}>
              Cancelar
            </Button>
            <Button type="submit" disabled={isSaving}>
              {isSaving ? 'Creando…' : 'Crear área'}
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  )
}
