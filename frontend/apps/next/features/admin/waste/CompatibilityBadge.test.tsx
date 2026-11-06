import { render, screen } from '@testing-library/react'
import { describe, expect, test } from 'vitest'
import { COMPATIBILITY_RECOMMENDATION_HINT, CompatibilityBadge } from './CompatibilityBadge'

// Spec 006, FR-019: la compatibilidad es una recomendación con tres valores.
describe('CompatibilityBadge', () => {
  test.each([
    ['match', 'Compatible'],
    ['unrestricted', 'Sin restricción'],
    ['mismatch', 'No coincide'],
  ] as const)('%s se muestra como "%s"', (compatibility, label) => {
    render(<CompatibilityBadge compatibility={compatibility} />)

    expect(screen.getByText(label)).toBeInTheDocument()
  })

  test('sin dato no muestra nada', () => {
    const { container } = render(<CompatibilityBadge />)

    expect(container).toBeEmptyDOMElement()
  })

  test('el texto de ayuda dice que no impide asignar', () => {
    expect(COMPATIBILITY_RECOMMENDATION_HINT).toBe(
      'Recomendación según las corrientes registradas en el tratamiento; no impide asignarlo'
    )
  })
})
