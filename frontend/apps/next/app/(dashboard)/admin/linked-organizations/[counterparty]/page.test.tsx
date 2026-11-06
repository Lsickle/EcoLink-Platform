import { render } from '@testing-library/react'
import { afterEach, describe, expect, test, vi } from 'vitest'

const setPageTitleMock = vi.fn()
const screenMock = vi.fn()
const notFoundMock = vi.fn(() => {
  throw new Error('NEXT_NOT_FOUND')
})

vi.mock('next/navigation', () => ({ notFound: () => notFoundMock() }))

vi.mock('@/components/page-title', () => ({
  SetPageTitle: ({ title }: { title: string }) => {
    setPageTitleMock(title)
    return null
  },
}))

vi.mock('@/features/admin/linked-organizations/LinkedOrganizationsScreen', () => ({
  LinkedOrganizationsScreen: ({ counterparty }: { counterparty: string }) => {
    screenMock(counterparty)
    return null
  },
}))

import LinkedOrganizationsPage from './page'

afterEach(() => {
  vi.clearAllMocks()
})

// Spec 007 (research R5): una ruta parametrizada por contraparte.
describe('página de vínculos por perspectiva', () => {
  test.each([
    ['gestores', 'Gestores'],
    ['generadores', 'Generadores'],
    ['subgestores', 'Subgestores'],
  ])('%s usa el título "%s" y pasa la contraparte a la pantalla', async (counterparty, title) => {
    render(await LinkedOrganizationsPage({ params: Promise.resolve({ counterparty }) }))

    expect(setPageTitleMock).toHaveBeenCalledWith(title)
    expect(screenMock).toHaveBeenCalledWith(counterparty)
    expect(notFoundMock).not.toHaveBeenCalled()
  })

  test('responde 404 con una contraparte inválida', async () => {
    await expect(LinkedOrganizationsPage({ params: Promise.resolve({ counterparty: 'transportadores' }) })).rejects.toThrow(
      'NEXT_NOT_FOUND'
    )
    expect(notFoundMock).toHaveBeenCalled()
    expect(screenMock).not.toHaveBeenCalled()
  })
})
