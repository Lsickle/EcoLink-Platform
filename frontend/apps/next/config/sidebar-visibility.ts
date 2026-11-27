// Spec 007 (research R4): visibilidad del menú por audiencia y por rol
// organizacional, y orden de las entradas de vínculos por rol principal.
// Lógica pura, sin React -- la aplica `components/app-sidebar.tsx` DESPUÉS
// del filtro por permiso (`hasRequiredPermission`). El menú solo decide qué
// mostrar; la seguridad la pone el backend (research R1/R2).

import type { AuthUser } from 'app/features/auth/api'
import { LINKED_ORGANIZATIONS_URLS } from '@/config/linked-organization-urls'
import {
  navPlatformItems,
  navSystemCatalogItems,
  sidebarModuleGroups,
  type SidebarGroupCode,
  type SidebarModuleCode,
  type SidebarNavItem,
} from '@/config/sidebar-nav'

export type SidebarAudience = 'staff' | 'tenant'

export type OrganizationVisibilityFields = {
  url: string
  // 'staff': solo personal de EcoLink; 'tenant': solo organizaciones
  // no-EcoLink. Sin valor: ambos.
  audience?: SidebarAudience
  // Códigos de rol organizacional (`business_roles.code`); el ítem aparece si
  // la organización tiene AL MENOS UNO activo. No aplica al staff.
  businessRoles?: string[]
}

export type OrganizationVisibilityContext = {
  isPlatformStaff: boolean
  // `AuthUser.organization_business_roles`: códigos ACTIVOS (FR-001).
  businessRoles: string[]
}

export function isItemVisibleForOrganization(
  item: OrganizationVisibilityFields,
  { isPlatformStaff, businessRoles }: OrganizationVisibilityContext
): boolean {
  if (item.audience === 'staff' && !isPlatformStaff) return false
  if (item.audience === 'tenant' && isPlatformStaff) return false
  // El rol organizacional solo filtra a organizaciones no-EcoLink (FR-001..
  // 008 están en esa sección): el staff no tiene roles propios y opera en
  // nombre de cualquier organización (p. ej. Carga Masiva de Generadores).
  if (isPlatformStaff) return true
  if (item.businessRoles && !item.businessRoles.some((code) => businessRoles.includes(code))) return false
  return true
}

export { LINKED_ORGANIZATIONS_URLS }

// FR-006: orden de las tres entradas de vínculos según el rol principal.
const ORDER_BY_PRIMARY_ROLE: Record<string, string[]> = {
  GENERATOR: [LINKED_ORGANIZATIONS_URLS.gestores, LINKED_ORGANIZATIONS_URLS.subgestores, LINKED_ORGANIZATIONS_URLS.generadores],
  GESTOR: [LINKED_ORGANIZATIONS_URLS.generadores, LINKED_ORGANIZATIONS_URLS.subgestores, LINKED_ORGANIZATIONS_URLS.gestores],
  SUBGESTOR: [LINKED_ORGANIZATIONS_URLS.generadores, LINKED_ORGANIZATIONS_URLS.gestores, LINKED_ORGANIZATIONS_URLS.subgestores],
}

/**
 * Reordena SOLO las entradas de vínculos presentes en `items` (ya filtradas),
 * reutilizando las posiciones que ocupan; el resto no se mueve. Sin rol
 * principal conocido (o uno que no ordena, ej. Transportador) devuelve el
 * orden recibido.
 */
export function orderOrganizationItems<T extends { url: string }>(items: T[], primaryRoleCode: string | null | undefined): T[] {
  const order = primaryRoleCode ? ORDER_BY_PRIMARY_ROLE[primaryRoleCode] : undefined
  if (!order) return items

  const linked = items.filter((item) => order.includes(item.url)).sort((a, b) => order.indexOf(a.url) - order.indexOf(b.url))
  let next = 0
  return items.map((item) => (order.includes(item.url) ? linked[next++]! : item))
}

// Decisión del usuario (post spec 007, commit 5a2056a): las tres listas
// completas de vínculos son solo para el personal de EcoLink. Un usuario
// no-staff que llega a una de ellas va a la entrada equivalente de su
// perspectiva según los roles ACTIVOS de su organización; si no aplica
// ninguna, al inicio. El primer rol de cada regla es el del proveedor.
export type LegacyLinkList = 'generator_gestor' | 'generator_subgestor' | 'subgestor_gestor'

const LEGACY_LINK_LIST_TARGETS: Record<LegacyLinkList, [role: string, url: string][]> = {
  generator_gestor: [
    ['GESTOR', LINKED_ORGANIZATIONS_URLS.generadores],
    ['GENERATOR', LINKED_ORGANIZATIONS_URLS.gestores],
  ],
  generator_subgestor: [
    ['SUBGESTOR', LINKED_ORGANIZATIONS_URLS.generadores],
    ['GENERATOR', LINKED_ORGANIZATIONS_URLS.subgestores],
  ],
  subgestor_gestor: [
    ['SUBGESTOR', LINKED_ORGANIZATIONS_URLS.gestores],
    ['GESTOR', LINKED_ORGANIZATIONS_URLS.subgestores],
  ],
}

