'use client'

// Spec 026 (T013, US2-1/US2-2, FR-007): forma libre. Medida de cada lado por
// fuera; con el área seleccionada y permiso, vértices arrastrables (cuadros) y
// "+" en la mitad de cada lado para agregar un vértice (prototipo `drawArea` poly).
import { AreaNameLabel, HANDLE_ACTIVE_CLASS, HANDLE_CLASS, LeafLabel, OverlapOutline } from './canvasPrimitives'
import { areaBounds, formatMeters, formatQuantity, polygonArea, unitLabel } from './storageGeometry'
import type { ShapeProps } from './storageEditorTypes'

export function PolygonAreaShape({ area, s, X, selection, editable, overlapping, onTargetDown, onTargetKey, decorateLeaf }: ShapeProps) {
  const leaf = area.root.type === 'leaf' ? area.root : null
  const decoration = leaf ? decorateLeaf?.(leaf) : undefined
  const selected = decoration?.selected ?? selection?.areaId === area.id
  // FR-009 (revisión de seguridad): con residuos la forma no cambia; sin asas, solo se traslada el área.
  const shapeEditable = editable && selected && !leaf?.hasStock
  const b = areaBounds(area)
  const cx = (b.x1 + b.x2) / 2
  const cy = (b.y1 + b.y2) / 2
  const m2 = polygonArea(area.points)
  const target = { kind: 'leaf' as const, areaId: area.id, leafUid: leaf?.uid ?? '' }
  const points = area.points.map(([x, y]) => `${X(area.x + x)},${X(area.y + y)}`).join(' ')

  return (
    <g data-area={area.id}>
      <polygon
        role="button"
        tabIndex={0}
        aria-label={`Área ${area.name}, forma libre de ${formatMeters(m2)} m²${decoration?.label ? `, ${decoration.label}` : ''}`}
        aria-pressed={selected}
        points={points}
        strokeWidth={decoration?.highlighted ? 4 : selected ? 3 : 2}
        strokeLinejoin="round"
        data-space-id={leaf?.spaceId ?? undefined}
        data-highlighted={decoration?.highlighted || undefined}
        className={`${decoration?.fillClass ?? (selected ? 'fill-sky-200 dark:fill-sky-800' : 'fill-emerald-50 dark:fill-emerald-950')} ${decoration?.highlighted ? 'stroke-sky-600 dark:stroke-sky-400' : 'stroke-primary'} focus:outline-none focus-visible:stroke-sky-600`}
        style={{ cursor: editable ? 'move' : 'pointer' }}
        onPointerDown={(event) => onTargetDown(event, target)}
        onKeyDown={(event) => onTargetKey(event, target)}
      >
        <title>{area.name}</title>
      </polygon>
      <LeafLabel
        cx={X(cx)}
        cy={X(cy)}
        w={(b.x2 - b.x1) * s}
        h={(b.y2 - b.y1) * s}
        lines={[area.name, ...(decoration?.lines ?? [`${formatMeters(m2)} m²`, leaf ? `${formatQuantity(leaf.capacity)} ${unitLabel(leaf.unit)}` : ''])]}
      />
      {area.points.map(([x, y], i) => {
        const [x2, y2] = area.points[(i + 1) % area.points.length]
        const length = Math.hypot(x2 - x, y2 - y)
        const mx = area.x + (x + x2) / 2
        const my = area.y + (y + y2) / 2
        // Normal del lado, hacia afuera del centro del área.
        const nx = (y2 - y) / (length || 1)
        const ny = -(x2 - x) / (length || 1)
        const out = (mx - cx) * nx + (my - cy) * ny >= 0 ? 1 : -1
        const mid = { kind: 'mid' as const, areaId: area.id, index: i }
        return (
          <g key={`side-${i}`}>
            <text
              x={X(mx) + nx * out * 14}
              y={X(my) + ny * out * 14 + 4}
              textAnchor="middle"
              aria-hidden="true"
              pointerEvents="none"
              className="fill-muted-foreground font-mono text-[11px]"
            >
              {`${formatMeters(length)} m`}
            </text>
            {shapeEditable && (
              <g
                role="button"
                tabIndex={0}
                aria-label={`Agregar vértice en el lado ${i + 1}`}
                style={{ cursor: 'copy' }}
                className="focus:outline-none [&:focus-visible>circle]:stroke-[3]"
                onPointerDown={(event) => onTargetDown(event, mid)}
                onKeyDown={(event) => onTargetKey(event, mid)}
              >
                <circle cx={X(mx)} cy={X(my)} r={7} strokeDasharray="2 2" className={HANDLE_CLASS} />
                <text x={X(mx)} y={X(my) + 4} textAnchor="middle" pointerEvents="none" className="fill-sky-600 text-[11px] dark:fill-sky-400">
                  +
                </text>
              </g>
            )}
          </g>
        )
      })}
      {shapeEditable &&
        area.points.map(([x, y], i) => {
          const vertex = { kind: 'vertex' as const, areaId: area.id, index: i }
          const active = selection?.vertex === i
          return (
            <rect
              key={`v-${i}`}
              role="button"
              tabIndex={0}
              aria-label={`Vértice ${i + 1} en (${x}, ${y}) m`}
              aria-pressed={active}
              x={X(area.x + x) - 6}
              y={X(area.y + y) - 6}
              width={12}
              height={12}
              rx={3}
              strokeWidth={2}
              className={active ? HANDLE_ACTIVE_CLASS : HANDLE_CLASS}
              style={{ cursor: 'move' }}
              onPointerDown={(event) => onTargetDown(event, vertex)}
              onKeyDown={(event) => onTargetKey(event, vertex)}
            />
          )
        })}
      {/* Más abajo que en las otras formas: la medida del lado inferior va justo debajo del borde. */}
      <AreaNameLabel x={X(b.x1)} y={X(b.y2)} name={area.name} offset={32} />
      {overlapping && <OverlapOutline bounds={b} X={X} />}
    </g>
  )
}
