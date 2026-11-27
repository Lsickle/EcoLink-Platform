import { describe, expect, test } from 'vitest'
import {
  LINKED_ORGANIZATIONS_URLS,
  getVisibleSidebarGroups,
  isItemVisibleForOrganization,
  legacyLinkListRedirect,
  orderOrganizationItems,
} from './sidebar-visibility'

// Decisión del usuario (post spec 007): las tres listas viejas quedan solo
// para staff; un no-staff va a la entrada equivalente de su perspectiva.
describe('legacyLinkListRedirect', () => {
  test.each([
    // generator-gestor-relationships
    ['generator_gestor', ['GESTOR'], '/admin/linked-organizations/generadores'],
    ['generator_gestor', ['GENERATOR'], '/admin/linked-organizations/gestores'],
    ['generator_gestor', ['GENERATOR', 'GESTOR'], '/admin/linked-organizations/generadores'],
    ['generator_gestor', ['SUBGESTOR'], '/'],
    ['generator_gestor', [], '/'],
    // generator-subgestor-relationships
    ['generator_subgestor', ['SUBGESTOR'], '/admin/linked-organizations/generadores'],
    ['generator_subgestor', ['GENERATOR'], '/admin/linked-organizations/subgestores'],
    ['generator_subgestor', ['GENERATOR', 'SUBGESTOR'], '/admin/linked-organizations/generadores'],
    ['generator_subgestor', ['GESTOR'], '/'],
    ['generator_subgestor', [], '/'],
    // subgestor-gestor-relationships
    ['subgestor_gestor', ['SUBGESTOR'], '/admin/linked-organizations/gestores'],
    ['subgestor_gestor', ['GESTOR'], '/admin/linked-organizations/subgestores'],
    ['subgestor_gestor', ['GESTOR', 'SUBGESTOR'], '/admin/linked-organizations/gestores'],
    ['subgestor_gestor', ['GENERATOR'], '/'],
    ['subgestor_gestor', ['TRANSPORTER'], '/'],
    ['subgestor_gestor', [], '/'],
  ] as const)('%s con roles %j -> %s', (list, roles, expected) => {
    expect(legacyLinkListRedirect(list, [...roles])).toBe(expected)
  })
})

// Spec 007 (research R4): visibilidad del menú por audiencia (staff/tenant) y
// por rol organizacional activo; orden de las entradas de vínculos por rol
// principal (FR-006).
const item = (overrides: Record<string, unknown> = {}) => ({ title: 'X', url: '/x', icon: null, ...overrides })

describe('isItemVisibleForOrganization', () => {
  test('sin audience ni businessRoles, el ítem es visible para todos', () => {
    expect(isItemVisibleForOrganization(item(), { isPlatformStaff: true, businessRoles: [] })).toBe(true)
    expect(isItemVisibleForOrganization(item(), { isPlatformStaff: false, businessRoles: [] })).toBe(true)
  })

  test("audience 'staff' solo para el personal de EcoLink (FR-007, FR-019)", () => {
    const staffItem = item({ audience: 'staff' })
    expect(isItemVisibleForOrganization(staffItem, { isPlatformStaff: true, businessRoles: [] })).toBe(true)
    expect(isItemVisibleForOrganization(staffItem, { isPlatformStaff: false, businessRoles: ['GESTOR'] })).toBe(false)
  })

  test("audience 'tenant' nunca para el personal de EcoLink", () => {
    const tenantItem = item({ audience: 'tenant', businessRoles: ['GESTOR'] })
    expect(isItemVisibleForOrganization(tenantItem, { isPlatformStaff: true, businessRoles: ['GESTOR'] })).toBe(false)
    expect(isItemVisibleForOrganization(tenantItem, { isPlatformStaff: false, businessRoles: ['GESTOR'] })).toBe(true)
  })

  test('businessRoles exige al menos uno de los roles activos de la organización (FR-001..004)', () => {
    const gestores = item({ audience: 'tenant', businessRoles: ['GENERATOR', 'SUBGESTOR'] })
    expect(isItemVisibleForOrganization(gestores, { isPlatformStaff: false, businessRoles: ['SUBGESTOR'] })).toBe(true)
    expect(isItemVisibleForOrganization(gestores, { isPlatformStaff: false, businessRoles: ['GESTOR'] })).toBe(false)
    expect(isItemVisibleForOrganization(gestores, { isPlatformStaff: false, businessRoles: ['TRANSPORTER'] })).toBe(false)
    expect(isItemVisibleForOrganization(gestores, { isPlatformStaff: false, businessRoles: [] })).toBe(false)
  })

  // FR-008 está en la sección "organizaciones no-EcoLink": el staff usa la
  // Carga Masiva en nombre de cualquier organización y no tiene roles propios.
  test('businessRoles filtra solo a organizaciones no-EcoLink, no al staff (Carga Masiva de Generadores, FR-008)', () => {
    const bulk = item({ businessRoles: ['GESTOR', 'SUBGESTOR'] })
    expect(isItemVisibleForOrganization(bulk, { isPlatformStaff: false, businessRoles: ['GENERATOR'] })).toBe(false)
    expect(isItemVisibleForOrganization(bulk, { isPlatformStaff: false, businessRoles: ['GESTOR'] })).toBe(true)
    expect(isItemVisibleForOrganization(bulk, { isPlatformStaff: true, businessRoles: [] })).toBe(true)
  })
})

