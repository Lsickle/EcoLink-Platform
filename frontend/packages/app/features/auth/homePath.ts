import type { AuthUser } from './api'

// Spec 014 (T061b, M9): permisos del rol Conductor/Auxiliar
// (`RolePermissionSeeder::CONDUCTOR_AUXILIAR_PERMISSION_CODES`).
const CREW_ONLY_PERMISSIONS = new Set([
  'transport_routes.execute',
  'transport_routes.read_assigned',
  'manifest_loads.sign',
  'manifest_loads.read',
])

export const MY_ROUTES_PATH = '/admin/my-routes'

/**
 * A dónde va el usuario al iniciar sesión. Quien solo tiene el acceso de
 * Conductor/Auxiliar (`transport_routes.read_assigned` y nada fuera de ese
 * rol) va directo a "Mis recorridos": Inicio es todavía un panel provisional.
 * Un usuario con otro rol además (Logística, Administrador; aclaración 39) o
 * el personal de EcoLink sigue yendo a Inicio. Solo navegación: el backend
 * decide igual (403).
 */
export function homePathFor(user: Pick<AuthUser, 'permissions' | 'is_platform_staff'> | null | undefined): string {
  const permissions = user?.permissions ?? []
  if (!user || user.is_platform_staff) return '/'
  if (!permissions.includes('transport_routes.read_assigned')) return '/'
  return permissions.every((permission) => CREW_ONLY_PERMISSIONS.has(permission)) ? MY_ROUTES_PATH : '/'
}
