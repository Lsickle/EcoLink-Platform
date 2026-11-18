import { describe, expect, test } from 'vitest'
import { findPageModule } from './page-module'

// Color del módulo en el encabezado de cada página (pedido del usuario,
// 2026-11-17): la página toma el color de su grupo del sidebar.
describe('findPageModule', () => {
  test('una página de Logística toma el azul de su grupo', () => {
    expect(findPageModule('/admin/collection-routes')).toMatchObject({ colorVar: '--sidebar-group-logistica', label: 'Logística' })
  })

  test('una subruta toma el módulo del ítem que la contiene', () => {
    expect(findPageModule('/admin/collection-routes/7')?.colorVar).toBe('--sidebar-group-logistica')
  })

  test('gana el ítem de url más larga cuando dos grupos comparten prefijo', () => {
    expect(findPageModule('/admin/unload-receptions/carrier')?.label).toBe('Logística')
    expect(findPageModule('/admin/unload-receptions')?.label).toBe('Operaciones')
  })

  test('un ítem con color propio conserva ese color (vista antigua de programación)', () => {
    expect(findPageModule('/admin/transport-schedules/calendar')?.colorVar).toBe('--sidebar-legacy-programacion')
  })

  test('un catálogo del sistema conserva el color de la sección de la que salió', () => {
    expect(findPageModule('/admin/catalogs/countries')?.colorVar).toBe('--sidebar-group-organizacion')
  })

  test('las páginas de Plataforma toman su color', () => {
    expect(findPageModule('/admin/organizations')?.colorVar).toBe('--sidebar-group-plataforma')
  })

  test('Inicio y las rutas sin ítem no tienen módulo', () => {
    expect(findPageModule('/')).toBeNull()
    expect(findPageModule('/perfil-que-no-existe')).toBeNull()
  })
})
