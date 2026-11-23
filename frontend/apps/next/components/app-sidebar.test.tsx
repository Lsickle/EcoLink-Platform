import { act, fireEvent, render, screen } from '@testing-library/react'
import { afterEach, beforeAll, describe, expect, test, vi } from 'vitest'
import { SidebarProvider } from '@/components/ui/sidebar'
import { AppSidebar } from './app-sidebar'
import { sidebarModuleGroups } from '@/config/sidebar-nav'

// SidebarProvider depende de useIsMobile(), que usa matchMedia -- jsdom no
// lo implementa por defecto (mismo setup que nav-user.test.tsx).
beforeAll(() => {
  window.matchMedia =
    window.matchMedia ??
    ((query: string) => ({
      matches: false,
      media: query,
      onchange: null,
      addListener: vi.fn(),
      removeListener: vi.fn(),
      addEventListener: vi.fn(),
      removeEventListener: vi.fn(),
      dispatchEvent: vi.fn(),
    }))
})

type MockUser = {
  username: string
  email: string
  permissions?: string[]
  is_platform_staff?: boolean
  organization_enabled_sidebar_modules?: string[]
  organization_business_roles?: string[]
  organization_primary_business_role_code?: string | null
}

let mockUser: MockUser | null = null
let mockIsLoading = false
// Un grupo arranca plegado salvo que la ruta actual pertenezca a él (ver
// nav-main.tsx) -- por defecto "/" no matchea ningún ítem de admin, así que
// los tests que verifican ítems DENTRO de un grupo deben fijar esta ruta a
// una url de ese grupo antes de renderizar, o el contenido no estará en el
// DOM (mismo criterio ya usado para `usePathname` mutable en
// provider/auth/AuthProvider.test.tsx).
let mockPathname = '/'

vi.mock('app/provider/auth', () => ({
  useAuth: () => ({ user: mockUser, isLoading: mockIsLoading, logout: vi.fn() }),
}))

vi.mock('next/navigation', () => ({
  useRouter: () => ({ push: vi.fn() }),
  usePathname: () => mockPathname,
}))

function renderSidebar() {
  return render(
    <SidebarProvider>
      <AppSidebar />
    </SidebarProvider>
  )
}

afterEach(() => {
  mockUser = null
  mockIsLoading = false
  mockPathname = '/'
})

