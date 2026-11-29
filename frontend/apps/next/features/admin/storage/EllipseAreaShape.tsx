'use client'

// Spec 026 (T013, US2-3, FR-007): elipse o círculo con sus dos diámetros como
// cotas; con el área seleccionada y permiso, asas de radio horizontal y vertical
// (prototipo `drawArea` ellipse). En el borrador `x`/`y` es el centro.
import { AreaNameLabel, Cota, HANDLE_CLASS, LeafLabel, OverlapOutline } from './canvasPrimitives'
import { areaBounds, formatMeters, formatQuantity, unitLabel } from './storageGeometry'
import type { ShapeProps } from './storageEditorTypes'

export function EllipseAreaShape({ area, s, X, selection, editable, overlapping, onTargetDown, onTargetKey, decorateLeaf }: ShapeProps) {
  const leaf = area.root.type === 'leaf' ? area.root : null
  const decoration = leaf ? decorateLeaf?.(leaf) : undefined
  const selected = decoration?.selected ?? selection?.areaId === area.id
  // FR-009 (revisión de seguridad): con residuos la forma no cambia; sin asas, solo se traslada el área.
  const shapeEditable = editable && selected && !leaf?.hasStock
  const target = { kind: 'leaf' as const, areaId: area.id, leafUid: leaf?.uid ?? '' }
  const dims = `${formatMeters(area.rx * 2)} × ${formatMeters(area.ry * 2)} m`
  const b = areaBounds(area)

  const handle = (axis: 'rx' | 'ry', hx: number, hy: number) => {
    const radius = { kind: 'radius' as const, areaId: area.id, axis }
    return (
      <rect
        role="slider"
        tabIndex={0}
        aria-label={axis === 'rx' ? 'Radio horizontal' : 'Radio vertical'}
        aria-valuemin={1}
        aria-valuenow={area[axis]}
        aria-valuetext={`${formatMeters(area[axis])} m`}
        x={hx - 6}
        y={hy - 6}
        width={12}
        height={12}
        rx={3}
        strokeWidth={2}
        className={HANDLE_CLASS}
        style={{ cursor: axis === 'rx' ? 'ew-resize' : 'ns-resize' }}
        onPointerDown={(event) => onTargetDown(event, radius)}
        onKeyDown={(event) => onTargetKey(event, radius)}
      />
    )
  }

  return (
    <g data-area={area.id}>
      <ellipse
        role="button"
        tabIndex={0}
        aria-label={`Área ${area.name}, elipse de ${dims}${decoration?.label ? `, ${decoration.label}` : ''}`}
        aria-pressed={selected}
        cx={X(area.x)}
        cy={X(area.y)}
        rx={area.rx * s}
        ry={area.ry * s}
        strokeWidth={decoration?.highlighted ? 4 : selected ? 3 : 2}
        data-space-id={leaf?.spaceId ?? undefined}
        data-highlighted={decoration?.highlighted || undefined}
        className={`${decoration?.fillClass ?? (selected ? 'fill-sky-200 dark:fill-sky-800' : 'fill-emerald-50 dark:fill-emerald-950')} ${decoration?.highlighted ? 'stroke-sky-600 dark:stroke-sky-400' : 'stroke-primary'} focus:outline-none focus-visible:stroke-sky-600`}
        style={{ cursor: editable ? 'move' : 'pointer' }}
        onPointerDown={(event) => onTargetDown(event, target)}
        onKeyDown={(event) => onTargetKey(event, target)}
      >
        <title>{area.name}</title>
      </ellipse>
      <LeafLabel
        cx={X(area.x)}
        cy={X(area.y)}
        w={area.rx * 2 * s}
        h={area.ry * 2 * s}
        lines={[area.name, ...(decoration?.lines ?? [dims, leaf ? `${formatQuantity(leaf.capacity)} ${unitLabel(leaf.unit)}` : ''])]}
      />
      <Cota x1={X(b.x1)} y1={X(b.y1) - 14} x2={X(b.x2)} y2={X(b.y1) - 14} label={`${formatMeters(area.rx * 2)} m`} side="top" />
      <Cota x1={X(b.x1) - 14} y1={X(b.y1)} x2={X(b.x1) - 14} y2={X(b.y2)} label={`${formatMeters(area.ry * 2)} m`} side="left" />
      {shapeEditable && (
        <>
          {handle('rx', X(area.x + area.rx), X(area.y))}
          {handle('ry', X(area.x), X(area.y + area.ry))}
        </>
      )}
      <AreaNameLabel x={X(b.x1)} y={X(b.y2)} name={area.name} />
      {overlapping && <OverlapOutline bounds={b} X={X} />}
    </g>
  )
}
