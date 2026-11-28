'use client'

// Spec 026 (T012/T014, US3, FR-004/FR-008): panel derecho. Sin selección,
// resumen del piso; con un área, sus medidas; con un espacio, su alto,
// capacidad, unidad y umbrales (amarillo < rojo ≤ 100); con una línea, quitarla;
// en formas libres, quitar el vértice seleccionado (prototipo `renderRight`).
// Cada campo se confirma al salir o con Enter; si no es válido se queda con su
// mensaje y el borrador no cambia.
import { useEffect, useId, useState } from 'react'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import type { CapacityUnit } from 'app/features/admin/storageLayoutTypes'
import {
  MAX_SIZE_M,
  SHAPE_LOCKED_MESSAGE,
  dividerLocked,
  formatMeters,
  formatQuantity,
  unitLabel,
  layoutLeaves,
  leavesOf,
  nodeAt,
  rectAt,
  spaceArea,
  thresholdError,
  type AreaDraft,
  type DraftLeaf,
} from './storageGeometry'
import type { Selection } from './storageEditorTypes'

// Revisión de seguridad (FR-009): con residuos la forma queda fija; solo se traslada el área completa.
export const STOCK_NOTE = `${SHAPE_LOCKED_MESSAGE} Tampoco se puede dividir, unir, cambiar de unidad, bajar su alto ni eliminar; sí se puede trasladar el área completa.`

/** Entero entre `min` y `max` (límite técnico de 1000 m) o `null`. */
export function parseWholeMeters(raw: string, min = 1, max = MAX_SIZE_M): number | null {
  const value = Number(raw.trim())
  return Number.isInteger(value) && value >= min && value <= max ? value : null
}

/** Mensaje del backend para largo y ancho fuera de rango. */
export function measureError(label: 'largo' | 'ancho'): string {
  return `El ${label} debe estar entre 1 y ${MAX_SIZE_M} m, en metros enteros.`
}

export const RADIUS_ERROR = `Usa un número par entre 2 y ${2 * MAX_SIZE_M} m: el radio se guarda en metros enteros (máximo ${MAX_SIZE_M} m).`

/** FR-009: la capacidad no puede quedar por debajo de lo almacenado. */
export function storedError(leaf: Pick<DraftLeaf, 'stored' | 'unit'>, capacity: number): string | null {
  return capacity < leaf.stored ? `La capacidad no puede quedar por debajo de lo almacenado (${formatQuantity(leaf.stored)} ${unitLabel(leaf.unit)}).` : null
}

export const CAPACITY_ERROR = 'La capacidad debe ser mayor que 0.'
/** Tope del servidor (numeric(14,3)). */
export const CAPACITY_MAX = 99_999_999_999
export const CAPACITY_MAX_ERROR = 'La capacidad no puede pasar de 99.999.999.999.'
export const CAPACITY_FORMAT_ERROR = 'Escribe la capacidad con punto de miles y coma decimal (p. ej. 20.000 o 1.000,5), con hasta 3 decimales.'

// Convención colombiana: "20.000" o "20000", con coma decimal opcional de 1 a 3 cifras.
const CAPACITY_PATTERN = /^(\d{1,3}(\.\d{3})+|\d+)(,\d{1,3})?$/

/**
 * Hallazgo del /code-review (FR-004): el punto es de miles y la coma decimal
 * ("20.000" → 20000, "1.000,5" → 1000.5). Lo ambiguo ("20.5", "1,000.5") se
 * rechaza en vez de adivinar.
 */
export function parseCapacity(raw: string): { value: number } | { error: string } {
  const text = raw.trim()
  if (text === '' || /^[0.,]+$/.test(text)) return { error: CAPACITY_ERROR }
  if (!CAPACITY_PATTERN.test(text)) return { error: CAPACITY_FORMAT_ERROR }
  const value = Number(text.replace(/\./g, '').replace(',', '.'))
  if (!(value > 0)) return { error: CAPACITY_ERROR }
  if (value > CAPACITY_MAX) return { error: CAPACITY_MAX_ERROR }
  return { value }
}

/** Capacidad en el mismo formato que se escribe ("20.000", "1.000,5"). */
export function capacityInputValue(value: number): string {
  return new Intl.NumberFormat('es-CO', { maximumFractionDigits: 3, useGrouping: true }).format(value)
}
export const WHOLE_METERS_ERROR = `Usa un número entero de metros (entre 1 y ${MAX_SIZE_M}).`

const NOTE_CLASS = 'rounded-md border border-dashed border-border bg-muted/40 p-2 text-xs text-muted-foreground'