// Reorganización del sidebar en 7 grupos temáticos (2026-09-28) -- filtrado
// de DOS capas: (a) la organización debe tener el módulo habilitado
// (`organization_enabled_sidebar_modules`, dato nuevo del backend) Y (b) el
// usuario debe tener al menos uno de los permisos de algún ítem del grupo
// (filtrado por permiso, sin cambios de lógica respecto al mecanismo previo).
describe('AppSidebar -- filtrado de dos capas (módulo habilitado + permiso)', () => {
  test('(a) módulo NO habilitado para la organización + usuario CON permisos del grupo -> grupo oculto', () => {
    mockUser = {
      username: 'ana',
      email: 'ana@example.com',
      permissions: ['users.read', 'roles.read', 'permissions.read'],
      organization_enabled_sidebar_modules: [],
    }
    renderSidebar()

    expect(screen.queryByText('Administración')).not.toBeInTheDocument()
    expect(screen.queryByText('Usuarios')).not.toBeInTheDocument()
  })

  test('(b) módulo habilitado para la organización + usuario SIN ningún permiso del grupo -> grupo oculto', () => {
    mockUser = {
      username: 'ana',
      email: 'ana@example.com',
      permissions: ['some.other.permission'],
      organization_enabled_sidebar_modules: ['ADMINISTRACION'],
    }
    renderSidebar()

    expect(screen.queryByText('Administración')).not.toBeInTheDocument()
    expect(screen.queryByText('Usuarios')).not.toBeInTheDocument()
  })

  test('(c) módulo habilitado + usuario con permiso del grupo -> grupo visible', () => {
    mockUser = {
      username: 'ana',
      email: 'ana@example.com',
      permissions: ['users.read'],
      organization_enabled_sidebar_modules: ['ADMINISTRACION'],
    }
    mockPathname = '/admin/users'
    renderSidebar()

    expect(screen.getByText('Administración')).toBeInTheDocument()
    expect(screen.getByText('Usuarios')).toBeInTheDocument()
    // Spec 017 (aclaración 11): Solicitudes de Invitación es solo del
    // personal de EcoLink (`users.create` + staff, como su endpoint).
    expect(screen.queryByText('Solicitudes de Invitación')).not.toBeInTheDocument()
    // Roles/Permisos no deben aparecer -- el usuario no tiene esos permisos.
    expect(screen.queryByText('Roles')).not.toBeInTheDocument()
  })

  test('(d) is_platform_staff bypasa el chequeo de módulo aunque organization_enabled_sidebar_modules esté vacío', () => {
    mockUser = {
      username: 'ana',
      email: 'ana@example.com',
      permissions: ['users.read'],
      is_platform_staff: true,
      organization_enabled_sidebar_modules: [],
    }
    mockPathname = '/admin/users'
    renderSidebar()

    expect(screen.getByText('Administración')).toBeInTheDocument()
    expect(screen.getByText('Usuarios')).toBeInTheDocument()
  })

  test('sin organization_enabled_sidebar_modules (undefined, ej. sin organización) se trata como []: grupo oculto', () => {
    mockUser = {
      username: 'ana',
      email: 'ana@example.com',
      permissions: ['users.read', 'wastes.read'],
    }
    renderSidebar()

    expect(screen.queryByText('Administración')).not.toBeInTheDocument()
    expect(screen.queryByText('Residuos', { selector: 'span' })).not.toBeInTheDocument()
  })

  test('hides every group while the session is still loading (no flash of items)', () => {
    mockUser = null
    mockIsLoading = true
    renderSidebar()

    expect(screen.queryByText('Administración')).not.toBeInTheDocument()
    expect(screen.queryByText('Residuos', { selector: 'span' })).not.toBeInTheDocument()
  })

  test('el grupo "Certificados" sigue oculto sin `conciliations.read`', () => {
    mockUser = {
      username: 'ana',
      email: 'ana@example.com',
      permissions: ['users.read', 'roles.read', 'permissions.read', 'workflows.manage'],
      is_platform_staff: true,
      organization_enabled_sidebar_modules: ['CERTIFICADOS', 'ADMINISTRACION'],
    }
    renderSidebar()

    expect(screen.queryByText('Certificados')).not.toBeInTheDocument()
  })

  // Spec 019 (T025, research R11): "Conciliación de pesos" en Certificados,
  // con `conciliations.read`, para tenant y staff.
  test.each([
    ['tenant', false, ['CERTIFICADOS']],
    ['staff', true, []],
  ])('Certificados muestra "Conciliación de pesos" al %s con conciliations.read', (_audience, isStaff, modules) => {
    mockUser = {
      username: 'ana',
      email: 'ana@example.com',
      permissions: ['conciliations.read'],
      is_platform_staff: isStaff as boolean,
      organization_enabled_sidebar_modules: modules as string[],
    }
    mockPathname = '/admin/conciliations'
    renderSidebar()

    expect(screen.getByText('Certificados')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: /Conciliación de pesos/ })).toHaveAttribute('href', '/admin/conciliations')
  })

  test('un tenant sin el módulo Certificados habilitado no ve "Conciliación de pesos"', () => {
    mockUser = {
      username: 'ana',
      email: 'ana@example.com',
      permissions: ['conciliations.read'],
      organization_enabled_sidebar_modules: ['LOGISTICA'],
    }
    mockPathname = '/admin/conciliations'
    renderSidebar()

    expect(screen.queryByText('Certificados')).not.toBeInTheDocument()
    expect(screen.queryByText('Conciliación de pesos')).not.toBeInTheDocument()
  })

  test('"Inicio" y "Plataforma" quedan fuera del mecanismo de 2 capas', () => {
    mockUser = {
      username: 'ana',
      email: 'ana@example.com',
      is_platform_staff: true,
      organization_enabled_sidebar_modules: [],
    }
    mockPathname = '/admin/organizations'
    renderSidebar()

    expect(screen.getByText('Inicio')).toBeInTheDocument()
    expect(screen.getByText('Organizaciones')).toBeInTheDocument()
  })
})

