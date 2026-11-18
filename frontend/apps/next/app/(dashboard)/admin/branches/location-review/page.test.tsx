import { render } from '@testing-library/react'
import { afterEach, describe, expect, test, vi } from 'vitest'

const screenMock = vi.fn()

vi.mock('@/components/page-title', () => ({ SetPageTitle: () => null }))

vi.mock('@/features/admin/branch-geolocation/LocationReviewScreen', () => ({
  LocationReviewScreen: (props: Record<string, unknown>) => {
    screenMock(props)
    return null
  },
}))

import Page from './page'

afterEach(() => {
  vi.clearAllMocks()
})

// Spec 017 (aclaración 25): `?scope=own|schedulable` desde las tarjetas de sedes.
describe('página de Sedes por confirmar (spec 017)', () => {
  test.each(['own', 'schedulable'])('pasa scope=%s a la pantalla', async (scope) => {
    render(await Page({ searchParams: Promise.resolve({ scope }) }))

    expect(screenMock).toHaveBeenCalledWith({ initialScope: scope })
  })

  test('sin parámetro, repetido o desconocido no lo pasa', async () => {
    render(await Page({ searchParams: Promise.resolve({}) }))
    render(await Page({ searchParams: Promise.resolve({ scope: ['own', 'own'] }) }))
    render(await Page({ searchParams: Promise.resolve({ scope: 'all' }) }))

    for (const call of screenMock.mock.calls) expect(call[0]).toEqual({ initialScope: undefined })
  })
})