describe('orderOrganizationItems', () => {
  const others = [item({ title: 'Sucursales', url: '/admin/branches' }), item({ title: 'Contactos', url: '/admin/contacts' })]
  const gestores = item({ title: 'Gestores', url: '/admin/linked-organizations/gestores' })
  const generadores = item({ title: 'Generadores', url: '/admin/linked-organizations/generadores' })
  const subgestores = item({ title: 'Subgestores', url: '/admin/linked-organizations/subgestores' })
  const bulk = item({ title: 'Carga Masiva de Generadores', url: '/admin/generators/bulk-import' })
  const items = [...others, gestores, generadores, subgestores, bulk]
  const titles = (list: { title: string }[]) => list.map((entry) => entry.title)

  test('GENERATOR: Gestores, Subgestores, Generadores, sin mover el resto', () => {
    expect(titles(orderOrganizationItems(items, 'GENERATOR'))).toEqual([
      'Sucursales',
      'Contactos',
      'Gestores',
      'Subgestores',
      'Generadores',
      'Carga Masiva de Generadores',
    ])
  })

  test('GESTOR: Generadores, Subgestores, Gestores', () => {
    expect(titles(orderOrganizationItems(items, 'GESTOR'))).toEqual([
      'Sucursales',
      'Contactos',
      'Generadores',
      'Subgestores',
      'Gestores',
      'Carga Masiva de Generadores',
    ])
  })

  test('SUBGESTOR: Generadores, Gestores, Subgestores', () => {
    expect(titles(orderOrganizationItems(items, 'SUBGESTOR'))).toEqual([
      'Sucursales',
      'Contactos',
      'Generadores',
      'Gestores',
      'Subgestores',
      'Carga Masiva de Generadores',
    ])
  })

  test('solo reordena las entradas presentes (ya filtradas), en los huecos que ocupan', () => {
    const filtered = [others[0]!, generadores, bulk, gestores]
    expect(titles(orderOrganizationItems(filtered, 'GENERATOR'))).toEqual([
      'Sucursales',
      'Gestores',
      'Carga Masiva de Generadores',
      'Generadores',
    ])
  })

  test('sin rol principal conocido, conserva el orden recibido', () => {
    expect(orderOrganizationItems(items, null)).toEqual(items)
    expect(orderOrganizationItems(items, 'TRANSPORTER')).toEqual(items)
  })
})

