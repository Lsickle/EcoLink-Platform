'use client'

// Spec 026 (T012, US1, FR-003, FR-007): área rectangular divisible. Celdas =
// espacios; líneas divisorias arrastrables (slider accesible con flechas);
// cotas encadenadas por fuera con el total (prototipo `drawArea` rect).
import { AreaNameLabel, Cota, LeafLabel, OverlapOutline } from './canvasPrimitives'
import {
  areaBounds,
  dimensionChain,
  SHAPE_LOCKED_MESSAGE,
  dividerLocked,
  dividerRange,
  dividersOf,
  formatMeters,
  formatQuantity,
  layoutLeaves,
  unitLabel,
} from './storageGeometry'
import type { ShapeProps } from './storageEditorTypes'

export function RectAreaShape({ area, s, X, selection, editable, tool, overlapping, onTargetDown, onTargetKey, decorateLeaf }: ShapeProps) {
  const rect = { x: 0, y: 0, w: area.length, h: area.width }
  const areaSelected = selection?.areaId === area.id
  const cells = layoutLeaves(area.root, rect)
  const dividers = dividersOf(area.root, rect)
  const { xs, ys } = dimensionChain(area.root, area.length, area.width)
  const top = X(area.y) - 14
  const top2 = X(area.y) - 34
  const left = X(area.x) - 14
  const left2 = X(area.x) - 40
  const cursor = editable && tool !== 'select' ? 'crosshair' : editable ? 'move' : 'pointer'

  return (
    <g data-area={area.id}>
      {cells.map(({ leaf, r }) => {
        const decoration = decorateLeaf?.(leaf)
        const selected = decoration?.selected ?? (areaSelected && selection?.leafUid === leaf.uid)
        const target = { kind: 'leaf' as const, areaId: area.id, leafUid: leaf.uid }
        const dims = `${formatMeters(r.w)} × ${formatMeters(r.h)} m`
        const fill = decoration?.fillClass ?? (selected ? 'fill-sky-200 dark:fill-sky-800' : 'fill-sky-50 dark:fill-sky-950')
        return (
          <g key={leaf.uid}>
            <rect
              role="button"
              tabIndex={0}
              aria-label={`Espacio ${leaf.name}, ${dims}${decoration?.label ? `, ${decoration.label}` : ''}`}
              aria-pressed={selected}
              data-space-id={leaf.spaceId ?? undefined}
              data-highlighted={decoration?.highlighted || undefined}
              x={X(area.x + r.x)}
              y={X(area.y + r.y)}
              width={r.w * s}
              height={r.h * s}
              strokeWidth={decoration?.highlighted ? 4 : decoration?.selected ? 3 : 1}
              className={`${fill} ${decoration?.highlighted ? 'stroke-sky-600 dark:stroke-sky-400' : decoration?.selected ? 'stroke-sky-700 dark:stroke-sky-300' : 'stroke-primary'} focus:outline-none focus-visible:stroke-sky-600 focus-visible:stroke-[3]`}
              style={{ cursor }}
              onPointerDown={(event) => onTargetDown(event, target)}
              onKeyDown={(event) => onTargetKey(event, target)}
            >
              {/* Nombre completo como tooltip: la etiqueta se recorta al ancho de la celda. */}
              <title>{leaf.name}</title>
            </rect>
            <LeafLabel
              cx={X(area.x + r.x + r.w / 2)}
              cy={X(area.y + r.y + r.h / 2)}
              w={r.w * s}
              h={r.h * s}
              lines={[leaf.name, ...(decoration?.lines ?? [dims, `${formatQuantity(leaf.capacity)} ${unitLabel(leaf.unit)}`])]}
            />
          </g>
        )
      })}
      <rect
        x={X(area.x)}
        y={X(area.y)}
        width={area.length * s}
        height={area.width * s}
        fill="none"
        strokeWidth={areaSelected ? 3 : 2}
        className="stroke-primary"
        pointerEvents="none"
      />
      {dividers.map(({ dir, at, r, path, split }) => {
        const [x1, y1, x2, y2] = dir === 'V' ? [at, r.y, at, r.y + r.h] : [r.x, at, r.x + r.w, at]
        const selected = areaSelected && selection?.dividerPath === path
        const target = { kind: 'divider' as const, areaId: area.id, path }
        const { lo, hi } = dividerRange(split, r)
        // FR-009: si toca un espacio con residuos, la línea queda fija (se puede seleccionar, no mover).
        const locked = dividerLocked(split, r)
        return (
          <g key={`d-${path}`}>
            <line
              x1={X(area.x + x1)}
              y1={X(area.y + y1)}
              x2={X(area.x + x2)}
              y2={X(area.y + y2)}
              strokeWidth={selected ? 4 : 2.5}
              className={selected ? 'stroke-sky-600 dark:stroke-sky-400' : 'stroke-primary'}
              pointerEvents="none"
            />
            {editable && (
              <line
                role="slider"
                tabIndex={0}
                aria-label={dir === 'V' ? 'Línea vertical' : 'Línea horizontal'}
                aria-orientation={dir === 'V' ? 'horizontal' : 'vertical'}
                aria-valuemin={lo}
                aria-valuemax={hi}
                aria-valuenow={at}
                aria-valuetext={`${formatMeters(at)} m`}
                aria-disabled={locked || undefined}
                x1={X(area.x + x1)}
                y1={X(area.y + y1)}
                x2={X(area.x + x2)}
                y2={X(area.y + y2)}
                stroke="transparent"
                strokeWidth={14}
                className="focus:outline-none focus-visible:stroke-sky-500/40"
                style={{ cursor: locked ? 'not-allowed' : dir === 'V' ? 'ew-resize' : 'ns-resize' }}
                onPointerDown={(event) => onTargetDown(event, target)}
                onKeyDown={(event) => onTargetKey(event, target)}
              >
                {locked && <title>{SHAPE_LOCKED_MESSAGE}</title>}
              </line>
            )}
          </g>
        )
      })}
      {xs.slice(0, -1).map((value, i) => (
        <Cota key={`cx-${i}`} x1={X(area.x + value)} y1={top} x2={X(area.x + xs[i + 1])} y2={top} label={formatMeters(xs[i + 1] - value)} side="top" />
      ))}
      {xs.length > 2 && <Cota x1={X(area.x)} y1={top2} x2={X(area.x + area.length)} y2={top2} label={`${formatMeters(area.length)} m`} side="top" />}
      {ys.slice(0, -1).map((value, i) => (
        <Cota key={`cy-${i}`} x1={left} y1={X(area.y + value)} x2={left} y2={X(area.y + ys[i + 1])} label={formatMeters(ys[i + 1] - value)} side="left" />
      ))}
      {ys.length > 2 && <Cota x1={left2} y1={X(area.y)} x2={left2} y2={X(area.y + area.width)} label={`${formatMeters(area.width)} m`} side="left" />}
      <AreaNameLabel x={X(area.x)} y={X(area.y + area.width)} name={area.name} />
      {overlapping && <OverlapOutline bounds={areaBounds(area)} X={X} />}
    </g>
  )
}
