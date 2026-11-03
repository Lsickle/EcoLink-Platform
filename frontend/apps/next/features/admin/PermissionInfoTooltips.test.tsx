import { render, screen } from '@testing-library/react'
import { describe, expect, test } from 'vitest'
import {
  PermissionCriticalInfo,
  PermissionCriticalLegend,
  PermissionLevelInfo,
  PermissionLevelLegend,
} from './PermissionInfoTooltips'

// Ayudas de las columnas "Nivel" y "Crítico" del listado de permisos (pedido
// del usuario, 2026-11-03), mismo patrón que `RoleRiskLevelInfo`.

describe('PermissionLevelInfo', () => {
  test('el disparador es un botón con nombre accesible', () => {
    render(<PermissionLevelInfo />)

    expect(screen.getByRole('button', { name: 'Ver qué significa el nivel del permiso' })).toBeInTheDocument()
  })
})

describe('PermissionLevelLegend', () => {
  // Escala de `PermissionSeeder::PRIORITY_LEVELS` y `permissionPriorityLevel()`.
  test('muestra la escala 1-4 con el tipo de permiso de cada nivel', () => {
    render(<PermissionLevelLegend />)

    const rows = screen.getAllByRole('term').map((term) => [term.textContent, term.nextElementSibling?.textContent])
    expect(rows).toEqual([
      ['bajo', 'Consultar (permisos de lectura).'],
      ['medio', 'Crear, modificar, activar o inactivar, gestionar catálogos, firmar o cancelar.'],
      ['alto', 'Asignar roles o permisos y restablecer contraseñas.'],
      ['crítico', 'Eliminar usuarios o roles.'],
    ])
  })

  test('aclara que el nivel no controla el acceso y no es la columna Crítico', () => {
    const { container } = render(<PermissionLevelLegend />)

    expect(container).toHaveTextContent(/No da ni quita acceso/)
    expect(container).toHaveTextContent(/Matriz de Permisos/)
    expect(container).toHaveTextContent(/columna Crítico/)
  })
})

describe('PermissionCriticalInfo', () => {
  test('el disparador es un botón con nombre accesible', () => {
    render(<PermissionCriticalInfo />)

    expect(screen.getByRole('button', { name: 'Ver qué significa que un permiso sea crítico' })).toBeInTheDocument()
  })
})

describe('PermissionCriticalLegend', () => {
  test('explica que cuenta para el riesgo de los roles y es independiente del nivel', () => {
    const { container } = render(<PermissionCriticalLegend />)

    expect(container).toHaveTextContent(/nivel de riesgo de los roles/)
    expect(container).toHaveTextContent(/independiente del Nivel/)
    expect(container).toHaveTextContent(/No bloquea/)
  })
})
