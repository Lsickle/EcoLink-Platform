import { fireEvent, render, screen } from '@testing-library/react'
import { describe, expect, test, vi } from 'vitest'
import { AppliedFilterNotice } from './AppliedFilterNotice'

// Spec 017: un filtro que llega desde un enlace de Inicio se ve aplicado y se
// puede quitar.
describe('AppliedFilterNotice (spec 017)', () => {
  test('muestra el filtro aplicado y "Quitar filtro" lo quita', () => {
    const onClear = vi.fn()
    render(<AppliedFilterNotice label="Solo las mías" onClear={onClear} />)

    expect(screen.getByText('Filtro aplicado:')).toBeInTheDocument()
    expect(screen.getByText('Solo las mías')).toBeInTheDocument()
    fireEvent.click(screen.getByRole('button', { name: 'Quitar filtro "Solo las mías"' }))
    expect(onClear).toHaveBeenCalledTimes(1)
  })
})
