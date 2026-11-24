import { fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { beforeEach, describe, expect, test, vi } from 'vitest'
import { ApiValidationError } from 'app/lib/api-client'
import { WeightDistributionsInboxScreen } from './WeightDistributionsInboxScreen'
import { inboxPage, inboxRow, weightDistributionDetail } from './weightDistributionTestFixtures'

const listMock = vi.fn()
const requestMock = vi.fn()
const replaceMock = vi.fn()
const pushMock = vi.fn()

vi.mock('app/features/admin/weightDistributionApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/weightDistributionApi')>()
  return {
    ...actual,
    listWeightDistributions: (...args: unknown[]) => listMock(...args),
    requestWeightDistribution: (...args: unknown[]) => requestMock(...args),
  }
})

vi.mock('next/navigation', () => ({
  useRouter: () => ({ push: pushMock, replace: replaceMock }),
}))

vi.mock('app/provider/auth', () => ({
  useRequireAuth: () => ({
    isAuthorized: true,
    user: { id: 7, tenant_organization_id: 1, is_platform_staff: false, permissions: ['weight_distributions.read'] },
    isLoading: false,
  }),
}))

const NEEDS_PREPARATION = inboxRow({ uuid: null, status: null, mode: null, needs_preparation: true })

// Spec 020 (T044, US4, FR-020, FR-024, contracts §1 y §1b): bandeja "Distribución de pesos".
describe('WeightDistributionsInboxScreen (spec 020, T044)', () => {
  beforeEach(() => {
    listMock.mockReset()
    requestMock.mockReset()
    replaceMock.mockReset()
    pushMock.mockReset()
    listMock.mockResolvedValue(inboxPage([inboxRow()]))
  })

  test('cuatro pestañas con sus conteos; por defecto "Por distribuir"', async () => {
    render(<WeightDistributionsInboxScreen />)
    await waitFor(() => expect(listMock).toHaveBeenCalledWith({ tab: 'pending', page: 1 }))
    const tabs = await screen.findAllByRole('tab')
    await waitFor(() =>
      expect(tabs.map((tab) => tab.textContent?.trim())).toEqual([
        'Por distribuir3',
        'En borrador1',
        'Confirmadas12',
        'Esperando conciliación2',
      ])
    )
    expect(screen.getByRole('tab', { name: /^Por distribuir/ })).toHaveAttribute('aria-selected', 'true')
  })

  test('la pestaña de la URL gana, y cambiar de pestaña actualiza `?tab=`', async () => {
    render(<WeightDistributionsInboxScreen initialTab="confirmed" />)
    expect(await screen.findByRole('tab', { name: /^Confirmadas/ })).toHaveAttribute('aria-selected', 'true')
    await waitFor(() => expect(listMock).toHaveBeenCalledWith({ tab: 'confirmed', page: 1 }))
    fireEvent.click(screen.getByRole('tab', { name: /^En borrador/ }))
    await waitFor(() => expect(listMock).toHaveBeenLastCalledWith({ tab: 'draft', page: 1 }))
    expect(replaceMock).toHaveBeenCalledWith('/admin/weight-distributions?tab=draft', { scroll: false })
  })

  test('columnas de §1 y el recorrido enlaza a la distribución', async () => {
    listMock.mockResolvedValue(inboxPage([inboxRow({ status: { code: 'DRAFT', name: 'Borrador' }, draft_saved_at: '2026-11-15T15:00:00Z' })]))
    render(<WeightDistributionsInboxScreen initialTab="draft" />)
    const table = await screen.findByRole('table', { name: 'Distribuciones' })
    expect(within(table).getAllByRole('columnheader').map((cell) => cell.textContent)).toEqual([
      'Fecha de pesaje',
      'Recorrido',
      'Planta receptora',
      'Grupos',
      'Generadores',
      'Total a distribuir',
      'Estado',
      'Modo',
      'Acciones',
    ])
    const cells = within(within(table).getAllByRole('row')[1]!).getAllByRole('cell')
    expect(cells.slice(0, 8).map((cell) => cell.textContent)).toEqual([
      '15/11/2026, 09:00',
      'REC-2026-0007',
      'Planta Norte',
      '2',
      '5',
      '1.234,5 kg',
      'Borrador',
      'Por el Subgestor',
    ])
    expect(within(table).getByRole('link', { name: 'REC-2026-0007' })).toHaveAttribute('href', '/admin/weight-distributions/wd-1')
  })

  test('"Por distribuir": una distribución preparada se muestra como "Por distribuir"', async () => {
    render(<WeightDistributionsInboxScreen />)
    const table = await screen.findByRole('table', { name: 'Distribuciones' })
    expect(within(table).getByText('Por distribuir')).toBeInTheDocument()
  })

  test('automática confirmada: modo "Automática"', async () => {
    listMock.mockResolvedValue(inboxPage([inboxRow({ mode: 'AUTOMATIC', status: { code: 'CONFIRMED', name: 'Confirmada' } })]))
    render(<WeightDistributionsInboxScreen initialTab="confirmed" />)
    const table = await screen.findByRole('table', { name: 'Distribuciones' })
    expect(within(table).getByText('Automática')).toBeInTheDocument()
    expect(within(table).getByText('Confirmada')).toBeInTheDocument()
  })

  test('"Esperando conciliación": filas sin enlace a la matriz', async () => {
    listMock.mockResolvedValue(inboxPage([inboxRow({ uuid: null, status: null, mode: null })]))
    render(<WeightDistributionsInboxScreen initialTab="awaiting_conciliation" />)
    const table = await screen.findByRole('table', { name: 'Distribuciones' })
    expect(within(table).queryByRole('link')).not.toBeInTheDocument()
    expect(within(table).getByText('REC-2026-0007')).toBeInTheDocument()
    expect(within(table).getByText('Esperando conciliación')).toBeInTheDocument()
  })

  test.each([
    ['pending', 'No hay descargues por distribuir.'],
    ['draft', 'No hay distribuciones en borrador.'],
    ['confirmed', 'No hay distribuciones confirmadas.'],
    ['awaiting_conciliation', 'No hay descargues esperando conciliación.'],
  ] as const)('estado vacío de %s', async (tab, text) => {
    listMock.mockResolvedValue(inboxPage([]))
    render(<WeightDistributionsInboxScreen initialTab={tab} />)
    expect(await screen.findByText(text)).toBeInTheDocument()
  })

  describe('sin preparar (FR-024)', () => {
    test('muestra "Sin preparar", sin enlace, y con can_manage el botón "Solicitar distribución" abre la matriz creada', async () => {
      listMock.mockResolvedValue(inboxPage([NEEDS_PREPARATION]))
      requestMock.mockResolvedValue(weightDistributionDetail({ uuid: 'wd-new' }))
      render(<WeightDistributionsInboxScreen />)
      const table = await screen.findByRole('table', { name: 'Distribuciones' })
      expect(within(table).getByText('Sin preparar')).toBeInTheDocument()
      expect(within(table).queryByRole('link')).not.toBeInTheDocument()
      fireEvent.click(within(table).getByRole('button', { name: 'Solicitar distribución' }))
      await waitFor(() => expect(requestMock).toHaveBeenCalledWith('r-1'))
      await waitFor(() => expect(pushMock).toHaveBeenCalledWith('/admin/weight-distributions/wd-new'))
    })

    test('sin can_manage no hay botón', async () => {
      listMock.mockResolvedValue(inboxPage([{ ...NEEDS_PREPARATION, can_manage: false }]))
      render(<WeightDistributionsInboxScreen />)
      const table = await screen.findByRole('table', { name: 'Distribuciones' })
      expect(within(table).getByText('Sin preparar')).toBeInTheDocument()
      expect(within(table).queryByRole('button', { name: 'Solicitar distribución' })).not.toBeInTheDocument()
    })

    test('422 NOT_READY: aviso y no navega', async () => {
      listMock.mockResolvedValue(inboxPage([NEEDS_PREPARATION]))
      requestMock.mockRejectedValue(new ApiValidationError('Aún no.', { reception: ['Aún no.'] }, { code: 'NOT_READY' }))
      render(<WeightDistributionsInboxScreen />)
      fireEvent.click(await screen.findByRole('button', { name: 'Solicitar distribución' }))
      expect(await screen.findByRole('alert')).toHaveTextContent('El descargue todavía no se puede distribuir')
      expect(pushMock).not.toHaveBeenCalled()
    })
  })

  test('paginación', async () => {
    listMock.mockResolvedValue(inboxPage([inboxRow()], { current_page: 1, last_page: 3 }))
    render(<WeightDistributionsInboxScreen />)
    fireEvent.click(await screen.findByRole('button', { name: 'Siguiente' }))
    await waitFor(() => expect(listMock).toHaveBeenLastCalledWith({ tab: 'pending', page: 2 }))
  })

  test('error al cargar', async () => {
    listMock.mockRejectedValue(new Error('Falló la red.'))
    render(<WeightDistributionsInboxScreen />)
    expect(await screen.findByRole('alert')).toHaveTextContent('Falló la red.')
  })
})