/** Campo que confirma al salir o con Enter; `onCommit` devuelve el error o `null`. */
export function CommitField({
  label,
  value,
  onCommit,
  disabled,
  inputMode,
}: {
  label: string
  value: string
  onCommit: (raw: string) => string | null
  disabled?: boolean
  inputMode?: 'numeric' | 'decimal' | 'text'
}) {
  const id = useId()
  const [draft, setDraft] = useState(value)
  const [error, setError] = useState<string | null>(null)

  useEffect(() => {
    setDraft(value)
    setError(null)
  }, [value])

  function commit() {
    if (draft === value) {
      setError(null)
      return
    }
    setError(onCommit(draft))
  }

  return (
    <div className="flex flex-col gap-1.5">
      <Label htmlFor={id} className="text-xs text-muted-foreground">
        {label}
      </Label>
      <Input
        id={id}
        value={draft}
        disabled={disabled}
        inputMode={inputMode}
        aria-invalid={error ? true : undefined}
        aria-describedby={error ? `${id}-error` : undefined}
        onChange={(event) => setDraft(event.target.value)}
        onBlur={commit}
        onKeyDown={(event) => {
          if (event.key === 'Enter') {
            event.preventDefault()
            commit()
          }
        }}
      />
      {error && (
        <p id={`${id}-error`} className="text-xs text-destructive">
          {error}
        </p>
      )}
    </div>
  )
}

/** Unidad de capacidad: kg o litros, nunca ambas (Clarification 6). Dos opciones: segmentado en vez de lista. */
export function UnitToggle({ value, onChange, disabled }: { value: CapacityUnit; onChange: (unit: CapacityUnit) => void; disabled?: boolean }) {
  const options: Array<[CapacityUnit, string]> = [
    ['KG', 'kg'],
    ['L', 'litros'],
  ]
  return (
    <div className="flex flex-col gap-1.5">
      <span className="text-xs font-medium text-muted-foreground" aria-hidden="true">
        Unidad
      </span>
      <div role="radiogroup" aria-label="Unidad" className="inline-flex h-8 overflow-hidden rounded-lg border border-border">
        {options.map(([unit, label]) => (
          <button
            key={unit}
            type="button"
            role="radio"
            aria-checked={value === unit}
            disabled={disabled}
            onClick={() => onChange(unit)}
            className="flex-1 px-3 text-sm transition-colors aria-checked:bg-primary aria-checked:text-primary-foreground disabled:cursor-not-allowed disabled:opacity-50"
          >
            {label}
          </button>
        ))}
      </div>
    </div>
  )
}

function Facts({ rows }: { rows: Array<[string, string]> }) {
  return (
    <dl className="grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 text-sm tabular-nums">
      {rows.map(([term, value]) => (
        <div key={term} className="contents">
          <dt className="text-muted-foreground">{term}</dt>
          <dd className="text-right font-mono text-[13px] whitespace-nowrap">{value}</dd>
        </div>
      ))}
    </dl>
  )
}

function storedRow(leaf: DraftLeaf): Array<[string, string]> {
  return leaf.stored > 0 ? [['Almacenado', `${formatQuantity(leaf.stored)} ${unitLabel(leaf.unit)}`]] : []
}

function SectionTitle({ children }: { children: React.ReactNode }) {
  return <h3 className="text-xs font-semibold tracking-wide text-muted-foreground uppercase">{children}</h3>
}

export interface PanelActions {
  renameArea: (raw: string) => string | null
  resizeRect: (dim: 'length' | 'width', raw: string) => string | null
  setDiameter: (axis: 'rx' | 'ry', raw: string) => string | null
  changeLeaf: (leafUid: string, patch: Partial<DraftLeaf>) => string | null
  removeDivider: () => void
  removeVertex: () => void
  deleteArea: () => void
}

