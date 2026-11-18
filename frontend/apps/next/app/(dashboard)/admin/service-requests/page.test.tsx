import { render } from '@testing-library/react'
import { afterEach, describe, expect, test, vi } from 'vitest'

const screenMock = vi.fn()

vi.mock('@/components/page-title', () => ({ SetPageTitle: () => null }))

vi.mock('@/features/admin/service-requests/ServiceRequestsListScreen', () => ({
  ServiceRequestsListScreen: (props: Record<string, unknown>) => {
    screenMock(props)
    return null
  },
}))

import Page from './page'

afterEach(() => {
  vi.clearAllMocks()
})

// Spec 017 (T022, aclaración 6): filtros de la URL desde las tarjetas de Inicio.
describe('página service-requests: filtros de la URL (spec 017 T022)', () => {
  test('pasa los filtros de la URL a la pantalla', async () => {
    render(await Page({ searchParams: Promise.resolve({ awaiting: 'me', status: 'in_progress' }) }))

    expect(screenMock).toHaveBeenCalledWith({ initialAwaiting: 'me', initialStatus: 'in_progress', initialOwn: false })
  })

  test('sin parámetros, o con valores repetidos o desconocidos, no filtra', async () => {
    render(await Page({ searchParams: Promise.resolve({}) }))
    render(await Page({ searchParams: Promise.resolve({ awaiting: ['me', 'me'], status: ['A', 'B'] }) }))
    render(await Page({ searchParams: Promise.resolve({ awaiting: 'otro' }) }))

    for (const call of screenMock.mock.calls) expect(call[0]).toEqual({ initialAwaiting: undefined, initialStatus: undefined, initialOwn: false })
  })

  // Spec 017 (aclaraciones 14–15): `?own=1` desde "en curso" de Inicio.
  test('own=1 pasa como initialOwn; otro valor no', async () => {
    render(await Page({ searchParams: Promise.resolve({ status: 'in_progress', own: '1' }) }))
    render(await Page({ searchParams: Promise.resolve({ own: 'si' }) }))

    expect(screenMock).toHaveBeenNthCalledWith(1, expect.objectContaining({ initialStatus: 'in_progress', initialOwn: true }))
    expect(screenMock.mock.calls[1]?.[0].initialOwn).toBe(false)
  })
})
