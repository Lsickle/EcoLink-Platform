import { describe, expect, test, vi } from 'vitest'
import { fetchAllPages } from './fetchAllPages'

function page<T>(data: T[], currentPage: number, lastPage: number) {
  return { data, current_page: currentPage, last_page: lastPage, total: 0, per_page: data.length }
}

// Bug (2026-11-03): la Matriz de Permisos, el Detalle de Rol y el asistente
// "Crear Rol" pedían una sola página del catálogo (100 o 50 de 133
// permisos) y los demás no aparecían.
describe('fetchAllPages', () => {
  test('junta todas las páginas en orden', async () => {
    const fetchPage = vi.fn((pageNumber: number) =>
      Promise.resolve(page([`p${pageNumber}a`, `p${pageNumber}b`], pageNumber, 3))
    )

    expect(await fetchAllPages(fetchPage)).toEqual(['p1a', 'p1b', 'p2a', 'p2b', 'p3a', 'p3b'])
    expect(fetchPage.mock.calls.map(([pageNumber]) => pageNumber)).toEqual([1, 2, 3])
  })

  test('con una sola página hace una sola petición', async () => {
    const fetchPage = vi.fn(() => Promise.resolve(page(['único'], 1, 1)))

    expect(await fetchAllPages(fetchPage)).toEqual(['único'])
    expect(fetchPage).toHaveBeenCalledTimes(1)
  })

  test('si una página falla, falla todo (no devuelve un catálogo a medias)', async () => {
    const fetchPage = vi.fn((pageNumber: number) =>
      pageNumber === 2 ? Promise.reject(new Error('caída')) : Promise.resolve(page(['a'], pageNumber, 2))
    )

    await expect(fetchAllPages(fetchPage)).rejects.toThrow('caída')
  })
})