/** Capacidad, unidad y umbrales del espacio (T014). */
function CapacityFields({ leaf, editable, actions, heightLabel }: { leaf: DraftLeaf; editable: boolean; actions: PanelActions; heightLabel: string }) {
  const change = (patch: Partial<DraftLeaf>) => actions.changeLeaf(leaf.uid, patch)
  return (
    <div className="flex flex-col gap-3">
      <CommitField
        label={heightLabel}
        value={String(leaf.heightM)}
        inputMode="numeric"
        disabled={!editable}
        onCommit={(raw) => {
          const value = parseWholeMeters(raw)
          return value === null ? WHOLE_METERS_ERROR : change({ heightM: value })
        }}
      />
      <div className="grid grid-cols-2 items-end gap-2">
        <CommitField
          label="Capacidad máxima"
          value={capacityInputValue(leaf.capacity)}
          inputMode="decimal"
          disabled={!editable}
          onCommit={(raw) => {
            const parsed = parseCapacity(raw)
            if ('error' in parsed) return parsed.error
            return storedError(leaf, parsed.value) ?? change({ capacity: parsed.value })
          }}
        />
        <UnitToggle value={leaf.unit} disabled={!editable || leaf.hasStock} onChange={(unit) => change({ unit })} />
      </div>
      <div className="grid grid-cols-2 items-end gap-2">
        <CommitField
          label="Alerta amarilla desde (%)"
          value={String(leaf.warnPct)}
          inputMode="numeric"
          disabled={!editable}
          onCommit={(raw) => {
            const value = Number(raw.trim())
            return thresholdError(value, leaf.critPct) ?? change({ warnPct: value })
          }}
        />
        <CommitField
          label="Alerta roja desde (%)"
          value={String(leaf.critPct)}
          inputMode="numeric"
          disabled={!editable}
          onCommit={(raw) => {
            const value = Number(raw.trim())
            return thresholdError(leaf.warnPct, value) ?? change({ critPct: value })
          }}
        />
      </div>
      <p className="text-xs text-muted-foreground">La amarilla va por debajo de la roja, y la roja llega como máximo a 100 %.</p>
    </div>
  )
}

