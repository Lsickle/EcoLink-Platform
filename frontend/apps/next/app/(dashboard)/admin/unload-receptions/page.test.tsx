import { render } from '@testing-library/react'
import { afterEach, describe, expect, test, vi } from 'vitest'

const screenMock = vi.fn()

vi.mock('@/components/page-title', () => ({ SetPageTitle: () => null }))

vi.mock('@/features/admin/unload-receptions/UnloadReceptionsListScreen', () => ({
  UnloadReceptionsListScreen: (props: Record<string, unknown>) => {
    screenMock(props)
    return null
  },
}))

import Page from './page'

afterEach(() => {
  vi.clearAllMocks()
})

// Spec 017 (T025, research R5): `?status=DECLARED` desde "Recepciones por registrar".
describe('página de Recepciones por registrar (spec 017 T025)', () => {
  test.each(['DECLARED', 'WEIGHED', 'CLOSED'])('pasa status=%s a la pantalla', async (status) => {
    render(await Page({ searchParams: Promise.resolve({ status }) }))

    expect(screenMock).toHaveBeenCalledWith({ initialStatus: status })
  })

  test('sin estado, repetido o desconocido no lo pasa', async () => {
    render(await Page({ searchParams: Promise.resolve({}) }))
    render(await Page({ searchParams: Promise.resolve({ status: ['DECLARED', 'CLOSED'] }) }))
    render(await Page({ searchParams: Promise.resolve({ status: 'OPEN' }) }))

    for (const call of screenMock.mock.calls) expect(call[0]).toEqual({ initialStatus: undefined })
  })
})
