import { render } from '@testing-library/react'
import { afterEach, describe, expect, test, vi } from 'vitest'

const screenMock = vi.fn()

vi.mock('@/components/page-title', () => ({ SetPageTitle: () => null }))

vi.mock('@/features/admin/conciliations/ConciliationsInboxScreen', () => ({
  ConciliationsInboxScreen: (props: Record<string, unknown>) => {
    screenMock(props)
    return null
  },
}))

import Page from './page'

afterEach(() => {
  vi.clearAllMocks()
})

// Spec 019 (T025, research R9/R11): `?tab=` desde la tarjeta de Inicio.
describe('página de Conciliación de pesos (spec 019 T025)', () => {
  test.each(['to_conciliate', 'awaiting_me', 'awaiting_other', 'open', 'agreed'])('pasa tab=%s a la pantalla', async (tab) => {
    render(await Page({ searchParams: Promise.resolve({ tab }) }))
    expect(screenMock).toHaveBeenCalledWith({ initialTab: tab })
  })

  test('sin pestaña, repetida o desconocida no la pasa', async () => {
    render(await Page({ searchParams: Promise.resolve({}) }))
    render(await Page({ searchParams: Promise.resolve({ tab: ['agreed', 'open'] }) }))
    render(await Page({ searchParams: Promise.resolve({ tab: 'otra' }) }))
    for (const call of screenMock.mock.calls) expect(call[0]).toEqual({ initialTab: undefined })
  })
})
