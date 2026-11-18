import type { AuthUser } from 'app/features/auth/api'

// Spec 017 (T022/T025, research R5, aclaración 6): los listados destino de las
// tarjetas de Inicio leen su filtro de la URL (`page.tsx` -> prop `initial…`
// -> `useState`), para que el clic abra la lista con el mismo número.

/** Valor del select de estado que significa `awaiting=me` (no es un estado). */
export const AWAITING_ME_FILTER = 'awaiting:me'
export const AWAITING_ME_LABEL = 'Esperando mi decisión'

/** Un solo valor no vacío de `searchParams`; repetidos o vacíos se ignoran. */
export function singleSearchParam(value: string | string[] | undefined): string | undefined {
  return typeof value === 'string' && value !== '' ? value : undefined
}

/**
 * La opción "Esperando mi decisión" solo tiene sentido para quien decide:
 * organizaciones con perspectiva Gestor o Subgestor (las tarjetas que enlazan
 * aquí, data-model). Al staff no se le ofrece porque el backend la ignora.
 */
export function canFilterAwaitingMe(
  user: Pick<AuthUser, 'is_platform_staff' | 'organization_business_roles'> | null | undefined
): boolean {
  if (!user || user.is_platform_staff) return false
  const roles = user.organization_business_roles ?? []
  return roles.includes('GESTOR') || roles.includes('SUBGESTOR')
}

/**
 * Valor inicial del select. `awaiting=me` y `status` viven en el mismo select,
 * así que con ambos en la URL gana `awaiting` (ninguna tarjeta manda los dos).
 */
export function initialFilterValue({
  awaiting,
  status,
  canAwait,
}: {
  awaiting?: 'me'
  status?: string
  canAwait: boolean
}): string {
  if (awaiting === 'me' && canAwait) return AWAITING_ME_FILTER
  return status ?? 'all'
}

/**
 * Un código de estado que llega por la URL y no está entre las opciones fijas
 * (p. ej. uno que agregue el backend, como `in_progress`) se agrega al final
 * con su etiqueta conocida o, si no, con el código tal cual.
 */
export function withUrlOption<T extends { value: string; label: string }>(
  options: T[],
  code: string | undefined,
  labels: Record<string, string> = {}
): (T | { value: string; label: string })[] {
  if (!code || code === 'all' || code === AWAITING_ME_FILTER || options.some((option) => option.value === code)) return options
  return [...options, { value: code, label: labels[code] ?? code }]
}

/** Parámetros del listado según el valor del select. */
export function listFilterParams(value: string): { status?: string; awaiting?: 'me' } {
  if (value === AWAITING_ME_FILTER) return { awaiting: 'me' }
  if (value === 'all') return {}
  return { status: value }
}

/**
 * URL del listado que conserva el filtro del select (al quitar otro filtro de
 * la URL). `statusParam`: nombre del parámetro del estado en esa lista
 * (Evaluaciones usa `technical_status`).
 */
export function listFilterUrl(path: string, value: string, statusParam = 'status'): string {
  const { status, awaiting } = listFilterParams(value)
  if (awaiting) return `${path}?awaiting=${awaiting}`
  if (status) return `${path}?${statusParam}=${encodeURIComponent(status)}`
  return path
}
