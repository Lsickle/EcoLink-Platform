import { render, screen } from '@testing-library/react'
import { describe, expect, test } from 'vitest'
import { WasteStatusBadge } from './WasteStatusBadge'

// Etiqueta de estado del residuo con el MISMO color que la ayuda del flujo y
// las fichas del listado (pedido del usuario, 2026-11-03).
describe('WasteStatusBadge', () => {
  test.each([
    ['BR', 'Borrador', 'bg-slate-500/15'],
    ['DEC', 'Declarado', 'bg-sky-500/15'],
    ['REV', 'En Revisión', 'bg-amber-500/15'],
    ['CLS', 'Clasificado', 'bg-indigo-500/15'],
    ['APR', 'Aprobado', 'bg-emerald-500/15'],
    ['SUS', 'Suspendido', 'bg-red-500/15'],
  ] as const)('%s se muestra como "%s" con su color', (status, label, colorClass) => {
    render(<WasteStatusBadge status={status} />)

    expect(screen.getByText(label)).toHaveClass(colorClass)
  })
})
