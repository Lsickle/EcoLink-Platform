import { describe, expect, it } from 'vitest'
import { render, screen } from '@testing-library/react'
import { Label } from './label'

// Convención de formularios (decisión del usuario, 2026-11-03): los campos
// obligatorios llevan un `*` rojo en la etiqueta y los opcionales no llevan
// ninguna marca (antes era al revés: "(opcional)" en los opcionales). El `*`
// lo pinta CSS (`[data-required]::after`, globals.css); jsdom no aplica esa
// hoja, así que aquí se comprueba la marca que lo activa.
describe('Label', () => {
  it('marca un campo obligatorio para que CSS le pinte el *', () => {
    render(<Label required>Razón Social</Label>)

    expect(screen.getByText('Razón Social')).toHaveAttribute('data-required')
  })

  it('no marca un campo opcional', () => {
    render(<Label>Nombre Comercial</Label>)

    expect(screen.getByText('Nombre Comercial')).not.toHaveAttribute('data-required')
  })

  it('la marca no cambia el texto ni el nombre accesible del campo', () => {
    render(
      <>
        <Label htmlFor="legalName" required>
          Razón Social
        </Label>
        <input id="legalName" required />
      </>,
    )

    expect(screen.getByLabelText('Razón Social')).toBeRequired()
    expect(screen.getByRole('textbox', { name: 'Razón Social' })).toBeInTheDocument()
  })
})