export function SpacePropertiesPanel({
  area,
  selection,
  editable,
  summary,
  actions,
}: {
  area: AreaDraft | null
  selection: Selection | null
  editable: boolean
  summary: { floorName: string; areas: number; spaces: number; surface: number; overlaps: number } | null
  actions: PanelActions
}) {
  if (!area || !selection) {
    return (
      <div className="flex flex-col gap-3">
        <p className={NOTE_CLASS}>
          Selecciona un área o un espacio del plano para ver sus medidas y capacidad.
          {editable && ' Las áreas rectangulares se dividen con las herramientas de la barra; las de forma libre se ajustan arrastrando sus vértices.'}
        </p>
        {summary && (
          <Facts
            rows={[
              [`Áreas en ${summary.floorName}`, String(summary.areas)],
              ['Espacios de almacenamiento', String(summary.spaces)],
              ['Superficie total', `${formatMeters(summary.surface)} m²`],
            ]}
          />
        )}
        {summary && summary.overlaps > 0 && (
          <p className="rounded-md border border-amber-500/60 bg-amber-500/10 p-2 text-xs">
            Hay áreas superpuestas (borde punteado ámbar). Se permiten, por ejemplo para niveles de estantería.
          </p>
        )}
      </div>
    )
  }

  const leaves = leavesOf(area.root)
  const areaHasStock = leaves.some((leaf) => leaf.hasStock)
  const kindTitle = area.shape === 'RECT' ? 'Área rectangular' : area.shape === 'ELLIPSE' ? 'Elipse' : 'Forma libre'

  const header = (
    <>
      <SectionTitle>{kindTitle}</SectionTitle>
      <CommitField label="Nombre del área" value={area.name} disabled={!editable} onCommit={actions.renameArea} />
    </>
  )

  const footer = editable && (
    <div className="flex flex-col gap-2 border-t border-dashed border-border pt-3">
      <Button variant="destructive" size="sm" disabled={areaHasStock} onClick={actions.deleteArea}>
        Eliminar área
      </Button>
      {areaHasStock && <p className="text-xs text-muted-foreground">El área tiene residuos almacenados: no se puede eliminar.</p>}
    </div>
  )

  if (area.shape !== 'RECT') {
    const leaf = area.root.type === 'leaf' ? area.root : null
    const m2 = spaceArea(area)
    return (
      <div className="flex flex-col gap-3">
        {header}
        {area.shape === 'ELLIPSE' && (
          <div className="grid grid-cols-2 items-end gap-2">
            <CommitField label="Diámetro horizontal (m)" value={String(area.rx * 2)} inputMode="numeric" disabled={!editable || Boolean(leaf?.hasStock)} onCommit={(raw) => actions.setDiameter('rx', raw)} />
            <CommitField label="Diámetro vertical (m)" value={String(area.ry * 2)} inputMode="numeric" disabled={!editable || Boolean(leaf?.hasStock)} onCommit={(raw) => actions.setDiameter('ry', raw)} />
          </div>
        )}
        <Facts
          rows={[
            ...(area.shape === 'ELLIPSE' ? [['Diámetros', `${formatMeters(area.rx * 2)} × ${formatMeters(area.ry * 2)} m`] as [string, string]] : []),
            ['Superficie', `${formatMeters(m2)} m²`],
            ['Volumen', `${formatMeters(m2 * (leaf?.heightM ?? 0))} m³`],
            ...(area.shape === 'POLYGON' ? [['Vértices', String(area.points.length)] as [string, string]] : []),
            ...(leaf ? storedRow(leaf) : []),
          ]}
        />
        {leaf?.hasStock && <p className={NOTE_CLASS}>{STOCK_NOTE}</p>}
        {leaf && <CapacityFields leaf={leaf} editable={editable} actions={actions} heightLabel="Alto o profundidad (m)" />}
        {area.shape === 'POLYGON' && editable && !leaf?.hasStock && (
          <>
            <p className={NOTE_CLASS}>
              Arrastra los vértices (cuadros) y usa los círculos <b>+</b> para agregar un vértice en la mitad de un lado. Todo se ajusta a 1 m.
            </p>
            <Button variant="outline" size="sm" disabled={selection.vertex === undefined || area.points.length <= 3} onClick={actions.removeVertex}>
              Quitar el vértice seleccionado
            </Button>
          </>
        )}
        {footer}
      </div>
    )
  }

  const divider = selection.dividerPath !== undefined ? nodeAt(area.root, selection.dividerPath) : null
  const dividerRect = selection.dividerPath !== undefined ? rectAt(area.root, selection.dividerPath, { x: 0, y: 0, w: area.length, h: area.width }) : null
  const cell = selection.leafUid ? layoutLeaves(area.root, { x: 0, y: 0, w: area.length, h: area.width }).find((c) => c.leaf.uid === selection.leafUid) : undefined

  return (
    <div className="flex flex-col gap-3">
      {header}
      <div className="grid grid-cols-2 items-end gap-2">
        <CommitField label="Largo (m)" value={String(area.length)} inputMode="numeric" disabled={!editable} onCommit={(raw) => actions.resizeRect('length', raw)} />
        <CommitField label="Ancho (m)" value={String(area.width)} inputMode="numeric" disabled={!editable} onCommit={(raw) => actions.resizeRect('width', raw)} />
      </div>
      {divider && divider.type === 'split' ? (
        <div className="flex flex-col gap-2 border-t border-dashed border-border pt-3">
          <SectionTitle>Línea divisoria</SectionTitle>
          <Facts
            rows={[
              ['Orientación', divider.dir === 'V' ? 'Vertical' : 'Horizontal'],
              ['Posición', `${formatMeters(divider.at)} m`],
            ]}
          />
          {dividerRect && dividerLocked(divider, dividerRect) && <p className={NOTE_CLASS}>{SHAPE_LOCKED_MESSAGE} La línea toca un espacio con residuos y queda fija.</p>}
          {editable && (
            <Button variant="destructive" size="sm" disabled={leavesOf(divider).some((leaf) => leaf.hasStock)} onClick={actions.removeDivider}>
              Quitar línea (une los dos espacios)
            </Button>
          )}
        </div>
      ) : cell ? (
        <div className="flex flex-col gap-3 border-t border-dashed border-border pt-3">
          <SectionTitle>Espacio seleccionado</SectionTitle>
          <CommitField
            label="Nombre del espacio"
            value={cell.leaf.name}
            disabled={!editable}
            onCommit={(raw) => (raw.trim() === '' ? 'Escribe el nombre del espacio.' : actions.changeLeaf(cell.leaf.uid, { name: raw.trim() }))}
          />
          <Facts
            rows={[
              ['Largo × ancho', `${formatMeters(cell.r.w)} × ${formatMeters(cell.r.h)} m`],
              ['Superficie', `${formatMeters(cell.r.w * cell.r.h)} m²`],
              ['Volumen', `${formatMeters(cell.r.w * cell.r.h * cell.leaf.heightM)} m³`],
              ...storedRow(cell.leaf),
            ]}
          />
          {cell.leaf.hasStock && <p className={NOTE_CLASS}>{STOCK_NOTE}</p>}
          <CapacityFields leaf={cell.leaf} editable={editable} actions={actions} heightLabel="Alto (m)" />
          {editable && <p className={NOTE_CLASS}>Para cambiar el largo o el ancho de este espacio, arrastra sus líneas divisorias en el plano.</p>}
        </div>
      ) : (
        <p className={NOTE_CLASS}>Haz clic en un espacio para editar su capacidad, o en una línea para moverla o quitarla.</p>
      )}
      {footer}
    </div>
  )
}
