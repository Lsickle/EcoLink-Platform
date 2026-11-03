import { render, screen } from '@testing-library/react'
import { describe, expect, test } from 'vitest'
import { RoleTypeInfo, RoleTypeLegend } from './RoleTypeInfo'

// Ayuda de la columna "Tipo" del listado de roles (pedido del usuario,
// 2026-11-03), mismo patrón que `RolePriorityLevelInfo`.

describe('RoleTypeInfo', () => {
  test('el disparador es un botón con nombre accesible', () => {
    render(<RoleTypeInfo />)

    expect(screen.getByRole('button', { name: 'Ver la diferencia entre roles de sistema y personalizados' })).toBeInTheDocument()
  })
})

describe('RoleTypeLegend', () => {
  test('explica los dos tipos que muestra la columna', () => {
    render(<RoleTypeLegend />)

    expect(screen.getAllByRole('term').map((term) => term.textContent)).toEqual(['Sistema', 'Personalizado'])
  })

  // Reglas de `RoleController` (update/destroy/activate/deactivate exigen
  // `is_editable`) y `PermissionController::assignToRole()/revokeFromRole()`
  // (solo platform staff en un rol no editable).
  test('dice qué no se puede hacer con un rol de sistema y qué sí con uno personalizado', () => {
    render(<RoleTypeLegend />)

    const [system, custom] = screen.getAllByRole('definition').map((definition) => definition.textContent)
    expect(system).toMatch(/No se puede modificar, activar o inactivar ni eliminar/)
    expect(system).toMatch(/Sus permisos solo los cambia el equipo de EcoLink/)
    expect(system).toMatch(/Sí se puede asignar a usuarios/)
    expect(custom).toMatch(/Solo la ve la organización que lo creó/)
    expect(custom).toMatch(/si no tiene usuarios activos/)
  })
})
