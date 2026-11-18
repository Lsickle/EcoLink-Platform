import { render } from '@testing-library/react'
import { afterEach, describe, expect, test, vi } from 'vitest'

const screenMock = vi.fn()

vi.mock('@/components/page-title', () => ({ SetPageTitle: () => null }))
vi.mock('@/features/admin/waste/EvaluationRequestsPanel', () => ({ EvaluationRequestsPanel: () => null }))
vi.mock('@/features/admin/waste/TreatmentApprovalsListScreen', () => ({
  TreatmentApprovalsListScreen: (props: Record<string, unknown>) => {
    screenMock(props)
    return null
  },
}))

import Page from './page'

afterEach(() => {
  vi.clearAllMocks()
})

// Spec 017 (T022, aclaración 6): filtros de la URL desde las tarjetas de Inicio.
describe('página treatment-approvals: filtros de la URL (spec 017 T022)', () => {
  test('pasa los filtros de la URL a la pantalla', async () => {
    render(await Page({ searchParams: Promise.resolve({ awaiting: 'me' }) }))

    expect(screenMock).toHaveBeenCalledWith({ initialAwaiting: 'me' })
  })

  test('sin parámetros, o con valores repetidos o desconocidos, no filtra', async () => {
    render(await Page({ searchParams: Promise.resolve({}) }))
    render(await Page({ searchParams: Promise.resolve({ awaiting: ['me', 'me'], status: ['A', 'B'] }) }))
    render(await Page({ searchParams: Promise.resolve({ awaiting: 'otro' }) }))

    for (const call of screenMock.mock.calls) expect(call[0]).toEqual({ initialAwaiting: undefined })
  })

  // Spec 017 (`evaluations_waiting`): `?technical_status=PENDING&perspective=owner`.
  test('pasa el estado técnico y la perspectiva owner; otra perspectiva no', async () => {
    render(await Page({ searchParams: Promise.resolve({ technical_status: 'PENDING', perspective: 'owner' }) }))
    render(await Page({ searchParams: Promise.resolve({ perspective: 'gestor' }) }))

    expect(screenMock).toHaveBeenNthCalledWith(1, expect.objectContaining({ initialTechnicalStatus: 'PENDING', initialPerspective: 'owner' }))
    expect(screenMock.mock.calls[1]?.[0].initialPerspective).toBeUndefined()
  })
})
