import { render } from '@testing-library/react'
import { afterEach, describe, expect, test, vi } from 'vitest'

const screenMock = vi.fn()

vi.mock('@/components/page-title', () => ({ SetPageTitle: () => null }))

vi.mock('@/features/admin/OrganizationsListScreen', () => ({
  OrganizationsListScreen: (props: Record<string, unknown>) => {
    screenMock(props)
    return null
  },
}))

import AdminOrganizationsPage from './page'

afterEach(() => {
  vi.clearAllMocks()
})

// Spec 017 (T031, research R5): `?status=PRO&active=0` desde la tarjeta de Inicio.
describe('página de Organizaciones', () => {
  test('pasa el estado y "sin activar" de la URL a la pantalla', async () => {
    render(await AdminOrganizationsPage({ searchParams: Promise.resolve({ status: 'PRO', active: '0' }) }))

    expect(screenMock).toHaveBeenCalledWith({ initialStatus: 'PRO', initialInactiveOnly: true })
  })

  test('sin parámetros, o con valores repetidos o desconocidos, no filtra', async () => {
    render(await AdminOrganizationsPage({ searchParams: Promise.resolve({}) }))
    render(await AdminOrganizationsPage({ searchParams: Promise.resolve({ status: ['PRO', 'ACT'], active: '1' }) }))

    expect(screenMock).toHaveBeenNthCalledWith(1, { initialStatus: undefined, initialInactiveOnly: false })
    expect(screenMock).toHaveBeenNthCalledWith(2, { initialStatus: undefined, initialInactiveOnly: false })
  })
})
