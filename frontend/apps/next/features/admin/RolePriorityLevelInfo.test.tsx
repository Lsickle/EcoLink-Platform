import { render, screen } from '@testing-library/react'
import { describe, expect, test } from 'vitest'
import { priorityLevelOptions } from 'app/features/admin/schemas'
import { RolePriorityLevelInfo, RolePriorityLevelLegend } from './RolePriorityLevelInfo'

// Ayuda del nivel jerárquico de un rol (pedido del usuario, 2026-11-03),
// mismo patrón que `OrganizationalAreaLevelInfo`.

describe('RolePriorityLevelInfo', () => {
  test('el disparador es un botón con nombre accesible', () => {
    render(<RolePriorityLevelInfo />)

    expect(screen.getByRole('button', { name: 'Ver qué significa el nivel del rol' })).toBeInTheDocument()
  })
})

describe('RolePriorityLevelLegend', () => {
  test('explica los 5 niveles del selector, de 1 a 5', () => {
    render(<RolePriorityLevelLegend />)

    const terms = screen.getAllByRole('term').map((term) => term.textContent)
    expect(terms).toEqual(priorityLevelOptions.map((option) => `${option.value}. ${option.label}`))
  })

  // Alcance real (RoleController/Policies): `priority_level` no participa en
  // ninguna autorización; el riesgo sale de los permisos críticos.
  test('aclara que el nivel no da permisos y no es el nivel de riesgo', () => {
    const { container } = render(<RolePriorityLevelLegend />)

    expect(container).toHaveTextContent(/No da ni quita permisos/)
    expect(container).toHaveTextContent(/Nivel de Riesgo/)
    expect(container).toHaveTextContent(/áreas organizacionales/)
  })
})