describe('AppSidebar -- grupo "Organización"', () => {
  test('muestra solo los ítems cuyo permiso tiene el usuario', () => {
    mockUser = {
      username: 'ana',
      email: 'ana@example.com',
      permissions: ['branches.read', 'geography.read'],
      organization_enabled_sidebar_modules: ['ORGANIZACION'],
    }
    mockPathname = '/admin/branches'
    renderSidebar()

    expect(screen.getByText('Organización')).toBeInTheDocument()
    expect(screen.getByText('Sucursales')).toBeInTheDocument()
    // Geografía ahora vive en "Catálogos del Sistema" (solo EcoLink, 2026-11-03).
    expect(screen.queryByText('Países')).not.toBeInTheDocument()
    expect(screen.queryByText('Departamentos')).not.toBeInTheDocument()
    expect(screen.queryByText('Contactos')).not.toBeInTheDocument()
    // Vehículos ahora vive en "Logística", no en "Organización".
    expect(screen.queryByText('Vehículos')).not.toBeInTheDocument()
  })

  test('"Carga Masiva de Generadores" es visible con CUALQUIERA de sus dos permisos (OR)', () => {
    mockUser = {
      username: 'ana',
      email: 'ana@example.com',
      permissions: ['generator_gestor_relationships.create'],
      organization_enabled_sidebar_modules: ['ORGANIZACION'],
      // Spec 007, FR-008: además exige rol Gestor o Subgestor.
      organization_business_roles: ['GESTOR'],
    }
    mockPathname = '/admin/generators/bulk-import'
    renderSidebar()

    expect(screen.getByText('Carga Masiva de Generadores')).toBeInTheDocument()
  })
})

// Spec 007 (research R4): entradas de vínculos por rol organizacional.
const LINK_READS = [
  'generator_gestor_relationships.read',
  'generator_subgestor_relationships.read',
  'subgestor_gestor_relationships.read',
]
const STAFF_LINK_TITLES = ['Generadores por Gestor', 'Generadores por Subgestor', 'Gestores/Subgestores Vinculados']
const TENANT_LINK_TITLES = ['Gestores', 'Generadores', 'Subgestores']

function linkTitlesInOrder() {
  return screen
    .getAllByRole('link')
    .map((link) => link.textContent?.trim() ?? '')
    .filter((title) => TENANT_LINK_TITLES.includes(title))
}

function tenantUser(roles: string[], primary: string | null, permissions: string[] = [...LINK_READS, 'branches.read']) {
  return {
    username: 'org',
    email: 'org@example.com',
    permissions,
    organization_enabled_sidebar_modules: ['ORGANIZACION'],
    organization_business_roles: roles,
    organization_primary_business_role_code: primary,
  }
}