// Spec 017 (T006, research R7): el filtro del menú vive en una función
// compartida para que Inicio ofrezca los mismos accesos directos (FR-010).
describe('getVisibleSidebarGroups (spec 017 T006)', () => {
  const keys = (groups: ReturnType<typeof getVisibleSidebarGroups>) => groups.map((group) => group.key)
  const urls = (groups: ReturnType<typeof getVisibleSidebarGroups>, key: string) =>
    groups.find((group) => group.key === key)?.items.map((item) => item.url) ?? []

  test('sin sesión no muestra ningún grupo', () => {
    expect(getVisibleSidebarGroups(null)).toEqual([])
  })

  test('un grupo aparece solo con el módulo habilitado y algún permiso de sus ítems', () => {
    const user = { permissions: ['transport_schedules.read', 'wastes.read'], organization_enabled_sidebar_modules: ['LOGISTICA'] }

    const groups = getVisibleSidebarGroups(user)

    expect(keys(groups)).toEqual(['LOGISTICA'])
    expect(urls(groups, 'LOGISTICA')).toContain('/admin/collection-routes')
    expect(urls(groups, 'LOGISTICA')).not.toContain('/admin/vehicles')
    expect(groups[0]).toMatchObject({ label: 'Logística', colorVar: '--sidebar-group-logistica' })
  })

  test('respeta la audiencia: el tenant no ve ítems de staff', () => {
    const user = { permissions: ['manifest_loads.read'], organization_enabled_sidebar_modules: ['LOGISTICA'] }

    expect(urls(getVisibleSidebarGroups(user), 'LOGISTICA')).toEqual(['/admin/manifest-loads'])
  })

  test('el staff ve Plataforma y los Catálogos del Sistema de sus permisos, sin depender de los módulos', () => {
    const user = { permissions: ['geography.read', 'users.read'], is_platform_staff: true, organization_enabled_sidebar_modules: [] }

    const groups = getVisibleSidebarGroups(user)

    expect(keys(groups)).toEqual(['ADMINISTRACION', 'PLATAFORMA', 'CATALOGOS_SISTEMA'])
    expect(groups.find((group) => group.key === 'PLATAFORMA')).toMatchObject({ label: 'Plataforma', colorVar: '--sidebar-group-plataforma' })
    expect(urls(groups, 'CATALOGOS_SISTEMA').every((url) => url.startsWith('/admin/catalogs/'))).toBe(true)
  })

  test('ordena las entradas de vínculos por el rol principal', () => {
    const user = {
      permissions: ['generator_gestor_relationships.read', 'generator_subgestor_relationships.read', 'subgestor_gestor_relationships.read'],
      organization_enabled_sidebar_modules: ['ORGANIZACION'],
      organization_business_roles: ['GENERATOR', 'GESTOR', 'SUBGESTOR'],
      organization_primary_business_role_code: 'GESTOR',
    }

    expect(urls(getVisibleSidebarGroups(user), 'ORGANIZACION')).toEqual([
      LINKED_ORGANIZATIONS_URLS.generadores,
      LINKED_ORGANIZATIONS_URLS.subgestores,
      LINKED_ORGANIZATIONS_URLS.gestores,
    ])
  })

  // Spec 025 (T012, FR-018): el grupo Tratamientos se habilita con el módulo OPERACIONES.
  test('spec 025 FR-018 "Tratamientos" aparece al gestor con OPERACIONES habilitado y el permiso', () => {
    const gestor = {
      permissions: ['treatments.executions.read'],
      organization_enabled_sidebar_modules: ['OPERACIONES'],
      organization_business_roles: ['GESTOR'],
    }
    expect(urls(getVisibleSidebarGroups(gestor), 'TRATAMIENTOS')).toEqual(['/admin/treatments/pending', '/admin/treatments/executions'])
    expect(keys(getVisibleSidebarGroups({ ...gestor, organization_enabled_sidebar_modules: [] }))).toEqual([])
    expect(keys(getVisibleSidebarGroups({ ...gestor, organization_business_roles: ['GENERATOR'] }))).toEqual([])
    // Clarification 10: el staff lo ve sin módulo ni rol de negocio, solo con el permiso.
    expect(urls(getVisibleSidebarGroups({ permissions: ['treatments.executions.read'], is_platform_staff: true }), 'TRATAMIENTOS')).toEqual([
      '/admin/treatments/pending',
      '/admin/treatments/executions',
    ])
  })
})

