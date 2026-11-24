import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import { beforeEach, describe, expect, test, vi } from 'vitest'
import { WeightDistributionBadge } from './WeightDistributionBadge'

const requestMock = vi.fn()
const pushMock = vi.fn()

vi.mock('app/features/admin/weightDistributionApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/weightDistributionApi')>()
  return { ...actual, requestWeightDistribution: (...args: unknown[]) => requestMock(...args) }
})

vi.mock('next/navigation', () => ({
  useRouter: () => ({ push: pushMock, replace: vi.fn() }),
}))

// Spec 020 (T045, FR-023, contracts §7): estado de la distribución en el
// descargue (spec 015) y la conciliación (spec 019).
describe('WeightDistributionBadge (spec 020, T045)', () => {
  beforeEach(() => {
    requestMock.mockReset()
    pushMock.mockReset()
  })

  test.each([
    ['AWAITING_CONCILIATION', null, 'Esperando conciliación'],
    ['NOT_PREPARED', null, 'Sin preparar'],
    ['PENDING', 'SUBGESTOR', 'Por distribuir'],
    ['DRAFT', 'SUBGESTOR', 'Borrador'],
    ['CONFIRMED', 'SUBGESTOR', 'Confirmada'],
    ['CONFIRMED', 'AUTOMATIC', 'Automática'],
  ] as const)('%s (%s): "%s"', (status, mode, label) => {
    render(<WeightDistributionBadge distribution={{ status, mode }} />)
    expect(screen.getByText(label)).toBeInTheDocument()
  })

  test('con uuid enlaza a la distribución', () => {
    render(<WeightDistributionBadge distribution={{ status: 'DRAFT', mode: 'SUBGESTOR', uuid: 'wd-1', can_request: false }} />)
    expect(screen.getByRole('link', { name: 'Borrador' })).toHaveAttribute('href', '/admin/weight-distributions/wd-1')
  })

  test('sin uuid (o sin weight_distributions.read) no hay enlace', () => {
    render(<WeightDistributionBadge distribution={{ status: 'CONFIRMED' }} />)
    expect(screen.getByText('Confirmada')).toBeInTheDocument()
    expect(screen.queryByRole('link')).not.toBeInTheDocument()
  })

  test('con can_request y el uuid del descargue: "Solicitar distribución" y abre la matriz', async () => {
    requestMock.mockResolvedValue({ uuid: 'wd-new' })
    render(<WeightDistributionBadge distribution={{ status: 'NOT_PREPARED', mode: 'SUBGESTOR', uuid: null, can_request: true }} receptionUuid="r-1" />)
    fireEvent.click(screen.getByRole('button', { name: 'Solicitar distribución' }))
    await waitFor(() => expect(requestMock).toHaveBeenCalledWith('r-1'))
    await waitFor(() => expect(pushMock).toHaveBeenCalledWith('/admin/weight-distributions/wd-new'))
  })

  test('sin can_request, o sin el uuid del descargue, no hay botón', () => {
    const { rerender } = render(
      <WeightDistributionBadge distribution={{ status: 'NOT_PREPARED', can_request: false }} receptionUuid="r-1" />
    )
    expect(screen.queryByRole('button')).not.toBeInTheDocument()
    rerender(<WeightDistributionBadge distribution={{ status: 'NOT_PREPARED', can_request: true }} />)
    expect(screen.queryByRole('button')).not.toBeInTheDocument()
  })
})
