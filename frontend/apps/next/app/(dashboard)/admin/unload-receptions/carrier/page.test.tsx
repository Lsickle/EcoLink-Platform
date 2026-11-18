import { render } from '@testing-library/react'
import { afterEach, describe, expect, test, vi } from 'vitest'

const screenMock = vi.fn()

vi.mock('@/components/page-title', () => ({ SetPageTitle: () => null }))

vi.mock('@/features/admin/unload-receptions/CarrierUnloadFollowUpScreen', () => ({
  CarrierUnloadFollowUpScreen: (props: Record<string, unknown>) => {
    screenMock(props)
    return null
  },
}))

import AdminCarrierUnloadFollowUpPage from './page'

afterEach(() => {
  vi.clearAllMocks()
})

// Spec 017 (T016, aclaración 8): `?since=30d` desde la tarjeta de Inicio.
describe('página de Descargues por resolver', () => {
  test('pasa since=30d de la URL a la pantalla', async () => {
    render(await AdminCarrierUnloadFollowUpPage({ searchParams: Promise.resolve({ since: '30d' }) }))

    expect(screenMock).toHaveBeenCalledWith({ initialSince: '30d' })
  })

  test('sin el parámetro, o con otro valor, no filtra (igual que desde el menú)', async () => {
    render(await AdminCarrierUnloadFollowUpPage({ searchParams: Promise.resolve({}) }))
    render(await AdminCarrierUnloadFollowUpPage({ searchParams: Promise.resolve({ since: '7d' }) }))

    expect(screenMock).toHaveBeenNthCalledWith(1, { initialSince: undefined })
    expect(screenMock).toHaveBeenNthCalledWith(2, { initialSince: undefined })
  })
})