describe('AppSidebar -- vínculos comerciales por rol organizacional (spec 007)', () => {
  test('el personal de EcoLink ve las tres listas completas y no las entradas por perspectiva (FR-019, US5)', () => {
    mockUser = {
      username: 'staff',
      email: 'staff@example.com',
      is_platform_staff: true,
      permissions: [...LINK_READS, 'branches.read'],
      organization_enabled_sidebar_modules: [],
      organization_business_roles: [],
    }
    mockPathname = '/admin/branches'
    renderSidebar()

    for (const title of STAFF_LINK_TITLES) expect(screen.getByText(title)).toBeInTheDocument()
    expect(linkTitlesInOrder()).toEqual([])
  })

  test('el personal de EcoLink conserva "Carga Masiva de Generadores" sin roles organizacionales propios', () => {
    mockUser = {
      username: 'staff',
      email: 'staff@example.com',
      is_platform_staff: true,
      permissions: ['generator_gestor_relationships.create', 'branches.read'],
      organization_enabled_sidebar_modules: [],
      organization_business_roles: [],
    }
    mockPathname = '/admin/branches'
    renderSidebar()

    expect(screen.getByText('Carga Masiva de Generadores')).toBeInTheDocument()
  })

  test('un Generador puro ve Gestores y Subgestores, no Generadores ni las listas de staff (US1-1, FR-007)', () => {
    mockUser = tenantUser(['GENERATOR'], 'GENERATOR')
    mockPathname = '/admin/branches'
    renderSidebar()

    expect(linkTitlesInOrder()).toEqual(['Gestores', 'Subgestores'])
    for (const title of STAFF_LINK_TITLES) expect(screen.queryByText(title)).not.toBeInTheDocument()
  })

  test('un Gestor puro ve Generadores y Subgestores (US2-1)', () => {
    mockUser = tenantUser(['GESTOR'], 'GESTOR')
    mockPathname = '/admin/branches'
    renderSidebar()

    expect(linkTitlesInOrder()).toEqual(['Generadores', 'Subgestores'])
  })

  test('un Subgestor puro ve Generadores y Gestores (US3-1)', () => {
    mockUser = tenantUser(['SUBGESTOR'], 'SUBGESTOR')
    mockPathname = '/admin/branches'
    renderSidebar()

    expect(linkTitlesInOrder()).toEqual(['Generadores', 'Gestores'])
  })

  test('sin el permiso de lectura de ninguna fuente, la entrada no aparece aunque tenga el rol (FR-005)', () => {
    // Un Generador con solo la fuente de Subgestores; nada para Gestores.
    mockUser = tenantUser(['GENERATOR'], 'GENERATOR', ['generator_subgestor_relationships.read', 'branches.read'])
    mockPathname = '/admin/branches'
    renderSidebar()

    expect(linkTitlesInOrder()).toEqual(['Subgestores'])
  })

  test('organización solo Transportador: ninguna entrada de vínculos', () => {
    mockUser = tenantUser(['TRANSPORTER'], 'TRANSPORTER')
    mockPathname = '/admin/branches'
    renderSidebar()

    expect(linkTitlesInOrder()).toEqual([])
    for (const title of STAFF_LINK_TITLES) expect(screen.queryByText(title)).not.toBeInTheDocument()
  })

  test('"Carga Masiva de Generadores" oculta para un Generador puro aunque tenga el permiso .create (FR-008)', () => {
    mockUser = tenantUser(['GENERATOR'], 'GENERATOR', [
      'generator_gestor_relationships.create',
      'generator_subgestor_relationships.create',
      'branches.read',
    ])
    mockPathname = '/admin/branches'
    renderSidebar()

    expect(screen.getByText('Sucursales')).toBeInTheDocument()
    expect(screen.queryByText('Carga Masiva de Generadores')).not.toBeInTheDocument()
  })

  // T025 (US4-1, US4-6): varios roles, sin duplicados, en el orden del principal.
  test('Gestor principal con Generador ve Generadores, Subgestores y Gestores en ese orden', () => {
    mockUser = tenantUser(['GESTOR', 'GENERATOR'], 'GESTOR')
    mockPathname = '/admin/branches'
    renderSidebar()

    expect(linkTitlesInOrder()).toEqual(['Generadores', 'Subgestores', 'Gestores'])
  })

  test('Generador principal con Gestor pone Gestores primero', () => {
    mockUser = tenantUser(['GENERATOR', 'GESTOR'], 'GENERATOR')
    mockPathname = '/admin/branches'
    renderSidebar()

    expect(linkTitlesInOrder()).toEqual(['Gestores', 'Subgestores', 'Generadores'])
  })
})

describe('AppSidebar -- grupo "Residuos"', () => {
  test('agrupa el wizard de declaración y los catálogos RESPEL, sin Servicios/Logística/Operaciones', () => {
    mockUser = {
      username: 'ana',
      email: 'ana@example.com',
      permissions: ['wastes.read', 'waste_streams.read', 'hazard_characteristics.read'],
      organization_enabled_sidebar_modules: ['RESIDUOS'],
    }
    mockPathname = '/admin/wastes'
    renderSidebar()

    expect(screen.getByText('Residuos', { selector: 'span' })).toBeInTheDocument()
    // Los catálogos RESPEL globales (incluidas las Corrientes Y/A) ahora viven
    // en "Catálogos del Sistema".
    expect(screen.queryByText('Corrientes Y/A')).not.toBeInTheDocument()
    expect(screen.queryByText('Características de Peligrosidad')).not.toBeInTheDocument()
    // "Solicitudes de Cargue" (antes "de Servicio") vive en "Servicios", no en "Residuos".
    expect(screen.queryByText('Solicitudes de Cargue')).not.toBeInTheDocument()
  })
})

