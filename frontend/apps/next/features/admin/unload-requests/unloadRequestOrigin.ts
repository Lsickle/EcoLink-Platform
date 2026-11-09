import type { AdminUnloadRequestItem } from 'app/features/admin/api'

/**
 * Spec 012: la Solicitud de Descargue agrupada de un recorrido
 * (`transport_route_id` no nulo) no tiene sede de origen en la cabecera
 * (`origin_branch_id` NULL): cada línea trae su sede y su Generador.
 */
export function isRouteUnloadRequest(request: { transport_route_id?: number | null } | null | undefined): boolean {
  return request?.transport_route_id != null
}

/** Las líneas traen el nombre de su sede de origen (se pinta por línea). */
export function itemsHaveOriginBranch(items: AdminUnloadRequestItem[]): boolean {
  return items.some((item) => Boolean(item.origin_branch?.name))
}

/**
 * Texto de "Sede de Origen" en la cabecera del detalle. En una UR de
 * recorrido sin sede en la cabecera nunca queda en "—" sin explicación.
 */
export function originBranchLabel(detail: {
  transport_route_id?: number | null
  origin_branch: { name: string } | null
  items: AdminUnloadRequestItem[]
}): string {
  if (detail.origin_branch?.name) return detail.origin_branch.name
  if (!isRouteUnloadRequest(detail)) return '—'
  return itemsHaveOriginBranch(detail.items) ? 'Varias sedes (ver líneas)' : 'Varias sedes del recorrido'
}

/** "Generador" de la cita: en una UR de recorrido el backend no envía uno solo. */
export const ROUTE_GENERATORS_LABEL = 'Varios generadores del recorrido'
