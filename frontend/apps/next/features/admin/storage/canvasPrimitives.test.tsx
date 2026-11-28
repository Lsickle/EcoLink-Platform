import { render } from '@testing-library/react'
import { describe, expect, test } from 'vitest'
import { LeafLabel, NAME_CHAR_PX, fitText } from './canvasPrimitives'

function renderLabel(w: number, h: number) {
  const { container } = render(
    <svg>
      <LeafLabel cx={100} cy={100} w={w} h={h} lines={['Bodega RESPEL oeste', '4 × 12 m', '20.000 kg']} />
    </svg>
  )
  return { texts: Array.from(container.querySelectorAll('text')).map((t) => t.textContent), container }
}

// Bug visto en el navegador (zoom 55 %): el nombre se salía de una celda de 4 × 12 m y se montaba sobre la vecina.
describe('LeafLabel (spec 026 FR-007)', () => {
  test('fitText recorta con "…" al ancho disponible', () => {
    expect(fitText('Bodega RESPEL oeste', 61.6, NAME_CHAR_PX)).toBe('Bodega…')
    expect(fitText('Bodega', 200, NAME_CHAR_PX)).toBe('Bodega')
    expect(fitText('Bodega RESPEL', 20, NAME_CHAR_PX)).toBe('')
  })

  test('en una celda angosta solo va el nombre recortado, dentro de su clipPath', () => {
    // 4 m a 28 px × 0,55.
    const { texts, container } = renderLabel(61.6, 184.8)
    expect(texts).toEqual(['Bodega…'])
    const clip = container.querySelector('clipPath rect')
    expect(clip).toHaveAttribute('width', '61.6')
    expect(container.querySelector('g[clip-path]')).not.toBeNull()
  })

  test('en una celda amplia van el nombre, las medidas y la capacidad', () => {
    expect(renderLabel(300, 200).texts).toEqual(['Bodega RESPEL oeste', '4 × 12 m', '20.000 kg'])
  })

  test('en una celda baja se ocultan las líneas secundarias', () => {
    expect(renderLabel(300, 30).texts).toEqual(['Bodega RESPEL oeste'])
  })

  test('en una celda diminuta no hay texto', () => {
    expect(renderLabel(20, 20).texts).toEqual([])
  })
})