// Catálogos globales gestionados solo por EcoLink (decisión del usuario,
// 2026-11-03): ubicación, tipos de sucursal y los catálogos RESPEL salen de
// "Organización" y "Residuos" a una sección propia, visible solo para
// `is_platform_staff` (mismo criterio que "Plataforma").
const SYSTEM_CATALOGS = [
  'Países',
  'Departamentos',
  'Municipios',
  'Localidades',
  'Tipos de Sucursal',
  'Categoría de Residuo',
  'Estado Físico',
  'Tipos de Embalaje',
  'Estados del Embalaje',
  'Características de Peligrosidad',
  'Corrientes Y/A',
  'Tipos de Vehículo',
  'Códigos UN',
]

describe('AppSidebar -- sección "Catálogos del Sistema"', () => {
  test('la ve el personal de EcoLink, con los 13 catálogos globales', () => {
    mockUser = {
      username: 'ana',
      email: 'ana@example.com',
      is_platform_staff: true,
      permissions: [
        'geography.read',
        'branch_types.read',
        'waste_categories.read',
        'physical_states.read',
        'packaging_types.read',
        'packaging_conditions.read',
        'hazard_characteristics.read',
        'waste_streams.read',
        'vehicle_types.read',
        'un_codes.read',
      ],
      organization_enabled_sidebar_modules: [],
    }
    mockPathname = '/admin/catalogs/countries'
    renderSidebar()

    expect(screen.getByText('Catálogos del Sistema')).toBeInTheDocument()
    for (const title of SYSTEM_CATALOGS) {
      expect(screen.getByText(title)).toBeInTheDocument()
    }

    // Color propio de la sección en la barra; cada ícono conserva el color de
    // la sección de la que salió (pedido del usuario, 2026-11-03).
    const iconColor = (title: string) => screen.getByText(title).closest('a')?.querySelector('svg')?.getAttribute('style')
    expect(iconColor('Países')).toContain('--sidebar-group-organizacion-to')
    expect(iconColor('Tipos de Sucursal')).toContain('--sidebar-group-organizacion-to')
    expect(iconColor('Estado Físico')).toContain('--sidebar-group-residuos-to')
    expect(iconColor('Características de Peligrosidad')).toContain('--sidebar-group-residuos-to')
    expect(iconColor('Corrientes Y/A')).toContain('--sidebar-group-residuos-to')
    expect(iconColor('Tipos de Vehículo')).toContain('--sidebar-group-logistica-to')
    expect(iconColor('Códigos UN')).toContain('--sidebar-group-logistica-to')
    const bars = Array.from(document.querySelectorAll('[data-slot="nav-main-color-bar"]')).map((bar) => bar.getAttribute('style'))
    expect(bars.some((style) => style?.includes('--sidebar-group-catalogos-sistema-from'))).toBe(true)
  })

  test('no la ve un administrador de una organización cliente, aunque tenga los permisos de lectura', () => {
    mockUser = {
      username: 'ana',
      email: 'ana@example.com',
      permissions: ['geography.read', 'branch_types.read', 'waste_categories.read', 'hazard_characteristics.read', 'branches.read', 'waste_streams.read', 'vehicle_types.read', 'un_codes.read'],
      organization_enabled_sidebar_modules: ['ORGANIZACION', 'RESIDUOS', 'LOGISTICA'],
    }
    mockPathname = '/admin/branches'
    renderSidebar()

    expect(screen.queryByText('Catálogos del Sistema')).not.toBeInTheDocument()
    for (const title of SYSTEM_CATALOGS) {
      expect(screen.queryByText(title)).not.toBeInTheDocument()
    }
  })
})

describe('AppSidebar -- grupo "Servicios"', () => {
  test('gatea "Solicitudes de Cargue" y "Solicitudes de Descargue" por module + permiso', () => {
    mockUser = {
      username: 'ana',
      email: 'ana@example.com',
      permissions: ['service_requests.read', 'unload_requests.read'],
      organization_enabled_sidebar_modules: ['LOGISTICA'],
    }
    renderSidebar()

    expect(screen.queryByText('Servicios')).not.toBeInTheDocument()

    mockUser = {
      username: 'ana',
      email: 'ana@example.com',
      permissions: ['service_requests.read', 'unload_requests.read'],
      organization_enabled_sidebar_modules: ['SERVICIOS'],
    }
    mockPathname = '/admin/service-requests'
    renderSidebar()

    expect(screen.getByText('Servicios')).toBeInTheDocument()
    expect(screen.getByText('Solicitudes de Cargue')).toBeInTheDocument()
    expect(screen.getByText('Solicitudes de Descargue')).toBeInTheDocument()
    expect(screen.queryByText('Solicitudes de Servicio')).not.toBeInTheDocument()
  })
})

