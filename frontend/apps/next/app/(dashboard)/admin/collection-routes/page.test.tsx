import { render } from '@testing-library/react'
import { afterEach, describe, expect, test, vi } from 'vitest'

const screenMock = vi.fn()

vi.mock('@/components/page-title', () => ({ SetPageTitle: () => null }))

vi.mock('@/features/admin/collection-routes/CollectionRouteBoardScreen', () => ({
  CollectionRouteBoardScreen: (props: Record<string, unknown>) => {
    screenMock(props)
    return null
  },
}))

import AdminCollectionRoutesPage from './page'

afterEach(() => {
  vi.clearAllMocks()
})

// Spec 012 (R10) `?date=` y spec 017 (T015, research R5) `?panel=pending`.
describe('página del Planificador de recorridos', () => {
  test('pasa la fecha y el panel de pendientes de la URL a la pantalla', async () => {
    render(await AdminCollectionRoutesPage({ searchParams: Promise.resolve({ date: '2026-11-17', panel: 'pending' }) }))

    expect(screenMock).toHaveBeenCalledWith({ initialDate: '2026-11-17', initialPanel: 'pending' })
  })

  test('ignora un panel desconocido o repetido', async () => {
    render(await AdminCollectionRoutesPage({ searchParams: Promise.resolve({ panel: 'otro' }) }))
    render(await AdminCollectionRoutesPage({ searchParams: Promise.resolve({ panel: ['pending', 'pending'] }) }))

    expect(screenMock).toHaveBeenNthCalledWith(1, { initialDate: undefined, initialPanel: undefined })
    expect(screenMock).toHaveBeenNthCalledWith(2, { initialDate: undefined, initialPanel: undefined })
  })
})
