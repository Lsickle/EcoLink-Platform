import { render } from '@testing-library/react'
import { afterEach, describe, expect, test, vi } from 'vitest'

const screenMock = vi.fn()

vi.mock('@/components/page-title', () => ({ SetPageTitle: () => null }))

vi.mock('@/features/admin/unload-requests/reception-calendar/ReceptionCalendarScreen', () => ({
  ReceptionCalendarScreen: (props: Record<string, unknown>) => {
    screenMock(props)
    return null
  },
}))

import Page from './page'

afterEach(() => {
  vi.clearAllMocks()
})

// Spec 017 (T025, research R5): `?date=` desde "Citas de recepción de hoy".
describe('página del Calendario de Recepciones (spec 017 T025)', () => {
  test('pasa la fecha de la URL a la pantalla', async () => {
    render(await Page({ searchParams: Promise.resolve({ date: '2026-11-17' }) }))

    expect(screenMock).toHaveBeenCalledWith({ initialDate: '2026-11-17', initialBranchId: undefined })
  })

  test('sin fecha o con valores repetidos no la pasa', async () => {
    render(await Page({ searchParams: Promise.resolve({}) }))
    render(await Page({ searchParams: Promise.resolve({ date: ['2026-11-17', '2026-11-18'] }) }))

    for (const call of screenMock.mock.calls) expect(call[0]).toEqual({ initialDate: undefined, initialBranchId: undefined })
  })

  // Spec 017 (aclaración 16): `?branch={id}` desde "Citas de hoy".
  test('pasa la planta de la URL como número; un valor no numérico se ignora', async () => {
    render(await Page({ searchParams: Promise.resolve({ date: '2026-11-17', branch: '27' }) }))
    render(await Page({ searchParams: Promise.resolve({ branch: 'abc' }) }))
    render(await Page({ searchParams: Promise.resolve({ branch: '-3' }) }))

    expect(screenMock).toHaveBeenNthCalledWith(1, { initialDate: '2026-11-17', initialBranchId: 27 })
    expect(screenMock.mock.calls[1]?.[0].initialBranchId).toBeUndefined()
    expect(screenMock.mock.calls[2]?.[0].initialBranchId).toBeUndefined()
  })
})