describe('AppSidebar -- grupo "Logística"', () => {
  test('agrupa Vehículos/Conductores/Programación/Manifiestos/Rutas', () => {
    mockUser = {
      username: 'ana',
      email: 'ana@example.com',
      permissions: ['vehicles.read', 'transport_personnel.read', 'transport_schedules.read'],
      organization_enabled_sidebar_modules: ['LOGISTICA'],
    }
    mockPathname = '/admin/vehicles'
    renderSidebar()

    expect(screen.getByText('Logística')).toBeInTheDocument()
    expect(screen.getByText('Vehículos')).toBeInTheDocument()
    expect(screen.getByText('Conductores')).toBeInTheDocument()
    expect(screen.getByText('Programación de Recolección')).toBeInTheDocument()
    expect(screen.queryByText('Rutas de Transporte')).not.toBeInTheDocument()
  })
})

describe('AppSidebar -- grupo "Operaciones"', () => {
  test('agrupa Tratamientos de Sucursal/Evaluaciones/catálogo de Tratamientos', () => {
    mockUser = {
      username: 'ana',
      email: 'ana@example.com',
      permissions: ['branch_treatments.read', 'treatments.read'],
      organization_enabled_sidebar_modules: ['OPERACIONES'],
    }
    mockPathname = '/admin/branch-treatments'
    renderSidebar()

    expect(screen.getByText('Operaciones')).toBeInTheDocument()
    expect(screen.getByText('Tratamientos de Sucursal')).toBeInTheDocument()
    expect(screen.getByText('Tratamientos')).toBeInTheDocument()
    expect(screen.queryByText('Evaluaciones de Tratamiento')).not.toBeInTheDocument()
  })

  // Decisión del usuario 2026-11-06: lo que se evalúa es el residuo (la
  // evaluación termina asignándole un tratamiento) -> "Evaluaciones de
  // Residuos", en el grupo Residuos, no en Operaciones.
  test('"Evaluaciones de Residuos" vive en el grupo Residuos, no en Operaciones', () => {
    mockUser = {
      username: 'ana',
      email: 'ana@example.com',
      permissions: ['wastes.read', 'treatment_approvals.read', 'branch_treatments.read'],
      organization_enabled_sidebar_modules: ['RESIDUOS', 'OPERACIONES'],
    }
    mockPathname = '/admin/treatment-approvals'
    renderSidebar()

    const link = screen.getByRole('link', { name: 'Evaluaciones de Residuos' })
    expect(link).toHaveAttribute('href', '/admin/treatment-approvals')
    expect(screen.queryByText('Evaluaciones de Tratamiento')).not.toBeInTheDocument()

    const groupOf = (title: string) => sidebarModuleGroups.find((group) => group.items.some((item) => item.title === title))?.code
    expect(groupOf('Evaluaciones de Residuos')).toBe('RESIDUOS')
  })
})

