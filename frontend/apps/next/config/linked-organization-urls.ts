// Rutas de las tres entradas de vínculos por perspectiva (spec 007). Archivo
// aparte para que `sidebar-nav.tsx` no dependa de `sidebar-visibility.ts`,
// que a su vez lee los grupos del menú (spec 017, `getVisibleSidebarGroups`):
// sin esto habría un ciclo de imports.
export const LINKED_ORGANIZATIONS_URLS = {
  gestores: '/admin/linked-organizations/gestores',
  generadores: '/admin/linked-organizations/generadores',
  subgestores: '/admin/linked-organizations/subgestores',
} as const
