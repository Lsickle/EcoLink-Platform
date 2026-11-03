import { render, screen } from '@testing-library/react'
import { describe, expect, test } from 'vitest'
import { ORGANIZATIONAL_AREA_LEVELS } from 'app/features/admin/types'
import { OrganizationalAreaLevelInfo, OrganizationalAreaLevelLegend } from './OrganizationalAreaLevelInfo'

// Ayuda de los niveles jerárquicos de un área (pedido del usuario,
// 2026-11-03): "Dirección/Gerencia/Coordinación" no se explicaban solos ni
// decían su alcance. Mismo patrón que `WasteStatusFlowInfo`.

describe('OrganizationalAreaLevelInfo', () => {
  test('el disparador es un botón con nombre accesible', () => {
    render(<OrganizationalAreaLevelInfo />)

    expect(screen.getByRole('button', { name: 'Ver qué significa cada nivel' })).toBeInTheDocument()
  })
})

describe('OrganizationalAreaLevelLegend', () => {
  test('explica cada nivel del catálogo real, de mayor a menor', () => {
    render(<OrganizationalAreaLevelLegend />)

    const terms = screen.getAllByRole('term').map((term) => term.textContent)
    expect(terms).toEqual([...ORGANIZATIONAL_AREA_LEVELS])
  })

  // El alcance real (OrganizationalAreaController): el nivel solo describe
  // el organigrama; no participa en permisos ni se valida contra el padre.
  test('aclara que el nivel no da permisos ni se valida contra el área padre', () => {
    const { container } = render(<OrganizationalAreaLevelLegend />)

    expect(container).toHaveTextContent(/No da ni quita permisos/)
    expect(container).toHaveTextContent(/el sistema no compara su nivel con el de esa área/)
  })
})
