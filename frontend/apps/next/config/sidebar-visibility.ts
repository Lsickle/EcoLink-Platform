// Spec 007 (research R4): visibilidad del menú por audiencia y por rol
// organizacional, y orden de las entradas de vínculos por rol principal.
// Lógica pura, sin React -- la aplica `components/app-sidebar.tsx` DESPUÉS
// del filtro por permiso (`hasRequiredPermission`). El menú solo decide qué
// mostrar; la seguridad la pone el backend (research R1/R2).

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

export const LINKED_ORGANIZATIONS_URLS = {
  gestores: '/admin/linked-organizations/gestores',
  generadores: '/admin/linked-organizations/generadores',
  subgestores: '/admin/linked-organizations/subgestores',
} as const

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
