import { render, screen } from '@testing-library/react'
import { describe, expect, test } from 'vitest'
import { RoleRiskLevelInfo, RoleRiskLevelLegend } from './RoleRiskLevelInfo'

// Ayuda del nivel de riesgo de un rol (pedido del usuario, 2026-11-03),
// mismo patrón que `RolePriorityLevelInfo`.

describe('RoleRiskLevelInfo', () => {
  test('el disparador es un botón con nombre accesible', () => {
    render(<RoleRiskLevelInfo />)

    expect(screen.getByRole('button', { name: 'Ver cómo se calcula el nivel de riesgo' })).toBeInTheDocument()
  })
})

describe('RoleRiskLevelLegend', () => {
  // Umbrales de `RoleController::riskLevel()`.
  test('muestra los 4 niveles con el umbral real de permisos críticos', () => {
    render(<RoleRiskLevelLegend />)

    const rows = screen.getAllByRole('term').map((term) => [term.textContent, term.nextElementSibling?.textContent])
    expect(rows).toEqual([
      ['bajo', 'Ningún permiso crítico.'],
      ['medio', '1 o 2 permisos críticos.'],
      ['alto', '3 o 4 permisos críticos.'],
      ['crítico', '5 o más permisos críticos.'],
    ])
  })

  test('explica qué es un permiso crítico y que el riesgo no bloquea nada', () => {
    const { container } = render(<RoleRiskLevelLegend />)

    expect(container).toHaveTextContent(/restablecer contraseñas/)
    expect(container).toHaveTextContent(/No bloquea ninguna acción/)
    expect(container).toHaveTextContent(/nivel jerárquico/)
  })
})