export function legacyLinkListRedirect(list: LegacyLinkList, businessRoles: string[]): string {
  return LEGACY_LINK_LIST_TARGETS[list].find(([role]) => businessRoles.includes(role))?.[1] ?? '/'
}

// Spec 017 (T006, research R7): filtro completo del menú, extraído de
// `components/app-sidebar.tsx` sin cambiar el comportamiento, para que Inicio
// ofrezca los mismos accesos directos (FR-010). Devuelve los grupos de módulo
// visibles, y luego "Plataforma" y "Catálogos del Sistema" si aplican, en el
// orden del menú.
export type VisibleSidebarGroup = {
  /** Código del módulo, o `PLATAFORMA` / `CATALOGOS_SISTEMA` (secciones fuera del mecanismo de módulos). */
  key: SidebarGroupCode | 'PLATAFORMA' | 'CATALOGOS_SISTEMA'
  label: string
  colorVar: string
  items: SidebarNavItem[]
}

export type SidebarVisibilityUser = Pick<
  AuthUser,
  | 'permissions'
  | 'is_platform_staff'
  | 'organization_enabled_sidebar_modules'
  | 'organization_business_roles'
  | 'organization_primary_business_role_code'
>

export function getVisibleSidebarGroups(user: SidebarVisibilityUser | null | undefined): VisibleSidebarGroup[] {
  // Mientras la sesión carga, user es null -- se trata igual que "sin
  // permisos"/"sin módulos habilitados" a propósito, para no mostrar ningún
  // grupo y ocultarlo un instante después (parpadeo).
  const userPermissions = user?.permissions ?? []
  // `permission` acepta un solo código o una lista (OR) -- necesario para
  // ítems accesibles por más de un permiso distinto (ej. "Carga Masiva de
  // Generadores", que un Subgestor ve con `generator_subgestor_relationships.create`
  // y un Gestor con `generator_gestor_relationships.create`).
  const hasRequiredPermission = (permission?: string | string[]) => {
    if (!permission) return true
    return Array.isArray(permission)
      ? permission.some((code) => userPermissions.includes(code))
      : userPermissions.includes(permission)
  }

  // Filtrado de DOS capas (reorganización del sidebar en 7 grupos temáticos,
  // 2026-09-28): (a) la organización del usuario debe tener el módulo
  // habilitado (`organization_enabled_sidebar_modules`, dato nuevo del
  // backend en GET /api/user) Y (b) el usuario debe tener al menos uno de
  // los permisos de algún ítem del grupo. `is_platform_staff` bypasa SOLO la
  // capa (a) -- staff de plataforma administra cualquier organización, así
  // que el "módulo habilitado" de una organización ajena no debería
  // esconderle nada; la capa (b) de permisos sigue aplicando igual.
  const isPlatformStaff = Boolean(user?.is_platform_staff)
  const enabledModules = new Set(user?.organization_enabled_sidebar_modules ?? [])
  const isModuleEnabledForUser = (code: SidebarModuleCode) => isPlatformStaff || enabledModules.has(code)

  // Spec 007 (research R4): tercera capa, DESPUÉS del permiso -- audiencia
  // (staff/tenant) y rol organizacional ACTIVO de la organización (FR-001..
  // 008). En "Organización", las entradas de vínculos se ordenan según el rol
  // principal (FR-006).
  const organizationContext = {
    isPlatformStaff,
    businessRoles: user?.organization_business_roles ?? [],
  }
  const primaryRoleCode = user?.organization_primary_business_role_code ?? null

  const moduleGroups: VisibleSidebarGroup[] = sidebarModuleGroups
    .map((group) => {
      const items = isModuleEnabledForUser(group.moduleCode ?? (group.code as SidebarModuleCode))
        ? group.items.filter(
            (item) => hasRequiredPermission(item.permission) && isItemVisibleForOrganization(item, organizationContext)
          )
        : []
      return {
        key: group.code,
        label: group.label,
        colorVar: group.colorVar,
        items: group.code === 'ORGANIZACION' ? orderOrganizationItems(items, primaryRoleCode) : items,
      }
    })
    .filter((group) => group.items.length > 0)

  // Criterio de visibilidad DISTINTO al resto de grupos -- `is_platform_staff`,
  // no `user.permissions` ni el mecanismo de módulos (ver `navPlatformItems`
  // en config/sidebar-nav.tsx).
  const platformItems = isPlatformStaff ? navPlatformItems : []
  // "Catálogos del Sistema" (2026-11-03): solo staff de EcoLink, y dentro de
  // eso, solo los ítems cuyo permiso tiene (ver config/sidebar-nav.tsx).
  const systemCatalogItems = isPlatformStaff ? navSystemCatalogItems.filter((item) => hasRequiredPermission(item.permission)) : []

  return [
    ...moduleGroups,
    ...(platformItems.length > 0
      ? [{ key: 'PLATAFORMA' as const, label: 'Plataforma', colorVar: '--sidebar-group-plataforma', items: platformItems }]
      : []),
    ...(systemCatalogItems.length > 0
      ? [
          {
            key: 'CATALOGOS_SISTEMA' as const,
            label: 'Catálogos del Sistema',
            colorVar: '--sidebar-group-catalogos-sistema',
            items: systemCatalogItems,
          },
        ]
      : []),
  ]
}
