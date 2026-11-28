'use client'

// Spec 026 (T012, FR-007): piezas SVG del lienzo portadas del prototipo
// (`cota`, `handle`, `leafLabel`). Los controles interactivos (asas, "+")
// usan el color de acento (sky) para distinguirse del dibujo de solo lectura.
import { useId } from 'react'
import type { Bounds } from './storageGeometry'

export const COTA_CLASS = 'stroke-muted-foreground'
export const COTA_TEXT_CLASS = 'fill-muted-foreground font-mono text-[11px]'

/** Línea de cota con marcas en los extremos; `side` = arriba (horizontal) o izquierda (vertical). */
export function Cota({ x1, y1, x2, y2, label, side }: { x1: number; y1: number; x2: number; y2: number; label: string; side: 'top' | 'left' }) {
  const t = 5
  return (
    <g aria-hidden="true" pointerEvents="none">
      <line x1={x1} y1={y1} x2={x2} y2={y2} className={COTA_CLASS} strokeWidth={1} />
      {side === 'top' ? (
        <>
          <line x1={x1} y1={y1 - t} x2={x1} y2={y1 + t} className={COTA_CLASS} />
          <line x1={x2} y1={y2 - t} x2={x2} y2={y2 + t} className={COTA_CLASS} />
          <text x={(x1 + x2) / 2} y={y1 - 4} textAnchor="middle" className={COTA_TEXT_CLASS}>
            {label}
          </text>
        </>
      ) : (
        <>
          <line x1={x1 - t} y1={y1} x2={x1 + t} y2={y1} className={COTA_CLASS} />
          <line x1={x2 - t} y1={y2} x2={x2 + t} y2={y2} className={COTA_CLASS} />
          <text x={x1 - 5} y={(y1 + y2) / 2 + 4} textAnchor="end" className={COTA_TEXT_CLASS}>
            {label}
          </text>
        </>
      )}
    </g>
  )
}

/** Ancho medio por carácter: nombre (12,5 px seminegrita) y líneas secundarias (11 px monoespaciada). */
export const NAME_CHAR_PX = 7.5
export const DETAIL_CHAR_PX = 6.7
const LABEL_PADDING_PX = 8
const LINE_HEIGHT_PX = 15

/** Recorta `text` con "…" para que quepa en `width` px; vacío si no cabe ni un carácter y el "…". */
export function fitText(text: string, width: number, charPx: number): string {
  const maxChars = Math.floor((width - LABEL_PADDING_PX) / charPx)
  if (maxChars >= text.length) return text
  if (maxChars < 2) return ''
  return `${text.slice(0, maxChars - 1).trimEnd()}…`
}

/**
 * Textos centrados de un espacio (spec 026 FR-007): el nombre se recorta al
 * ancho de la celda con "…" (el nombre completo va en el `<title>` de la forma);
 * las medidas y la capacidad solo si caben. Además, un `clipPath` por celda
 * garantiza que nada se monte sobre la vecina (bug visto con zoom al 55 %).
 */
export function LeafLabel({ cx, cy, lines, w, h }: { cx: number; cy: number; lines: string[]; w: number; h: number }) {
  const clipId = `leaf-clip-${useId().replace(/[^a-zA-Z0-9_-]/g, '')}`
  if (w < 30 || h < 18) return null
  const [name, ...details] = lines.filter((line) => line !== '')
  const showDetails = w >= 80 && h >= (details.length + 1) * LINE_HEIGHT_PX + 10
  const fitted = [fitText(name ?? '', w, NAME_CHAR_PX), ...(showDetails ? details.map((line) => fitText(line, w, DETAIL_CHAR_PX)) : [])].filter(
    (line) => line !== ''
  )
  if (fitted.length === 0) return null
  return (
    <g aria-hidden="true" pointerEvents="none">
      <clipPath id={clipId}>
        <rect x={cx - w / 2} y={cy - h / 2} width={w} height={h} />
      </clipPath>
      <g clipPath={`url(#${clipId})`}>
        {fitted.map((text, i) => (
          <text
            key={i}
            x={cx}
            y={cy + (i - (fitted.length - 1) / 2) * LINE_HEIGHT_PX + 4}
            textAnchor="middle"
            className={i === 0 ? 'fill-foreground text-[12.5px] font-semibold' : 'fill-muted-foreground font-mono text-[11px]'}
          >
            {text}
          </text>
        ))}
      </g>
    </g>
  )
}

/** Nombre del área bajo su rectángulo envolvente. */
export function AreaNameLabel({ x, y, name, offset = 16 }: { x: number; y: number; name: string; offset?: number }) {
  return (
    <text x={x} y={y + offset} aria-hidden="true" pointerEvents="none" className="fill-foreground text-[12px] font-semibold">
      {name}
    </text>
  )
}

/** Edge case "áreas superpuestas": se permiten, pero se marcan con borde punteado ámbar. */
export function OverlapOutline({ bounds, X }: { bounds: Bounds; X: (m: number) => number }) {
  return (
    <rect
      x={X(bounds.x1) - 4}
      y={X(bounds.y1) - 4}
      width={X(bounds.x2) - X(bounds.x1) + 8}
      height={X(bounds.y2) - X(bounds.y1) + 8}
      fill="none"
      strokeDasharray="6 4"
      strokeWidth={2}
      className="stroke-amber-500"
      pointerEvents="none"
    >
      <title>Se superpone con otra área del piso</title>
    </rect>
  )
}

export const HANDLE_CLASS = 'fill-background stroke-sky-600 dark:stroke-sky-400 focus:outline-none focus-visible:stroke-[3]'
export const HANDLE_ACTIVE_CLASS = 'fill-sky-600 stroke-sky-600 dark:fill-sky-400 dark:stroke-sky-400'