describe('AppSidebar -- grupo "Administración"', () => {
  test('"Workflows" se gatea por workflows.manage, distinto de users.read/roles.read/permissions.read', () => {
    mockUser = {
      username: 'ana',
      email: 'ana@example.com',
      permissions: ['roles.read'],
      organization_enabled_sidebar_modules: ['ADMINISTRACION'],
    }
    mockPathname = '/admin/roles'
    renderSidebar()

    expect(screen.queryByText('Workflows')).not.toBeInTheDocument()

    mockUser = {
      username: 'ana',
      email: 'ana@example.com',
      permissions: ['workflows.manage'],
      organization_enabled_sidebar_modules: ['ADMINISTRACION'],
    }
    mockPathname = '/admin/workflows'
    renderSidebar()

    expect(screen.getByText('Workflows')).toBeInTheDocument()
  })

  test('muestra todos los ítems cuando el usuario tiene todos los permisos y el módulo está habilitado', () => {
    mockUser = {
      username: 'ana',
      email: 'ana@example.com',
      permissions: ['users.read', 'roles.read', 'permissions.read', 'workflows.manage'],
      organization_enabled_sidebar_modules: ['ADMINISTRACION'],
    }
    mockPathname = '/admin/users'
    renderSidebar()

    expect(screen.getByText('Usuarios')).toBeInTheDocument()
    expect(screen.getByText('Roles')).toBeInTheDocument()
    expect(screen.getByText('Permisos')).toBeInTheDocument()
    expect(screen.getByText('Matriz de Permisos')).toBeInTheDocument()
    // Spec 017 (aclaración 11): un usuario de cliente no la ve.
    expect(screen.queryByText('Solicitudes de Invitación')).not.toBeInTheDocument()
    expect(screen.getByText('Workflows')).toBeInTheDocument()
  })

  test('spec 017 aclaración 11: Solicitudes de Invitación solo para el personal de EcoLink con users.create', () => {
    mockUser = {
      username: 'staff',
      email: 'staff@example.com',
      permissions: ['users.read', 'users.create'],
      is_platform_staff: true,
    }
    mockPathname = '/admin/invitation-requests'
    renderSidebar()

    expect(screen.getByText('Solicitudes de Invitación')).toBeInTheDocument()
  })
})

// Corrección de bug reportado por el usuario tras la reorganización en 7
// grupos (2026-09-28): las secciones deben arrancar plegadas salvo la que
// contiene la página actual (ver nav-main.tsx, `findActiveItem`/`open`).
describe('AppSidebar -- plegado por defecto salvo la sección de la página activa', () => {
  test('en "/" (Inicio), ningún grupo de admin tiene la página activa -> todos plegados (solo se ve el encabezado)', () => {
    mockUser = {
      username: 'ana',
      email: 'ana@example.com',
      permissions: ['users.read', 'wastes.read'],
      organization_enabled_sidebar_modules: ['ADMINISTRACION', 'RESIDUOS'],
    }
    mockPathname = '/'
    renderSidebar()

    expect(screen.getByText('Administración')).toBeInTheDocument()
    expect(screen.queryByText('Usuarios')).not.toBeInTheDocument()
    // Cuando el grupo está plegado solo el encabezado ("Residuos", texto
    // plano sin <span>) está en el DOM -- el ítem "Residuos" (envuelto en
    // <span>, ver nav-main.tsx) no existe todavía, viven en el mismo texto
    // pero se distinguen por el selector.
    expect(screen.getByText('Residuos')).toBeInTheDocument()
    expect(screen.queryByText('Residuos', { selector: 'span' })).not.toBeInTheDocument()
    expect(screen.queryByText('Corrientes Y/A')).not.toBeInTheDocument()
  })

  test('al estar en una página de "Residuos", solo ese grupo se despliega -- "Administración" sigue plegado', () => {
    mockUser = {
      username: 'ana',
      email: 'ana@example.com',
      permissions: ['users.read', 'wastes.read'],
      organization_enabled_sidebar_modules: ['ADMINISTRACION', 'RESIDUOS'],
    }
    mockPathname = '/admin/wastes'
    renderSidebar()

    // Desplegado: ahora sí existe el ítem "Residuos" (<span>), distinto del
    // encabezado del grupo con el mismo texto.
    expect(screen.getByText('Residuos', { selector: 'span' })).toBeInTheDocument()
    expect(screen.queryByText('Usuarios')).not.toBeInTheDocument()
  })
})

