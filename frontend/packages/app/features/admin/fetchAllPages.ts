import type { Paginated } from './types'

/**
 * Trae TODAS las páginas de un listado paginado y devuelve sus elementos en
 * orden. Para catálogos que una pantalla necesita completos (p. ej. todos los
 * permisos para asignarlos a un rol), en vez de pedir una sola página con un
 * `perPage` "suficientemente grande" que el catálogo termina superando.
 *
 * Bug que lo originó (2026-11-03): la Matriz de Permisos pedía 100 de 133
 * permisos, y el Detalle de Rol y el asistente "Crear Rol" 50 -- los demás
 * no aparecían y no se podían asignar.
 *
 * Las páginas se piden en secuencia: con el `perPage` de los llamadores son
 * pocas, y así no se dispara el rate limit. Si una falla, falla todo: nunca
 * se devuelve un catálogo a medias como si estuviera completo.
 */
export async function fetchAllPages<T>(fetchPage: (page: number) => Promise<Paginated<T>>): Promise<T[]> {
  const first = await fetchPage(1)
  const items = [...first.data]

  for (let page = 2; page <= first.last_page; page++) {
    const next = await fetchPage(page)
    items.push(...next.data)
  }

  return items
}
