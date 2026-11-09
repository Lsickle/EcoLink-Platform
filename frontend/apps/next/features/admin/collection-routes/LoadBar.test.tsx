import { render, screen } from '@testing-library/react'
import { describe, expect, test } from 'vitest'
import { LoadBar } from './LoadBar'

describe('LoadBar (US3, FR-012)', () => {
  test('muestra la carga frente a la capacidad', () => {
    render(<LoadBar dimension="kg" value={600} capacity={1000} />)
    const bar = screen.getByRole('meter', { name: 'Carga en kg' })
    expect(bar).toHaveAttribute('aria-valuenow', '600')
    expect(bar).toHaveAttribute('aria-valuemax', '1000')
    expect(screen.getByText('600 / 1.000 kg')).toBeInTheDocument()
    expect(bar).not.toHaveAttribute('data-exceeded')
  })

  test('en rojo y con aviso al exceder, sin bloquear', () => {
    render(<LoadBar dimension="m3" value={12} capacity={10} />)
    expect(screen.getByRole('meter', { name: 'Carga en m³' })).toHaveAttribute('data-exceeded', 'true')
    expect(screen.getByText('Excede la capacidad en m³')).toBeInTheDocument()
  })

  test('sin capacidad registrada muestra solo la carga', () => {
    render(<LoadBar dimension="m3" value={2} capacity={null} />)
    expect(screen.queryByRole('meter')).not.toBeInTheDocument()
    expect(screen.getByText('2 m³ · sin capacidad registrada')).toBeInTheDocument()
  })

  test('marca los residuos sin dato', () => {
    render(<LoadBar dimension="kg" value={0} capacity={1000} missing />)
    expect(screen.getByText('Hay residuos sin dato de peso')).toBeInTheDocument()
  })
})