// Comportamiento tipo "acordeón" pedido explícitamente (2026-09-30): al
// desplegar una sección, la que estuviera desplegada se pliega -- solo una
// puede estar abierta a la vez entre TODOS los grupos (antes cada `NavMain`
// manejaba su propio estado de forma independiente).
describe('AppSidebar -- acordeón: abrir una sección pliega la otra', () => {
  test('desplegar "Administración" pliega "Residuos", que estaba desplegada por ser la página activa', () => {
    mockUser = {
      username: 'ana',
      email: 'ana@example.com',
      permissions: ['users.read', 'wastes.read'],
      organization_enabled_sidebar_modules: ['ADMINISTRACION', 'RESIDUOS'],
    }
    mockPathname = '/admin/wastes'
    renderSidebar()

    // "Residuos" arranca desplegada (página activa); "Administración" plegada.
    expect(screen.getByText('Residuos', { selector: 'span' })).toBeInTheDocument()
    expect(screen.queryByText('Usuarios')).not.toBeInTheDocument()

    act(() => {
      fireEvent.click(screen.getByRole('button', { name: 'Administración' }))
    })

    expect(screen.getByText('Usuarios')).toBeInTheDocument()
    expect(screen.queryByText('Residuos', { selector: 'span' })).not.toBeInTheDocument()
  })

  test('desplegar una segunda sección pliega la primera que se había abierto a mano', () => {
    mockUser = {
      username: 'ana',
      email: 'ana@example.com',
      permissions: ['users.read', 'wastes.read'],
      organization_enabled_sidebar_modules: ['ADMINISTRACION', 'RESIDUOS'],
    }
    mockPathname = '/'
    renderSidebar()

    act(() => {
      fireEvent.click(screen.getByRole('button', { name: 'Residuos' }))
    })
    expect(screen.getByText('Residuos', { selector: 'span' })).toBeInTheDocument()

    act(() => {
      fireEvent.click(screen.getByRole('button', { name: 'Administración' }))
    })

    expect(screen.getByText('Usuarios')).toBeInTheDocument()
    expect(screen.queryByText('Residuos', { selector: 'span' })).not.toBeInTheDocument()
  })
})

// Bug visto en el navegador (2026-11-07): "/admin/unload-requests/agenda"
// también empieza por "/admin/unload-requests", y cada grupo elegía su ítem
// activo por separado -- se resaltaba "Solicitudes de Descargue" (Servicios)
// y se abría esa sección en vez de "Calendario de Recepciones" (Logística).
describe('AppSidebar -- un solo ítem activo entre todos los grupos', () => {
  test('en el calendario de recepciones se resalta el calendario, no las solicitudes de descargue', () => {
    mockUser = {
      username: 'ana',
      email: 'ana@example.com',
      permissions: ['unload_requests.read', 'plant_reception_schedules.read'],
      organization_enabled_sidebar_modules: ['SERVICIOS', 'LOGISTICA'],
    }
    mockPathname = '/admin/unload-requests/agenda'
    renderSidebar()

    const calendar = screen.getByText('Calendario de Recepciones').closest('a')
    expect(calendar).toHaveAttribute('data-active')
    // Servicios queda cerrada (se abre la sección del ítem activo); si se
    // renderizara, "Solicitudes de Descargue" no debe estar resaltado.
    const unloadRequests = screen.queryByText('Solicitudes de Descargue')?.closest('a')
    if (unloadRequests) expect(unloadRequests).not.toHaveAttribute('data-active')
    expect(document.querySelectorAll('a[data-active]')).toHaveLength(1)
  })

  test('en el listado de solicitudes de descargue se resalta ese ítem', () => {
    mockUser = {
      username: 'ana',
      email: 'ana@example.com',
      permissions: ['unload_requests.read', 'plant_reception_schedules.read'],
      organization_enabled_sidebar_modules: ['SERVICIOS', 'LOGISTICA'],
    }
    mockPathname = '/admin/unload-requests/5'
    renderSidebar()

    expect(screen.getByText('Solicitudes de Descargue').closest('a')).toHaveAttribute('data-active')
  })
})

// Pedido del usuario (2026-11-07): el calendario de recepciones vive en
// "Servicios", justo debajo de "Solicitudes de Descargue" (spec 010).
describe('AppSidebar -- Calendario de Recepciones en Servicios', () => {
  test('aparece en Servicios, después de Solicitudes de Descargue, y no en Logística', () => {
    mockUser = {
      username: 'ana',
      email: 'ana@example.com',
      permissions: ['unload_requests.read', 'plant_reception_schedules.read'],
      organization_enabled_sidebar_modules: ['SERVICIOS'],
    }
    mockPathname = '/admin/unload-requests'
    renderSidebar()

    const unload = screen.getByText('Solicitudes de Descargue').closest('li')
    const calendar = screen.getByText('Calendario de Recepciones').closest('li')
    expect(unload?.nextElementSibling).toBe(calendar)
  })
})
